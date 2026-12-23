<?php

namespace app\api\controller;

use app\common\service\OrderParser;

use app\common\controller\Api;
use app\common\logic\Orders as OrdersLogic;
use app\common\model\Orders as OrdersModel;
use app\common\facade\bytedance\MiniProgram as DouyinMiniProgramServer;
use think\Exception;
use think\facade\Db;
use think\Request;
use app\common\validate\Orders as OrdersValidate;
use app\common\service\aftersale\RefundQuery;
use app\common\service\order\CancelService;
use app\common\service\trade\TradeEventDispatcher;
use think\exception\ValidateException;

class Orders extends Api
{
    protected $middleware = [
        'app\\common\\middleware\\CheckAuth',
    ];

    private $OrdersModel; //订单模型
    private $OrdersLogic; //订单逻辑
    function __construct(Request $request)
    {
        parent::__construct();
        $this->OrdersLogic = new OrdersLogic();
        $this->OrdersModel = new OrdersModel();
    }

    /**
     * @title 下单
     * @return \think\Response|void
     */
    public function create()
    {
        if (request()->isPost()) {
            Db::startTrans();
            try {
                //具体业务 分发到相应程序订单类
                $this->params['uid'] = get_uid();
                // 验证数据
                try {
                    validate(OrdersValidate::class)->check($this->params);
                } catch (ValidateException $e) {
                    // 验证失败 输出错误信息
                    Db::rollback();
                    return $this->error($e->getError());
                }

                // 强制绑定手机号：下单统一兜底校验，避免只靠前端详情页按钮拦截被绕过
                if (!$this->isMobileBindPass($this->params['uid'])) {
                    Db::rollback();
                    return $this->error('下单前请先绑定手机号', 'bind_mobile');
                }

                // 交给应用内约定类处理数据
                $order_info_type = $this->params['order_info_type'];
                if ($order_info_type == 'vipcard') {
                    $order_namespace = "app\\common\\service\\VipOrders";
                    $appOrdersService = new $order_namespace;
                    $order_data = $appOrdersService->create($this->params);
                } else {
                    // 验证app参数的安全性，防止目录遍历和任意类加载
                    $app_raw = (string)($this->params['app'] ?? '');
                    $app = preg_replace('/[^a-zA-Z0-9_]/', '', $app_raw);
                    // 清洗后必须与原始值一致：避免「live!」「../live」等被静默纠正成合法应用后跨应用下单
                    if ($app === '' || $app !== $app_raw) {
                        throw new Exception('应用标识不合法');
                    }
                    $order_namespace = "app\\{$app}\\service\\Orders";

                    // 确保类存在且可实例化
                    if (!class_exists($order_namespace)) {
                        throw new Exception('订单服务类不存在');
                    }

                    $appOrdersService = new $order_namespace;
                    $order_data = $appOrdersService->create($this->params);
                }

                // 设置表单ID数据
                if (isset($this->params['formId'])) {
                    $order_data['form_id'] = $this->params['formId'];
                }

                //写入订单
                $res = $order_id = $this->OrdersModel->edit($order_data);
                if (!$res) {
                    throw new Exception('创建订单失败，请稍后再试');
                }
                //获取订单数据（另存原始分单位数据，formatData 会把 paid_fee 转成元字符串）
                $order = $this->OrdersModel->getDataById($order_id);
                $rawOrder = is_object($order) && method_exists($order, 'toArray')
                    ? $order->toArray()
                    : (array)$order;
                $order = $this->OrdersLogic->formatData($order);
                // 免费商品 / 全额券抵扣等「下单即已支付」的订单，直接执行支付后业务（约定 step 方法）。
                // 注意：formatData 已把 paid_fee / price / products.price 转成「元」字符串，而 step 内部
                // 按「分」计算（分销分佣、金额判断），直接传入会「元当分」少算 100 倍，故先还原为原始分单位（D-09）。
                if (intval($order['paid'] ?? 0) === 1) {
                    if (method_exists($appOrdersService, 'step')) {
                        $rawProducts = json_decode((string)($rawOrder['products'] ?? ''), true) ?: [];
                        $stepOrder = $order;
                        $stepOrder['paid_fee'] = intval($rawOrder['paid_fee'] ?? 0);
                        $stepOrder['price'] = intval($rawOrder['price'] ?? 0);
                        if (isset($stepOrder['products']) && is_array($stepOrder['products'])) {
                            $stepOrder['products']['price'] = intval($rawProducts['price'] ?? 0);
                        }
                        $appOrdersService->step($stepOrder);
                    }
                }
                // 抖音小程序订单同步
                if ($order['channel'] == 'douyin_mp') {
                    DouyinMiniProgramServer::ordersPush($order['order_no']);
                }

                Db::commit();

                // 免费 / 0 元订单创建时即已置为已支付，不会经过支付回调；
                // 事务提交后由各应用服务补发支付成功站内信，失败不影响下单结果
                if (intval($order['paid'] ?? 0) === 1 && method_exists($appOrdersService, 'notifyPaid')) {
                    try {
                        $appOrdersService->notifyPaid($this->rawCentOrder($order, $rawOrder));
                    } catch (\Throwable $e) {
                        \think\facade\Log::warning('[order] paid notify failed: ' . $e->getMessage());
                    }
                }

                // 免费 / 0 元订单不走支付回调，事务提交后统一广播交易事件；
                // 业务应用（含 SCRM）通过订阅者接收，失败不影响下单结果
                if (intval($rawOrder['paid'] ?? 0) === 1) {
                    try {
                        TradeEventDispatcher::paid($rawOrder);
                    } catch (\Throwable $e) {
                        \think\facade\Log::warning('[order] paid event dispatch failed: ' . $e->getMessage());
                    }
                }

                return $this->success('创建订单成功', $order);
            } catch (\Throwable $e) {
                Db::rollback();
                if (\think\facade\App::isDebug()) {
                    return $this->error($e->getMessage() . $e->getFile() . $e->getLine());
                } else {
                    return $this->error($e->getMessage());
                }
            }
        }
    }

