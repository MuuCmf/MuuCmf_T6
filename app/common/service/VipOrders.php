<?php

namespace app\common\service;

use think\Exception;
use think\facade\Db;
use think\facade\Log;
use app\common\service\message\MessageCenter;
use app\common\model\Module as ModuleModel;
use app\common\model\Orders as OrdersModel;
use app\common\logic\Orders as OrdersLogic;
use app\common\model\VipCard as VipCardModel;
use app\common\model\Vip as VipModel;

/*
 * VIP会员订单数据
 */

class VipOrders extends OrdersLogic
{
    protected $OrdersModel;

    public function __construct()
    {
        $this->OrdersModel = new OrdersModel();
    }

    /**
     * 统一下单 只需处理应用自身业务逻辑
     * @param $params
     */
    public function create($params = [])
    {
        $shopid = intval($params['shopid']);
        $uid = intval($params['uid']);
        $order_info_id = intval($params['order_info_id']); //ID
        $order_info_type = $params['order_info_type'];

        //获取商品信息
        //VIP卡项
        $product_data = (new VipCardModel)->getDataById($order_info_id);

        if (!$product_data) {
            throw new Exception('数据不存在');
        }

        //判断内容是否上架
        if ($product_data['status'] != 1) {
            throw new Exception('内容已下架或删除');
        }

        // 购买周期白名单（与用户中心保持一致）：避免非法键取不到价格，
        // 生成 0 元订单或有效期为空（$time 未赋值）的脏单
        $cycle = (string)($params['cycle'] ?? '');
        $allow_cycles = ['month', 'quarter', 'year', 'year_two', 'year_three', 'year_five', 'forever'];
        if (!in_array($cycle, $allow_cycles, true)) {
            throw new Exception('购买周期不合法');
        }

        $type = $order_info_type;
        $type_str = 'Vip卡';
        //单价
        $price = intval($product_data[$cycle . '_price']);
        //计算应付金额
        $paid_fee = $price; //实际支付金额
        // 未配置该周期价格时不允许下单，避免 0 元订单
        if ($price <= 0) {
            throw new Exception('该购买周期暂未开售');
        }

        //组装写入订单表数据
        $products = [
            'id' => $product_data['id'],
            'title' => $product_data['title'],
            'type' => $type, // 内容类型标识
            'type_str' => $type_str,
            'cycle' => $cycle,
            'description' => $product_data['description'],
            'price' => $price, //商品单价
            'cover' => $product_data['cover'],
            'link' => [
                'url' => $order_info_type . '/detail',
                'param' => [
                    'id' => $product_data['id']
                ]
            ]
        ];
        $products = json_encode($products, JSON_UNESCAPED_UNICODE);
        $paid = 0;
        $status = 1;
        $paid_time = 0;

        //有效期
        // 查询会员状态：同一卡项 + 同一用户即为同一份会员，不再按 app 过滤。
        // 后台人工开通与线上购买历史写入的 app 口径不同（svip / 卡项的 app 串），
        // 带 app 条件会查不到已有会员，导致续费不叠加、重复开卡。
        $vip_data = (new VipModel)->where([
            ['shopid', '=', $shopid],
            ['uid', '=', $uid],
            ['card_id', '=', $product_data['id']],
            ['status', 'in', [0, 1]]
        ])->find();

        //未过期会员处理
        if (!empty($vip_data)) {
            // 永久会员：任何续费都保持永久，不能按「已过期」从当前时间重新计算
            if (intval($vip_data['end_time']) === 0) {
                $time = 0;
            }
            // 未过期会员续费
            elseif ($vip_data['end_time'] > time()) {
                switch ($cycle) {
                    case 'month':
                        $time = strtotime('+1 month', $vip_data['end_time']);
                        break;
                    case 'quarter':
                        $time = strtotime('+3 month', $vip_data['end_time']);
                        break;
                    case 'year':
                        $time = strtotime('+1 year', $vip_data['end_time']);
                        break;
                    case 'year_two':
                        $time = strtotime('+2 year', $vip_data['end_time']);
                        break;
                    case 'year_three':
                        $time = strtotime('+3 year', $vip_data['end_time']);
                        break;
                    case 'year_five':
                        $time = strtotime('+5 year', $vip_data['end_time']);
                        break;
                    case 'forever':
                        $time = 0;
                        break;
                }
            } else {
                //已过期用户
                switch ($cycle) {
                    case 'month':
                        $time = strtotime('+1 month');
                        break;
                    case 'quarter':
                        $time = strtotime('+3 month');
                        break;
                    case 'year':
                        $time = strtotime('+1 year');
                        break;
                    case 'year_two':
                        $time = strtotime('+2 year');
                        break;
                    case 'year_three':
                        $time = strtotime('+3 year');
                        break;
                    case 'year_five':
                        $time = strtotime('+5 year');
                        break;
                    case 'forever':
                        $time = 0;
                        break;
                }
            }
        } else {
            switch ($cycle) {
                case 'month':
                    $time = strtotime('+1 month');
                    break;
                case 'quarter':
                    $time = strtotime('+3 month');
                    break;
                case 'year':
                    $time = strtotime('+1 year');
                    break;
                case 'year_two':
                    $time = strtotime('+2 year');
                    break;
                case 'year_three':
                    $time = strtotime('+3 year');
                    break;
                case 'year_five':
                    $time = strtotime('+5 year');
                    break;
                case 'forever':
                    $time = 0;
                    break;
            }
        }
        //订单内有效期
        $end_time = $time;

        //来源渠道
        $channel = $params['channel'];

        //组装提交数据
        // 卡项订单统一归属 svip 插件应用；channel 按各端实际渠道原样写入（pc/weixin/h5等）
        $data['app'] = 'svip';
        $data['shopid'] = $shopid;
        $data['order_no'] = build_order_no();
        $data['uid'] = $uid;
        $data['paid'] = $paid;
        $data['paid_fee'] = $paid_fee;
        $data['paid_time'] = $paid_time;
        $data['type'] = $cycle;
        $data['delivery_fee'] = 0;
        $data['channel'] = $channel;
        $data['pay_channel'] = '';
        $data['address_id'] = 0;
        $data['products'] = $products;
        $data['status'] = $status;
        $data['price'] = $price;
        $data['order_info_id'] = $order_info_id;
        $data['order_info_type'] = $order_info_type;
        $data['remark'] = $params['remark'] ?? '';
        $data['receipt'] = $params['receipt'] ?? '';
        $data['end_time'] = $end_time;

        return $data;
    }

