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
        $type = $order_info_type;
        $type_str = 'Vip卡';
        $cycle = $params['cycle'];
        //单价
        $price = intval($product_data[$cycle . '_price']);
        //计算应付金额
        $paid_fee = intval($product_data[$cycle . '_price']); //实际支付金额

        if (!$product_data) {
            throw new Exception('数据不存在');
        }

        //判断内容是否上架
        if ($product_data['status'] != 1) {
            throw new Exception('内容已下架或删除');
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
        // 查询会员状态
        $vip_data = (new VipModel)->where([
            ['app', '=', $product_data['app']],
            ['shopid', '=', $shopid],
            ['uid', '=', $uid],
            ['card_id', '=', $product_data['id']],
            ['status', 'in', [0, 1]]
        ])->find();

        //未过期会员处理
        if (!empty($vip_data)) {
            // 未过期会员续费
            if ($vip_data['end_time'] > time()) {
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
            'status' => 5
        ];
        // 订单置为已支付与会员开通必须同事务：卡项被删/分佣异常时整体回滚，
        // 避免「已付款、status=5、会员未开通」，而支付回调又因 paid=1 不再补执行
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
        // 按订单号幂等：历史脏单补发或回调重入时，已发放过权益的订单不得再次延长有效期
        if ($orderNo !== '') {
            $issued = (new VipModel)->where('order_no', $orderNo)->find();
            if (!empty($issued)) {
                return $order_info;
            }
        }
        // 获取卡项数据
        $vip_card_data = (new VipCardModel)->where('id', $info_id)->find();
        if (empty($vip_card_data)) {
            throw new Exception('会员卡项不存在或已删除，无法开通会员');
        }
        $vip_card_data = $vip_card_data->toArray();
        $app = $vip_card_data['app'];
        $uid = $order_info['uid'];

        // 获取会员数据
        $vip_data = (new VipModel)->where([
            ['app', '=', $app],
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
        //订单内有效期：补发历史脏单时不得用旧订单快照缩短当前已有的更长有效期
        $end_time = intval($order_info['end_time'] ?? 0);
        $currentEndTime = !empty($vip_data) ? intval($vip_data['end_time']) : 0;
        if ($currentEndTime > 0 && ($end_time === 0 || $currentEndTime > $end_time)) {
            $end_time = $currentEndTime;
        }
        //初始化更新数据
        $vip_edit_data = [
            'id' => $vip_data_id,
            'shopid' => $shopid,
            'app' => $app,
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
}