    /**
     * @title 订单列表
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     */
    public function list()
    {
        $uid = get_uid();
        $status = input('status');
        $rows = input('rows', 15, 'intval');
        $map = [
            ['shopid', '=', $this->shopid],
            ['uid', '=', $uid],
        ];

        if ($this->params['status'] == 'all') {
            $map[] = ['status', 'between', [0, 9999]];
        } else {
            // 按订单状态筛选时不再排除售后单：用户申请退款后订单 status 不变，
            // 若按 refund=0 过滤，订单会从「待发货/待收货」等 Tab 凭空消失，只能去「全部」里找。
            // 售后状态由前端按 refund/refund_str 展示，与订单状态不冲突。
            $map[] = ['status', '=', $status];
        }

        $order_field = input('order_field', 'id', 'text');
        $order_type = input('order_type', 'desc', 'text');
        // 定义允许排序的字段白名单
        $allowed_fields = ['id', 'create_time', 'update_time'];
        $allowed_types = ['asc', 'desc'];
        // 白名单验证
        $order_field = in_array($order_field, $allowed_fields) ? $order_field : 'create_time';
        $order_type = in_array($order_type, $allowed_types) ? $order_type : 'desc';
        // 排序
        $order = OrderParser::sql('orders', $order_field, $order_type);
        
        $fields = '*';
        $lists = $this->OrdersModel->getListByPage($map, $order, $fields, $rows);
        $lists = $lists->toArray();
        foreach ($lists['data'] as &$val) {
            $val = $this->OrdersLogic->formatData($val);
        }
        unset($val);

        return $this->success('获取订单成功', $lists);
    }

    /**
     * @title 订单详情
     */
    public function detail()
    {
        $uid = get_uid();
        $order_no = (string)($this->params['order_no'] ?? '');
        $order_data = $this->OrdersModel->getDataByOrderNo($order_no);
        // 先判空再格式化：订单号不存在时 formatData 访问 null 会抛出 PHP 错误并泄露行号
        if (empty($order_data)) {
            return $this->error('订单不存在');
        }
        if (is_object($order_data) && method_exists($order_data, 'toArray')) {
            $order_data = $order_data->toArray();
        }
        // 先校验归属再做格式化，避免无关用户探测订单是否存在
        if (intval($uid) !== intval($order_data['uid'] ?? 0)) {
            return $this->error('非法操作');
        }
        $order_data = $this->OrdersLogic->formatData($order_data);

        // pc端商品路径：历史订单可能缺少 products.link，不能让详情接口整体报错
        $link = $order_data['products']['link'] ?? [];
        $return_url = '';
        if (($order_data['order_info_type'] ?? '') == 'vipcard' && !empty($link['param'])) {
            $return_url = (string) url('ucenter/Vip/detail', $link['param']);
        } elseif (!empty($link['url']) && !empty($order_data['app'])) {
            $return_url = (string) url($order_data['app'] . '/' . $link['url'], $link['param'] ?? []);
        }

        // 售后进度以售后单为事实来源：orders.refund 在拒绝/关闭后会回置 0，仅靠订单字段无法展示
        $refundInfo = RefundQuery::latestByOrderNo((string)($order_data['order_no'] ?? ''));
        $order_data['refund_info'] = $refundInfo ? RefundQuery::decorate($refundInfo, $order_data) : null;

        return $this->success('success', $order_data, $return_url);
    }