    /**
     * 支付成功后业务处理(约定方法名)
     */
    public function paySuccess($order_info)
    {
        //返回值
        $result = [];
        //获取订单数据，处理后续业务逻辑
        $order_info['products'] = json_decode($order_info['products'], true);
        $data = [
            'id' => $order_info['id'],
            'paid' => 1,
            'paid_time' => time(),
            // 卡项订单终态统一为 4：线上支付与后台手工「标记已支付」必须同口径。
            // 后台管理端订单页「已付款」页签筛的就是 status=4，写 5 会让线上真实付款的
            // 订单只出现在「已完成」里，运营据此判断「没人付款」。
            'status' => 4
        ];
        // 订单置为已支付与会员开通必须同事务：卡项被删/分佣异常时整体回滚，
        // 避免「已付款、status=4、会员未开通」，而支付回调又因 paid=1 不再补执行
        Db::startTrans();
        try {
            $this->OrdersModel->edit($data);
            $this->step($order_info);
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }
        //返回
        $result['order_info'] = $order_info;

        return $result;
    }

    /**
     * 支付成功后续处理
     */
    public function step($order_info)
    {
        $shopid = $order_info['shopid'];
        $info_id = $order_info['order_info_id'];
        $orderNo = (string)($order_info['order_no'] ?? '');
        // 按订单号幂等：历史脏单补发或回调重入时，已发放过权益的订单不得再次延长有效期。
        // 加 FOR UPDATE 行锁：网关重复通知与后台补发同时命中时串行化“是否已发放”的判断，
        // 避免两个事务都判成未发放、各自顺延一次有效期（muucmf_vip 无 order_no 唯一索引可兜底）。
        // 调用方已在事务内（paySuccess），锁随事务释放；事务外调用时退化为普通读，不额外加锁。
        if ($orderNo !== '') {
            $issued = (new VipModel)->where('order_no', $orderNo)->lock(true)->find();
            if (!empty($issued)) {
                return $order_info;
            }
        }
        // 获取卡项数据
        $vip_card_data = (new VipCardModel)->where('id', $info_id)->find();
        if (empty($vip_card_data)) {
            // 卡项已被物理删除：不能抛出异常回滚「已支付」，否则支付回调永远失败、
            // 订单永远停在待付款而钱已到账。此处保留已支付结果并落错误日志，交由运营补卡或退款。
            Log::error('[svip] 会员卡项不存在，订单已支付但无法开通会员 order_no=' . $orderNo . ' card_id=' . $info_id);
            return $order_info;
        }
        $vip_card_data = $vip_card_data->toArray();
        $app = $vip_card_data['app'];
        $uid = $order_info['uid'];

        // 获取会员数据：同一卡项 + 同一用户即为同一份会员，同样不按 app 过滤
        $vip_data = (new VipModel)->where([
            ['shopid', '=', $shopid],
            ['uid', '=', $uid],
            ['card_id', '=', $vip_card_data['id']],
            ['status', 'in', [0, 1]]
        ])->find();

        //未过期会员处理
        if (!empty($vip_data)) {
            // 未过期会员续费
            $vip_data_id = $vip_data['id'];
        }else{
            $vip_data_id = 0;
        }
        //订单内有效期：永久(0) 即为最大值，任何情况下都不能被更短的日期覆盖；
        //补发历史脏单时也不得缩短当前已有的更长有效期
        $end_time = intval($order_info['end_time'] ?? 0);
        $currentEndTime = !empty($vip_data) ? intval($vip_data['end_time']) : 0;
        if ($end_time === 0) {
            // 本次发放即为永久，保持永久
        } elseif (!empty($vip_data) && $currentEndTime === 0) {
            // 当前已是永久会员，不得降级为限期
            $end_time = 0;
        } elseif ($currentEndTime > $end_time) {
            $end_time = $currentEndTime;
        }
        //初始化更新数据
        $vip_edit_data = [
            'id' => $vip_data_id,
            'shopid' => $shopid,
            // 会员归属统一记 svip：会员是用户级资产，不能跟着卡项的 app 串漂移
            // （卡项 app 可能是 "minishop,activity" 这类多应用逗号串）。
            // 各应用后台的会员列表/编辑按「卡项是否属于本应用」判断归属，不读这个字段。
            'app' => 'svip',
            'uid' => $uid,
            'card_id' => $info_id,
            'order_no' => $order_info['order_no'],
            'end_time' => $end_time,
            'status' => 1
        ];
        //新开通生成card_no
        if ($vip_data_id == 0) {
            $vip_edit_data['card_no'] = build_order_no();
        }
        // 更新VIP会员数据
        (new VipModel)->edit($vip_edit_data);

        // 会员卡开通/续费通知：失败仅记录日志，不影响开通结果
        try {
            MessageCenter::send(
                'common.vip_card_activated',
                ['type' => 'uids', 'value' => [intval($uid)]],
                [
                    'card_name' => (string)($vip_card_data['title'] ?? '会员卡'),
                    'order_no'  => (string)$order_info['order_no'],
                    'end_time'  => intval($end_time) > 0 ? date('Y-m-d', intval($end_time)) : '永久有效',
                ],
                [
                    'shopid'   => intval($shopid),
                    'biz_key'  => 'vip_' . (string)$order_info['order_no'],
                    'channels' => ['inbox'],
                ]
            );
        } catch (\Throwable $e) {
            Log::warning('[message] vip card activated notify failed: ' . $e->getMessage());
        }

        //分销处理
        $is_install = (new ModuleModel())->checkInstalled('distribution');
        $class = 'app\\distribution\\service\\Orders';
        if($is_install && class_exists($class)){
            $distributionOrders = new $class($order_info);
            // 执行
            $distributionOrders->handle();
        }

        return $order_info;
    }

