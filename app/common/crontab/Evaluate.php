<?php

namespace app\common\crontab;

use app\common\model\CrontabLog;
use app\common\model\Orders as OrdersModel;
use app\common\model\Evaluate as EvaluateModel;
use app\common\service\aftersale\RefundStatus;
use app\common\service\CrontabLock;
use app\common\service\evaluate\EvaluateGuardRegistry;
use think\Exception;
use think\facade\Db;

/**
 * @title 自动评价
 * Class Evaluation
 */
class Evaluate
{
    protected $OrdersModel;
    public function __construct()
    {
        $this->OrdersModel = new OrdersModel();
    }

    /**
     * @title 业务处理
     * @param int $shopid
     * @param int $task_id
     * @return bool
     */
    public function handle(int $shopid, int $task_id)
    {
        // 任务级互斥：两个节点会各自选中同一批 evaluate=0 的订单，
        // insertAll 不去重 → 同一订单写出两条默认好评
        $lockKey = 'evaluate_' . $shopid;
        $lock    = CrontabLock::acquire($lockKey);
        if ($lock === false) {
            CrontabLog::addLog([
                'shopid'      => $shopid,
                'cid'         => $task_id,
                'description' => '任务锁被占用（其它节点正在执行），本轮跳过',
            ]);

            return true;
        }

        $stats = ['scanned' => 0, 'evaluated' => 0, 'skipped' => 0, 'no_usage' => 0, 'failed' => 0];

        Db::startTrans();
        try {
            //查询需要完成的订单
            $map = [
                ['status', '=', 4],
                ['paid', '=', 1],
                ['shopid', '=', $shopid],
                ['evaluate', '=', 0],
                // 在途售后（申请中/退货中）不自动评价，否则会把待评价订单置为已完成，
                // 用户端「申请退款」入口（status<5）随之关闭，商家也无法继续走售后流程
                ['refund', 'in', [0, -1]],
                ['update_time', 'between', [0, time() - (7 * 24 * 60 * 60)]],
            ];
            $lists = $this->OrdersModel
                ->field('id,shopid,app,order_no,paid,uid,order_info_type,order_info_id,products,evaluate,status,update_time')
                ->where($map)
                ->limit(100) //并发限制
                ->select()
                ->toArray();
            $stats['scanned'] = count($lists);

            // 兜底按售后单过滤：历史脏数据可能存在 orders.refund 为 0 但售后单仍在途，
            // 以售后单状态再排一次，避免仅靠订单字段漏判
            if (!empty($lists)) {
                $activeNos = Db::name('refund')
                    ->whereIn('order_no', array_column($lists, 'order_no'))
                    ->whereIn('status', [
                        RefundStatus::WAIT_AUDIT,
                        RefundStatus::AGREED,
                        RefundStatus::PROCESSING,
                        RefundStatus::RETURNING,
                    ])
                    ->column('order_no');
                if (!empty($activeNos)) {
                    $activeNos = array_flip(array_unique($activeNos));
                    $before = count($lists);
                    $lists = array_values(array_filter($lists, static function ($item) use ($activeNos) {
                        return !isset($activeNos[(string)$item['order_no']]);
                    }));
                    $stats['skipped'] = $before - count($lists);
                }
            }

            if (!empty($lists)) {
                // 按应用约定过滤：模块可以要求「必须实际消费过」才允许自动补评价。
                // 本任务只捞 status=4；local 的过期单停在 2/3，本来就进不到这里，
                // 这里的守卫是对「4 = 已消费」这一状态语义的二次确认（默认实现直接放行）。
                $evaluable = [];
                $noUsage = [];
                foreach ($lists as $item) {
                    $guard = EvaluateGuardRegistry::resolve((string)($item['app'] ?? ''));
                    if ($guard->autoEvaluable($item)) {
                        $evaluable[] = $item;
                    } else {
                        $noUsage[] = intval($item['id']);
                    }
                }
                if (!empty($noUsage)) {
                    // 标记为「无需自动评价」（evaluate=-1）：不写评价、不改状态，
                    // 只把订单移出扫描窗口，否则这类订单会每轮占满 limit(100)，
                    // 把真正待评价的订单永久饿死
                    Db::name('orders')->where('id', 'in', $noUsage)->where('evaluate', 0)->update([
                        'evaluate'    => -1,
                        'update_time' => time(),
                    ]);
                    $stats['no_usage'] = count($noUsage);
                }
                $lists = $evaluable;
            }

            if (!empty($lists)) {
                //写入评价
                $evaluate_data = [];
                foreach ($lists as $item) {
                    if ($item['evaluate'] == 0) {
                        $evaluate_data[] = [
                            'shopid' => $shopid,
                            'app' => $item['app'],
                            'uid' => $item['uid'],
                            'type' => $item['order_info_type'],
                            // 评价对象以订单表 order_info_id 为准，避免 products JSON 结构差异导致 type_id 为空
                            'type_id' => intval($item['order_info_id']),
                            'order_no' => $item['order_no'],
                            'content' => '系统默认好评',
                            'images' => '',
                            'value' => 5.00,
                            'status' => 1,
                            'create_time' => time(),
                            'update_time' => time(),
                        ];
                    }
                }
                $evaluate_result = (new EvaluateModel())->insertAll($evaluate_data);
                if ($evaluate_result === false) throw new Exception('评价失败');
                $stats['evaluated'] = count($evaluate_data);
                //更改订单状态
                $ids = array_column($lists, 'id');
                $data = [
                    'status'    =>  5, //已评价
                    'evaluate' => 1,
                    'update_time' => time(),
                ];
                $result = $this->OrdersModel->where('id', 'in', $ids)->update($data);
                if ($result === false) throw new Exception('订单更新失败');
            }


            Db::commit();
            CrontabLog::addLog([
                'shopid' => $shopid,
                'cid'    => $task_id,
                'description'   =>  '扫描 ' . $stats['scanned'] . ' 单，自动评价 ' . $stats['evaluated']
                    . ' 单，售后跳过 ' . $stats['skipped'] . ' 单，无需自动评价 ' . $stats['no_usage'] . ' 单，失败 0 单',
            ]);
            return true;
        } catch (\Exception $e) {
            Db::rollback();
            $stats['failed'] = max(1, $stats['scanned']);
            CrontabLog::addLog([
                'shopid' => $shopid,
                'cid'    => $task_id,
                'description'   =>  '任务异常：' . mb_substr($e->getMessage(), 0, 300)
                    . '；本轮扫描 ' . $stats['scanned'] . ' 单，自动评价 0 单，失败 ' . $stats['failed'] . ' 单（事务已回滚）',
                'status'        =>  0
            ]);
            return false;
        } finally {
            if ($lock === true) {
                CrontabLock::release($lockKey);
            }
        }
    }
}