    /**
     * @title 取消订单
     */
    public function cancel()
    {
        if (!request()->isPost()) {
            return;
        }
        try {
            $uid = get_uid();
            $id = input('id', 0, 'intval');
            $order_no = input('order_no', '', 'text');

            // 获取订单信息
            $order = null;
            if ($id) {
                $order = $this->OrdersModel->getDataById($id);
            }

            if ($order_no) {
                $order = $this->OrdersModel->getDataByOrderNo($order_no);
            }

            if (!$order) {
                return $this->error('订单不存在');
            }

            // 验证订单归属
            if ($order['uid'] != $uid) {
                return $this->error('非法操作');
            }

            // 验证订单状态：只能取消待付款且未支付的订单
            if (intval($order['status']) !== CancelService::STATUS_UNPAID) {
                return $this->error('该订单状态不允许取消');
            }

            if (intval($order['paid']) !== CancelService::PAID_NO) {
                return $this->error('已支付订单不能取消，请申请退款');
            }

            // 状态流转、营销占用与库存回补由统一服务在事务内完成。
            // 返回 false 表示已被支付回调或定时任务抢先处理，本方不再重复回滚。
            $cancelled = (new CancelService())->cancelUnpaid($order);
            if (!$cancelled) {
                return $this->error('订单状态已变更，请刷新后重试');
            }

            return $this->success('取消订单成功');
        } catch (\Throwable $e) {
            if (\think\facade\App::isDebug()) {
                return $this->error($e->getMessage() . $e->getFile() . $e->getLine());
            }
            return $this->error($e->getMessage());
        }
    }

    /**
     * @title 删除订单
     * @return \think\Response|void
     */
    public function delete()
    {
        if (request()->isPost()) {
            Db::startTrans();
            try {
                $uid = get_uid();
                $id = input('id', 0, 'intval');
                $order_no = input('order_no', '', 'text');

                // 获取订单信息
                if ($id) {
                    $order = $this->OrdersModel->getDataById($id);
                }

                if ($order_no) {
                    $order = $this->OrdersModel->getDataByOrderNo($order_no);
                }

                if (!$order) {
                    return $this->error('订单不存在');
                }

                // 验证订单归属
                if ($order['uid'] != $uid) {
                    return $this->error('非法操作');
                }

                // 验证订单状态: 只能删除已取消订单(status=0)或已完成订单(status=5)
                if (!in_array(intval($order['status']), [0, 5], true)) {
                    return $this->error('该订单状态不允许删除');
                }
                // 已支付订单涉及资金与权益，不允许用户直接删除；有售后记录的订单也必须保留凭证
                if (intval($order['paid'] ?? 0) === 1) {
                    return $this->error('已支付订单请通过售后或退款处理，不能直接删除');
                }
                if (intval($order['refund'] ?? 0) !== 0) {
                    return $this->error('该订单存在售后记录，不能删除');
                }

                // 条件更新（CAS）：校验通过后状态可能被后台并发修改，避免把已支付订单覆盖为已删除
                $res = $this->OrdersModel
                    ->where('id', intval($order['id']))
                    ->whereIn('status', [0, 5])
                    ->where('paid', 0)
                    ->where('refund', 0)
                    ->update(['status' => -1]);

                if (!$res) {
                    throw new Exception('订单状态已变更，请刷新后重试');
                }

                Db::commit();

                return $this->success('删除订单成功');
            } catch (\Throwable $e) {
                Db::rollback();
                if (\think\facade\App::isDebug()) {
                    return $this->error($e->getMessage() . $e->getFile() . $e->getLine());
                } else {
                    return $this->error($e->getMessage());
                }
            }
        }
    }

    /**
     * 下单前是否需要先绑定手机号
     * 后台开启 USER_MOBILE_BIND 且账号未绑定手机号时返回 false
     * @param int $uid
     * @return bool
     */
    private function isMobileBindPass(int $uid): bool
    {
        if ((int) config('system.USER_MOBILE_BIND') !== 1) {
            return true;
        }
        $user = query_user($uid, ['mobile']);
        $mobile = is_array($user) ? ($user['mobile'] ?? '') : '';
        return trim((string) $mobile) !== '';
    }

    /**
     * 还原订单金额的原始「分」单位，供 step()/notifyPaid() 等按分计算的业务使用
     *
     * formatData() 会把 paid_fee / price / products.price 转成「元」字符串，
     * 直接传给按分计算的逻辑会造成 100 倍误差。
     *
     * @param array $formatted 已格式化的订单
     * @param array $raw       数据库原始订单行
     * @return array
     */
    private function rawCentOrder(array $formatted, array $raw): array
    {
        $formatted['paid_fee'] = intval($raw['paid_fee'] ?? 0);
        $formatted['price'] = intval($raw['price'] ?? 0);
        if (isset($formatted['products']) && is_array($formatted['products'])) {
            $rawProducts = json_decode((string) ($raw['products'] ?? ''), true) ?: [];
            $formatted['products']['price'] = intval($rawProducts['price'] ?? 0);
        }

        return $formatted;
    }
}