    /**
     * 按订单号回收会员权益（退款等逆向场景使用，可重复调用）
     *
     * 口径：卡项订单一旦退款必须同时收回权益，否则「钱退了、会员还在」是直接资损。
     * 当前 svip 未接入售后策略、后台也没有退款入口，本方法作为可复用能力预置：
     * 后续开放退款通道时，在退款事务内调用即可；运营线下手工退款后也可用它收口。
     *
     * @param string $orderNo 订单号（为空直接返回，避免误回收全表）
     * @param string $remark  回收原因，写入日志便于追溯
     * @return int 实际回收的会员记录数
     */
    public function revokeByOrderNo(string $orderNo, string $remark = ''): int
    {
        $orderNo = trim($orderNo);
        if ($orderNo === '') {
            return 0;
        }
        // 幂等：只处理仍在生效的会员记录（status=1），重复调用不会反复写库；
        // 置 -1 与后台「删除会员」一致，getVipByCardId 只认 status=1，权益立即失效
        $affected = (new VipModel)
            ->where('order_no', $orderNo)
            ->where('status', 1)
            ->update(['status' => -1]);
        $affected = intval($affected);
        if ($affected > 0) {
            Log::warning(
                '[svip] 会员权益已按订单号回收 order_no=' . $orderNo
                . '，回收条数=' . $affected
                . '，原因=' . ($remark !== '' ? $remark : '退款回收')
            );
        }

        return $affected;
    }
}
