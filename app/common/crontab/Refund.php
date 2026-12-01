<?php

namespace app\common\crontab;

use think\facade\Cache;
use think\facade\Log;
use app\common\model\CrontabLog;
use app\common\service\CrontabLock;
use app\common\service\aftersale\RefundCenter;

/**
 * @title 售后退款审核超时关闭、滞留单对账与遗留订单巡检
 *
 * 前三个动作会写库（超时关闭 / 滞留回置 / 退货超时关闭），第四个动作是只读巡检：
 * 调用 RefundCenter::reconcileLegacy(dry_run=true) 对账 orders.refund 与 muucmf_refund，
 * 发现不一致只告警，不自动补建、不触发打款；补建需人工确认后执行
 * php think refund:reconcile --apply（见 app/common/command/RefundReconcile.php）。
 */
class Refund
{
    /**
     * 审核超时小时数（固定 12 小时）
     */
    protected const AUDIT_EXPIRE_HOURS = 12;

    /**
     * 打款滞留分钟数（固定 30 分钟，超时未收敛即回置待重试）
     */
    protected const RECONCILE_MINUTES = 30;

    /**
     * 退货超时天数（固定 7 天，与订单自动收货周期一致）
     */
    protected const RETURN_EXPIRE_DAYS = 7;

    /**
     * 「已同意」滞留单保留天数（固定 7 天）：期间自动重试打款/转退货，仍不成功则关闭释放订单
     */
    protected const AGREED_EXPIRE_DAYS = 7;

    /**
     * 遗留订单巡检单批上限（只读 dry-run，不写库）
     */
    protected const LEGACY_SCAN_LIMIT = 200;

    /**
     * @title 业务处理
     * @param int $shopid
     * @param int $task_id
     * @return bool
     */
    public function handle(int $shopid, int $task_id)
    {
        // 任务级互斥：多节点/多副本同时执行会让退款单据被重复关闭、重复回置
        $lockKey = 'refund_' . $shopid;
        $lock    = CrontabLock::acquire($lockKey);
        if ($lock === false) {
            CrontabLog::addLog([
                'shopid'      => $shopid,
                'cid'         => $task_id,
                'description' => '任务锁被占用（其它节点正在执行），本轮跳过',
            ]);

            return true;
        }

        try {
            $hours = self::AUDIT_EXPIRE_HOURS;
            $closed = RefundCenter::closeExpired($hours, 200, $shopid);
            // 打款成功但落账失败的单据会停在「打款中」，定期回置为「已同意」恢复后台重试入口
            $minutes = self::RECONCILE_MINUTES;
            $reverted = RefundCenter::reconcileStuck($minutes, 200, $shopid);
            // 「已同意」滞留单（打款失败后无人重试）自动收敛：重试打款 / 转退货 / 超期关闭，
            // 否则订单会被售后单一直判为在途，用户无法确认收货、佣金与 ERP 交易成功都不触发
            $agreed = RefundCenter::reconcileAgreed($minutes, self::AGREED_EXPIRE_DAYS, 200, $shopid);
            // 退货流程兜底：同意退货后长期未收到商品，关闭售后单并释放订单退货状态
            $days = self::RETURN_EXPIRE_DAYS;
            $returnClosed = RefundCenter::closeReturnTimeout($days, 200, $shopid);

            // 遗留订单巡检：只读 dry-run 对账，发现「订单退款状态与售后单不一致」时告警，
            // 不自动补建、不触发打款；补建由人工确认后执行 php think refund:reconcile --apply
            $legacyScanned = 0;
            $legacyFixable = 0;
            $legacyManual = 0;
            // 游标续扫：orders.refund 缺少索引时，单批会从 id=0 起扫全表。
            // 按店铺记忆扫描位置，逐小时向后推进；到达表尾后归零，重新开始下一轮巡检。
            $cursorKey = 'MUUCMF_REFUND_LEGACY_SCAN_CURSOR_' . $shopid;
            $afterId = intval(Cache::get($cursorKey, 0));
            try {
                $legacy = RefundCenter::reconcileLegacy([
                    'shopid'  => $shopid,
                    'limit'   => self::LEGACY_SCAN_LIMIT,
                    'dry_run' => true,
                    'after_id' => $afterId,
                ]);
                $summary = $legacy['summary'] ?? [];
                $legacyScanned = intval($summary['scanned'] ?? 0);
                $legacyFixable = intval($summary['pending_doc'] ?? 0) + intval($summary['completed_doc'] ?? 0);
                $legacyManual = intval($summary['manual'] ?? 0);
                // 满批说明后面还有数据：保存本批最后 id 供下次续扫；不满批已到表尾，游标归零
                $lastId = intval($legacy['last_id'] ?? 0);
                $hasMore = $legacyScanned >= self::LEGACY_SCAN_LIMIT && $lastId > $afterId;
                Cache::set($cursorKey, $hasMore ? $lastId : 0, 7 * 86400);
                if ($legacyFixable > 0 || $legacyManual > 0) {
                    $samples = [];
                    foreach (($legacy['rows'] ?? []) as $row) {
                        if (!in_array(($row['action'] ?? ''), ['manual', 'pending_doc', 'completed_doc'], true)) {
                            continue;
                        }
                        $samples[] = $row['order_no'] . '(' . $row['action'] . ')';
                        if (count($samples) >= 5) {
                            break;
                        }
                    }
                    Log::warning('[售后巡检] 遗留订单待人工 ' . $legacyManual . ' 单、可补建 ' . $legacyFixable
                        . ' 单，示例：' . implode('、', $samples)
                        . '；确认后执行 php think refund:reconcile --apply');
                }
            } catch (\Throwable $e) {
                // 巡检失败不影响已完成的三个治理动作（例如未执行升级脚本、售后单表缺失）
                Log::warning('[售后巡检] 遗留订单巡检跳过：' . $e->getMessage());
            }

            CrontabLog::addLog([
                'shopid'      => $shopid,
                'cid'         => $task_id,
                'description' => 'success，关闭 ' . $closed . ' 单，回置 ' . $reverted . ' 单，关闭退货超时 ' . $returnClosed . ' 单，'
                    . '已同意收敛（重试 ' . intval($agreed['retried'] ?? 0) . ' / 转退货 ' . intval($agreed['converted'] ?? 0)
                    . ' / 关闭 ' . intval($agreed['closed'] ?? 0) . ' / 失败 ' . intval($agreed['failed'] ?? 0) . '），超时阈值 '
                    . $hours . ' 小时/' . $minutes . ' 分钟/' . $days . ' 天；遗留订单巡检 ' . $legacyScanned
                    . ' 单（可补建 ' . $legacyFixable . ' / 待人工 ' . $legacyManual . '）',
            ]);
            return true;
        } catch (\Throwable $e) {
            CrontabLog::addLog([
                'shopid'      => $shopid,
                'cid'         => $task_id,
                'description' => $e->getMessage(),
                'status'      => 0,
            ]);
            return false;
        } finally {
            // 只有真正拿到锁才释放，降级放行（null）时不能误释放别人的锁
            if ($lock === true) {
                CrontabLock::release($lockKey);
            }
        }
    }
}
