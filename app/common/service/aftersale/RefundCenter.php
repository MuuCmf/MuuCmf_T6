<?php

namespace app\common\service\aftersale;

use think\facade\Db;
use think\facade\Log;
use app\common\model\Refund;
use app\common\model\RefundLog;
use app\common\service\aftersale\executor\RefundExecutor;
use app\common\service\aftersale\executor\RefundResultUnknownException;
use app\common\service\aftersale\executor\RefundPendingException;
use app\common\service\aftersale\policy\PolicyRegistry;
use app\common\service\message\MessageCenter;

/**
 * 售后中心门面
 * 已接入策略的应用统一走公共执行器；未接入策略的应用明确拒绝，不再回退旧链路
 */
class RefundCenter
{
    /** 买家已提交退货物流后的在途缓冲天数：快递可能超过 7 天，避免正常在途被自动关单 */
    public const RETURN_IN_TRANSIT_DAYS = 15;

    /**
     * 指定应用是否已接入售后策略
     */
    public static function supports(string $app): bool
    {
        return PolicyRegistry::supports($app);
    }

    /**
     * 是否为卡项（会员卡）订单
     *
     * 口径：卡项属于虚拟商品，付款即发放、交付后无法退回，因此统一禁止退款。
     * 需要终止服务时走会员管理（禁用/删除会员），不走售后打款。
     */
    private static function isVipCardOrder(array $order): bool
    {
        return (string)($order['order_info_type'] ?? '') === 'vipcard';
    }

    /**
     * 卡项订单退款拦截文案
     */
    private const VIP_CARD_REFUND_DENIED = '会员卡属于虚拟商品，交付后不支持退款';

    /**
     * 执行退款（后台手动退款统一入口）
     * @param array $order 订单数据
     * @param array $refund 退款参数：refund_to / refund_fee / remark / source
     * @return array
     * @throws \Exception
     */
    public static function execute(array $order, array $refund): array
    {
        if (self::isVipCardOrder($order)) {
            throw new \Exception(self::VIP_CARD_REFUND_DENIED);
        }
        $app = (string)($refund['app'] ?? ($order['app'] ?? ''));
        if (!self::supports($app)) {
            throw new \Exception('该应用暂未接入售后流程');
        }
        return (new RefundExecutor())->execute($order, $refund);
    }

    /**
     * 自动退款（拼团失败、超时取消、支付后业务校验失败等场景）
     *
     * 与后台手动退款的差异：原路退回失败时自动回落用户余额，保证资金不挂账。
     * 未接入策略的应用不做自动退款，交由后台人工处理。
     *
     * @param array $order 订单数据
     * @param array $opts  业务差异参数（app/restore_stock/remark 由策略读取）
     * @return bool 是否退款成功或已处于已退款状态
     */
    public static function autoRefund(array $order, array $opts = []): bool
    {
        // 卡项订单属于虚拟商品，交付即生效：不自动退款，也不转人工，直接跳过
        if (self::isVipCardOrder($order)) {
            Log::warning('[售后自动退款] 卡项订单属于虚拟商品，跳过退款，order_no=' . (string)($order['order_no'] ?? ''));
            return false;
        }
        $app = (string)($opts['app'] ?? ($order['app'] ?? ''));
        if (!self::supports($app)) {
            Log::warning('[售后自动退款] 该应用未接入售后策略，跳过，app=' . $app . '，order_no=' . (string)($order['order_no'] ?? ''));
            return false;
        }

        $orderId = intval($order['id'] ?? 0);
        $orderNo = (string)($order['order_no'] ?? '');
        if ($orderId <= 0 || $orderNo === '') {
            return false;
        }

        $fresh = Db::name('orders')->where('id', $orderId)->find();
        if (empty($fresh)) {
            return true;
        }
        if (intval($fresh['refund'] ?? 0) === 4) {
            // 已退款：幂等返回，并修复「已退款但仍为已支付」的脏状态。
            // 本地生活部分退款会保留 paid=1（已核销份仍是真实收入），不能一律置 0。
            if (intval($fresh['paid'] ?? 0) === 1
                && !($app === 'local' && intval($fresh['refund_status'] ?? 0) === 1)) {
                Db::name('orders')->where('id', $orderId)->where('paid', 1)->update([
                    'paid'        => 0,
                    'update_time' => time(),
                ]);
            }
            return true;
        }
        if (intval($fresh['paid'] ?? 0) !== 1) {
            return false;
        }

        // 已拒绝的售后单：执行器不允许对拒绝单打款（防止审核结论被绕过），
        // 但业务触发的退款（拼团失败/取消）本身是既定事实，不能因此永久失败。
        // 这里把单据重新转入后台待审核队列，由人工确认后退款，并让扫描流程停止空转。
        $existingDoc = Db::name('refund')->where('refund_no', RefundExecutor::buildRefundNoForOrder($app, $fresh))->find();
        if (!empty($existingDoc) && intval($existingDoc['status']) === RefundStatus::REJECTED) {
            try {
                self::enqueueManual($fresh, '已拒绝的售后单因业务退款重新转入人工审核', 3);
                Log::warning('[售后自动退款] 存在已拒绝的售后单，已转人工审核，order_no=' . $orderNo);
            } catch (\Throwable $e) {
                Log::error('[售后自动退款] 转人工审核失败，order_no=' . $orderNo . '：' . $e->getMessage());
            }
            return false;
        }

        $payChannel = (string)($fresh['pay_channel'] ?? '');
        if ($payChannel === 'password') {
            // 口令支付无真实资金可退，也没有积分可返
            return false;
        }
        $channel = (string)($fresh['channel'] ?? '');
        // 积分支付订单退回积分，不参与原路退回
        $isScore = $payChannel === 'score' || $channel === 'score';

        // 自动退款金额与各应用策略保持一致（如商城扣除不退的运费），避免与执行器金额复核冲突
        $amount = PolicyRegistry::resolve($app)->refundableAmount($fresh);
        // 仅真实在线支付可原路退回；余额/积分支付直接退回对应账户
        $canOriginal = !$isScore && $amount > 0 && $channel !== '' && $channel !== 'balance'
            && $payChannel !== '' && $payChannel !== 'balance';

        $params = [
            'source'     => 3,
            'remark'     => (string)($opts['remark'] ?? '自动退款'),
            'refund_fee' => $amount,
            // 自动退款不经过审核，显式放行待审核单据校验（订单取消/过期时用户申请可能仍在途）
            'force'      => true,
        ];
        // 业务侧差异参数（如商城的库存回补开关），由策略按需读取
        if (array_key_exists('restore_stock', $opts)) {
            $params['restore_stock'] = (bool)$opts['restore_stock'];
        }

        if ($canOriginal) {
            try {
                (new RefundExecutor())->execute($fresh, $params + ['refund_to' => 1]);
                return true;
            } catch (RefundResultUnknownException $e) {
                // 网关结果未知（可能已打款）：严禁回落余额，否则会重复打款；退款单留在「打款中」等对账处理
                Log::error('[售后自动退款] 原路退回结果未知，跳过余额回落，order_no=' . $orderNo . '：' . $e->getMessage());
                return false;
            } catch (RefundPendingException $e) {
                // 渠道已受理、资金未到账：同样不能回落余额，视为已发起退款，等通知/对账收敛
                Log::info('[售后自动退款] 原路退回已受理，等待渠道到账，order_no=' . $orderNo);
                return true;
            } catch (\Throwable $e) {
                // 网关已受理但落库失败时退款单停在「打款中」，此时回落余额会造成重复打款，交给对账处理
                if (self::refundInFlight($app, $orderNo, RefundExecutor::buildRefundNoForOrder($app, $fresh))) {
                    Log::error('[售后自动退款] 原路退回已受理但落库失败，跳过余额回落，order_no=' . $orderNo . '：' . $e->getMessage());
                    return false;
                }
                // 原路失败（渠道未配置/接口报错）→ 回落余额，保证退款不丢失
                Log::warning('[售后自动退款] 原路退回失败，回落余额，order_no=' . $orderNo . '：' . $e->getMessage());
            }
        }

        // 积分订单退回积分；实付 0 的订单无资金可退，走线下登记以收回权益（与旧状态机口径一致）
        $target = $isScore ? 3 : ($amount > 0 ? 0 : 2);
        try {
            (new RefundExecutor())->execute($fresh, $params + ['refund_to' => $target]);
            return true;
        } catch (\Throwable $e) {
            Log::error('[售后自动退款] 失败，order_no=' . $orderNo . '：' . $e->getMessage());
            return false;
        }
    }

    /**
     * 用户申请售后（不直接打款，生成待审核退款单）
     *
     * 退款去向由订单支付能力自动判定，最终仍以后台审核结果为准。
     *
     * @param array $order  订单数据（需含 id 或 order_no）
     * @param array $params 申请参数：remark / items
     * @return array refund_no / status / refund_to / refund_fee
     * @throws \Exception
     */
    public static function apply(array $order, array $params = []): array
    {
        $orderId = intval($order['id'] ?? 0);
        $orderNo = (string)($order['order_no'] ?? '');
        if ($orderId <= 0 && $orderNo === '') {
            throw new \Exception('订单参数错误');
        }

        $fresh = $orderId > 0
            ? Db::name('orders')->where('id', $orderId)->find()
            : Db::name('orders')->where('order_no', $orderNo)->find();
        if (empty($fresh)) {
            throw new \Exception('订单不存在');
        }
        // 用户主动申请统一拦截已删除订单：status=-1 的订单仍可能收到支付回调，
        // 但那条链路走 autoRefund / enqueueManual，不经过 apply。
        if (intval($fresh['status'] ?? 0) === -1) {
            throw new \Exception('该订单已删除，无法申请退款');
        }
        // 卡项订单为虚拟商品，任何应用、任何入口都不接受退款申请
        if (self::isVipCardOrder($fresh)) {
            throw new \Exception(self::VIP_CARD_REFUND_DENIED);
        }
        $orderRefundFlag = intval($fresh['refund'] ?? 0);
        // 本地生活部分退款：历史数据完成后仍保留 refund=4 且 paid=1/refund_status=1，
        // 只要还有未核销份就允许再次申请，申请前先回退订单退款标记（新数据由策略在完成时回退）。
        $legacyLocalPartial = (string)($fresh['app'] ?? '') === 'local'
            && $orderRefundFlag === 4
            && intval($fresh['paid'] ?? 0) === 1
            && intval($fresh['refund_status'] ?? 0) === 1;
        if ($orderRefundFlag === 4 && !$legacyLocalPartial) {
            throw new \Exception('该订单已完成退款');
        }
        if ($legacyLocalPartial) {
            Db::name('orders')
                ->where('id', intval($fresh['id']))
                ->where('refund', 4)
                ->update(['refund' => 0, 'update_time' => time()]);
            $fresh['refund'] = 0;
            $orderRefundFlag = 0;
        }
        if (in_array($orderRefundFlag, [2, 3], true)) {
            throw new \Exception('订单退货处理中，暂不可申请退款');
        }
        // 未支付订单没有资金可退；同时拦截「paid=0 但 paid_fee>0」的回调中间态，
        // 避免生成待审核单后在审核打款阶段才因订单未支付失败、资金与单据不一致
        if (intval($fresh['paid'] ?? 0) !== 1) {
            throw new \Exception('订单未支付，无法申请退款');
        }

        $app = (string)($fresh['app'] ?? '');
        if (!self::supports($app)) {
            throw new \Exception('该应用暂未接入售后申请流程');
        }

        $policy = PolicyRegistry::resolve($app);
        // 可选策略能力：虚拟商品等业务可关闭用户端自助申请，仅保留后台人工退款。
        // 使用 method_exists 兼容未实现该方法的策略，且不改 RefundPolicyInterface。
        if (method_exists($policy, 'allowUserApply') && !$policy->allowUserApply()) {
            throw new \Exception('该订单不支持在线申请退款，请联系商家处理');
        }
        $items = (array)($params['items'] ?? []);
        // 现有各应用策略均按整单计价，items 不参与金额与库存/权益回收；
        // 显式拒绝，避免「标记部分退款、实际按整单打款」的账实不符。
        if (!empty($items)) {
            throw new \Exception('暂不支持按商品明细部分退款，请按整单申请');
        }
        $amount = $policy->refundableAmount($fresh, $items);
        if ($amount < 0) {
            throw new \Exception('退款金额异常');
        }
        $target = self::decideTarget($fresh, $policy, $amount, $items);
        $remark = trim((string)($params['remark'] ?? ''));
        // 与执行器同一口径校验，避免审核时才暴露不可退问题
        $policy->validate($fresh, [
            'refund_to'  => $target,
            'refund_fee' => $amount,
            'remark'     => $remark,
            'source'     => 1,
        ]);

        $refundNo = RefundExecutor::buildRefundNoForOrder($app, $fresh);
        $now = time();
        $orderRefund = 0;
        // 当前各应用均为整单退款：items 已在上方显式拒绝，退款类型固定为整单。
        // 金额与整单可退金额相同时不能据此推断「部分退款」；部分退款需单独接入金额/明细口径。
        $refundType = 1;

        Db::startTrans();
        try {
            // 同一订单固定退款单号，加锁重读保证并发申请只生成一条待审核单
            $exist = Db::name('refund')->where('refund_no', $refundNo)->lock(true)->find();
            if (!empty($exist)) {
                $from = intval($exist['status']);
                if ($from === RefundStatus::COMPLETED) {
                    throw new \Exception('该订单已完成退款');
                }
                if ($from === RefundStatus::PROCESSING) {
                    throw new \Exception('退款正在处理中，请稍后查询');
                }
                if ($from === RefundStatus::RETURNING) {
                    // 退货进行中不可重新申请，否则会覆盖退货单并回退订单状态
                    throw new \Exception('该订单正在退货处理中，暂不可重复申请');
                }
                if ($from === RefundStatus::WAIT_AUDIT) {
                    // 重复申请：幂等返回既有待审核单，避免反复提交
                    // 但订单侧可能因取消/人工改单被重置为 0/-1，这里同步回「申请中」，避免单据与订单状态脱节
                    Db::name('orders')
                        ->where('id', intval($fresh['id']))
                        ->whereIn('refund', [0, -1])
                        ->update(['refund' => 1, 'update_time' => $now]);
                    Db::commit();
                    return [
                        'refund_no'  => $refundNo,
                        'order_no'   => (string)$fresh['order_no'],
                        'status'     => RefundStatus::WAIT_AUDIT,
                        'refund_to'  => intval($exist['refund_to']),
                        'refund_fee' => intval($exist['refund_fee']),
                    ];
                }
                if ($from === RefundStatus::AGREED) {
                    // 已同意待重试（打款失败）：重复提交幂等返回，保留失败凭证、退款去向与 7 天对账期限，
                    // 避免用户一次重复提交就把待重试单重置为待审核、清空 gateway_result
                    Db::name('orders')
                        ->where('id', intval($fresh['id']))
                        ->whereIn('refund', [0, -1])
                        ->update(['refund' => 1, 'update_time' => $now]);
                    Db::commit();
                    return [
                        'refund_no'  => $refundNo,
                        'order_no'   => (string)$fresh['order_no'],
                        'status'     => RefundStatus::AGREED,
                        'refund_to'  => intval($exist['refund_to']),
                        'refund_fee' => intval($exist['refund_fee']),
                    ];
                }
                // 已拒绝/已关闭：允许用户重新提交，重置为待审核
                Db::name('refund')->where('id', intval($exist['id']))->update([
                    'type'            => $refundType,
                    'status'          => RefundStatus::WAIT_AUDIT,
                    'refund_fee'           => $amount,
                    // 用户申请默认运费不退；含运费全退只能由后台确认退货时显式选择
                    'include_delivery_fee' => 0,
                    'refund_to'            => $target,
                    'reason'               => $remark,
                    'source'               => 1,
                    'out_refund_no'   => null,
                    'gateway_result'  => null,
                    'complete_time'   => 0,
                    // 重新申请必须清空上一轮的退货物流，否则用户端以「return_no 已有值」为条件
                    // 隐藏「填写退货物流」入口，再次同意退货后买家无处补填
                    'return_company'  => '',
                    'return_no'       => '',
                    'return_time'     => 0,
                    // 新一轮申请不继承上一轮的「已收到退回商品」决策，必须由后台重新确认
                    'goods_received'  => 0,
                    // 重新申请须重置创建时间，否则超时关闭任务会按旧申请时间立即关闭新单
                    'create_time'     => $now,
                    'update_time'     => $now,
                ]);
                RefundLog::write($refundNo, (string)$fresh['order_no'], $from, RefundStatus::WAIT_AUDIT, '用户重新申请售后', $remark, 1, intval($fresh['uid'] ?? 0));
            } else {
                (new Refund())->edit([
                    'refund_no'    => $refundNo,
                    'order_no'     => (string)$fresh['order_no'],
                    'order_id'     => intval($fresh['id'] ?? 0),
                    'app'          => $app,
                    'shopid'       => intval($fresh['shopid'] ?? 0),
                    'uid'          => intval($fresh['uid'] ?? 0),
                    'type'         => $refundType,
                    'status'       => RefundStatus::WAIT_AUDIT,
                    'order_fee'    => intval($fresh['paid_fee'] ?? 0),
                    'refund_fee'           => $amount,
                    // 用户申请默认运费不退；含运费全退只能由后台确认退货时显式选择
                    'include_delivery_fee' => 0,
                    'refund_to'            => $target,
                    'reason'               => $remark,
                    'source'               => 1,
                    'complete_time'        => 0,
                    'create_time'  => $now,
                    'update_time'  => $now,
                ]);
                RefundLog::write($refundNo, (string)$fresh['order_no'], 0, RefundStatus::WAIT_AUDIT, '用户申请售后', $remark, 1, intval($fresh['uid'] ?? 0));
            }

            // 订单侧仅标记「申请中」，权益与实际打款在审核通过后执行
            $affected = Db::name('orders')
                ->where('id', intval($fresh['id']))
                ->where('refund', '<>', 4)
                ->update(['refund' => 1, 'update_time' => $now]);
            if (intval($affected) !== 1) {
                $current = Db::name('orders')->where('id', intval($fresh['id']))->value('refund');
                if (intval($current) === 4) {
                    throw new \Exception('该订单已完成退款');
                }
            }
            $orderRefund = 1;

            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            // 并发双击：另一请求已按唯一键插入同一退款单，按幂等返回既有待审核单
            if (self::isDuplicateKey($e)) {
                $exist = Db::name('refund')->where('refund_no', $refundNo)->find();
                if (!empty($exist) && intval($exist['status']) === RefundStatus::WAIT_AUDIT) {
                    Db::name('orders')
                        ->where('id', intval($fresh['id']))
                        ->whereIn('refund', [0, -1])
                        ->update(['refund' => 1, 'update_time' => $now]);
                    return [
                        'refund_no'  => $refundNo,
                        'order_no'   => (string)$fresh['order_no'],
                        'status'     => RefundStatus::WAIT_AUDIT,
                        'refund_to'  => intval($exist['refund_to']),
                        'refund_fee' => intval($exist['refund_fee']),
                    ];
                }
            }
            throw $e;
        }

        Log::info('[售后申请] order_no=' . $fresh['order_no'] . '，refund_no=' . $refundNo . '，refund_to=' . $target);

        // 售后进度：事务提交后通知用户与运营，失败不影响申请结果
        self::notifyProgress($refundNo, 'apply', '售后申请已提交，等待商家审核');
        self::notifyAppliedToAdmin(
            $refundNo,
            (string)$fresh['order_no'],
            (string)($fresh['app'] ?? ''),
            intval($amount),
            intval($now)
        );

        return [
            'refund_no'  => $refundNo,
            'order_no'   => (string)$fresh['order_no'],
            'status'     => RefundStatus::WAIT_AUDIT,
            'refund_to'  => $target,
            'refund_fee' => $amount,
            'order_refund' => $orderRefund,
        ];
    }

    /**
     * 惰性补建售后单（历史数据迁移）
     *
     * 接入统一售后前，退款申请只写订单 refund=1/2，没有对应售后单，后台既看不到申请记录，
     * 也无法走统一审核打款。后台处理这类订单时按订单当前退款状态补建售后单
     * （申请中→待审核，退货中→退货中）；已存在售后单时原样返回，不做任何改动。
     *
     * @param array $order 订单数据（需含 id 或 order_no）
     * @return string|null 售后单号，无需补建时返回 null
     * @throws \Exception
     */
    public static function ensureDoc(array $order): ?string
    {
        $orderId = intval($order['id'] ?? 0);
        $orderNo = (string)($order['order_no'] ?? '');
        if ($orderId <= 0 && $orderNo === '') {
            return null;
        }

        $fresh = $orderId > 0
            ? Db::name('orders')->where('id', $orderId)->find()
            : Db::name('orders')->where('order_no', $orderNo)->find();
        if (empty($fresh)) {
            return null;
        }
        $app = (string)($fresh['app'] ?? '');
        if (!self::supports($app)) {
            return null;
        }
        // 仅申请中/退货中的历史订单需要补建，其他状态说明没有在途售后
        $orderRefund = intval($fresh['refund'] ?? 0);
        if (!in_array($orderRefund, [1, 2], true)) {
            return null;
        }

        $refundNo = RefundExecutor::buildRefundNoForOrder($app, $fresh);
        Db::startTrans();
        try {
            $exist = Db::name('refund')->where('refund_no', $refundNo)->lock(true)->find();
            if (!empty($exist)) {
                Db::commit();
                return (string)$exist['refund_no'];
            }

            $policy = PolicyRegistry::resolve($app);
            $amount = $policy->refundableAmount($fresh);
            $target = self::decideTarget($fresh, $policy, $amount);
            // 订单已处于退货中时补建为退货中，后续可直接「确认收货并打款」
            $status = $orderRefund === 2 ? RefundStatus::RETURNING : RefundStatus::WAIT_AUDIT;
            $now = time();
            (new Refund())->edit([
                'refund_no'     => $refundNo,
                'order_no'      => (string)$fresh['order_no'],
                'order_id'      => intval($fresh['id'] ?? 0),
                'app'           => $app,
                'shopid'        => intval($fresh['shopid'] ?? 0),
                'uid'           => intval($fresh['uid'] ?? 0),
                'type'          => 1,
                'status'        => $status,
                'order_fee'     => intval($fresh['paid_fee'] ?? 0),
                'refund_fee'    => $amount,
                'refund_to'     => $target,
                'reason'        => '历史退款申请补建',
                'source'        => 2,
                'complete_time' => 0,
                'create_time'   => $now,
                'update_time'   => $now,
            ]);
            RefundLog::write($refundNo, (string)$fresh['order_no'], 0, $status, '历史退款申请补建售后单', '', 2, 0);
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            // 并发补建：唯一键冲突说明另一方已补建成功，按幂等返回
            if (self::isDuplicateKey($e)) {
                return $refundNo;
            }
            throw $e;
        }

        Log::info('[售后] 历史退款申请补建售后单，order_no=' . $fresh['order_no'] . '，refund_no=' . $refundNo);
        return $refundNo;
    }

    /**
     * 自动退款失败 / 定时补偿转人工：事务内补建待审核售后单并标记订单申请中
     *
     * 取代调用方直接写 orders.refund=1，保证「订单状态」与「售后单」同时产生，
     * 后台可见、可审核；同一订单按固定单号幂等，重复触发不产生第二张单。
     * 本方法只建单，绝不触发打款。
     *
     * @param array  $order  订单数据（需含 id 或 order_no）
     * @param string $reason 转入队列原因（自动退款失败原因 / 业务说明）
     * @param int    $source 来源：1用户申请 2后台手动 3自动退款
     * @return array refund_no / status / created / order_refund
     * @throws \Exception
     */
    public static function enqueueManual(array $order, string $reason = '', int $source = 3): array
    {
        $orderId = intval($order['id'] ?? 0);
        $orderNo = (string)($order['order_no'] ?? '');
        if ($orderId <= 0 && $orderNo === '') {
            throw new \Exception('订单参数错误');
        }

        $fresh = $orderId > 0
            ? Db::name('orders')->where('id', $orderId)->find()
            : Db::name('orders')->where('order_no', $orderNo)->find();
        if (empty($fresh)) {
            throw new \Exception('订单不存在');
        }

        $current = intval($fresh['refund'] ?? 0);
        if ($current === 4) {
            throw new \Exception('该订单已完成退款');
        }
        // 卡项订单为虚拟商品，不允许新建人工退款单（历史单据仍可由后台拒绝/关闭）
        if (self::isVipCardOrder($fresh)) {
            throw new \Exception(self::VIP_CARD_REFUND_DENIED);
        }

        $app = (string)($fresh['app'] ?? '');
        $orderNo = (string)$fresh['order_no'];
        $refundNo = RefundExecutor::buildRefundNoForOrder($app, $fresh);
        $now = time();
        $remark = mb_substr($reason !== '' ? $reason : '自动退款失败转人工处理', 0, 255);

        Db::startTrans();
        try {
            $exist = Db::name('refund')->where('refund_no', $refundNo)->lock(true)->find();
            if (!empty($exist)) {
                $from = intval($exist['status']);
                if (in_array($from, [RefundStatus::COMPLETED, RefundStatus::PROCESSING, RefundStatus::RETURNING], true)) {
                    throw new \Exception('该订单退款正在处理中或已完成，请勿重复转入人工队列');
                }
                // 已拒绝/已关闭的单据不能按原结论直接打款（执行器也会拒绝已拒绝单据），
                // 但业务触发的退款（拼团失败、订单取消等）是既定事实，必须给后台一个可审核的入口：
                // 这里把单据重置为「待审核」并重新标记订单申请中，由人工审核后执行，
                // 避免「用户申请被拒 → 业务必须退款」时自动退款永久失败、订单无限重试。
                if (!in_array($from, [RefundStatus::REJECTED, RefundStatus::CLOSED], true)) {
                    // 待审核/已同意：保留现有审核结论，按幂等返回；
                    // 同时把订单侧兜底对齐（订单曾被人为回置为 0/-1 时，单据仍与该订单在途）
                    Db::name('orders')
                        ->where('id', intval($fresh['id']))
                        ->whereIn('refund', [0, -1])
                        ->update(['refund' => 1, 'update_time' => $now]);
                    Db::commit();
                    return [
                        'refund_no'    => $refundNo,
                        'status'       => $from,
                        'created'      => false,
                        'order_refund' => 1,
                    ];
                }
                $amount = 0;
                $target = 0;
                if (self::supports($app)) {
                    $policy = PolicyRegistry::resolve($app);
                    $amount = $policy->refundableAmount($fresh);
                    $target = self::decideTarget($fresh, $policy, $amount);
                }
                Db::name('refund')->where('id', intval($exist['id']))->update([
                    // 人工队列金额即整单可退金额（运费等不可退部分已由策略剔除），标记为全额退款
                    'type'           => 1,
                    'status'         => RefundStatus::WAIT_AUDIT,
                    'refund_fee'     => $amount,
                    'refund_to'      => $target,
                    'reason'         => $remark,
                    'source'         => in_array($source, [1, 2, 3], true) ? $source : 3,
                    'out_refund_no'  => null,
                    'gateway_result' => null,
                    'complete_time'  => 0,
                    'return_company' => '',
                    'return_no'      => '',
                    'return_time'    => 0,
                    'create_time'    => $now,
                    'update_time'    => $now,
                ]);
                RefundLog::write($refundNo, $orderNo, $from, RefundStatus::WAIT_AUDIT, '重新转入后台退款队列', $remark, 0, 0);
                Db::name('orders')
                    ->where('id', intval($fresh['id']))
                    ->whereIn('refund', [0, -1])
                    ->update(['refund' => 1, 'update_time' => $now]);
                Db::commit();
                return [
                    'refund_no'    => $refundNo,
                    'status'       => RefundStatus::WAIT_AUDIT,
                    'created'      => true,
                    'order_refund' => 1,
                ];
            }

            $amount = 0;
            $target = 0;
            if (self::supports($app)) {
                $policy = PolicyRegistry::resolve($app);
                $amount = $policy->refundableAmount($fresh);
                $target = self::decideTarget($fresh, $policy, $amount);
            } else {
                // 未接入策略时仍补建单据保证后台可见，后续审核由执行器按策略解析结果决定
                Log::warning('[售后] 应用未接入售后策略，仅补建人工待审单，order_no=' . $orderNo . '，app=' . $app);
            }

            (new Refund())->edit([
                'refund_no'     => $refundNo,
                'order_no'      => $orderNo,
                'order_id'      => intval($fresh['id'] ?? 0),
                'app'           => $app,
                'shopid'        => intval($fresh['shopid'] ?? 0),
                'uid'           => intval($fresh['uid'] ?? 0),
                'type'          => 1,
                'status'        => RefundStatus::WAIT_AUDIT,
                'order_fee'     => intval($fresh['paid_fee'] ?? 0),
                'refund_fee'    => $amount,
                'refund_to'     => $target,
                'reason'        => $remark,
                'source'        => in_array($source, [1, 2, 3], true) ? $source : 3,
                'complete_time' => 0,
                'create_time'   => $now,
                'update_time'   => $now,
            ]);
            RefundLog::write($refundNo, $orderNo, 0, RefundStatus::WAIT_AUDIT, '转入后台退款队列', $remark, 0, 0);

            // 仅在「未申请/已拒绝」时置申请中，避免覆盖退货中/已退货等在途状态
            $affected = Db::name('orders')
                ->where('id', intval($fresh['id']))
                ->where('refund', 'in', [0, -1])
                ->update(['refund' => 1, 'update_time' => $now]);
            $orderRefund = intval($affected) === 1 ? 1 : $current;

            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            // 并发补建：唯一键冲突说明另一方已建单，按幂等返回
            if (self::isDuplicateKey($e)) {
                $exist = Db::name('refund')->where('refund_no', $refundNo)->find();
                if (!empty($exist)) {
                    return [
                        'refund_no'    => $refundNo,
                        'status'       => intval($exist['status']),
                        'created'      => false,
                        'order_refund' => $current,
                    ];
                }
            }
            throw $e;
        }

        Log::info('[售后] 转入后台退款队列，order_no=' . $orderNo . '，refund_no=' . $refundNo . '，reason=' . $remark);

        return [
            'refund_no'    => $refundNo,
            'status'       => RefundStatus::WAIT_AUDIT,
            'created'      => true,
            'order_refund' => $orderRefund,
        ];
    }

    /**
     * 重新处理已结束的售后单（后台人工重开）
     *
     * 拒绝/打款失败关闭的售后单在订单侧已恢复为未申请状态，后台没有入口再次处理，
     * 只能等用户重新申请。由管理员显式重开后回到「待审核」，订单同步回到「申请中」，
     * 之后可正常走审核打款流程。
     *
     * @param string $refundNo 退款单号
     * @param array  $operator 操作人信息（id）
     * @param string $remark   重开原因
     * @return array refund_no / status / refund_to / refund_fee
     * @throws \Exception
     */
    public static function reopen(string $refundNo, array $operator = [], string $remark = ''): array
    {
        if ($refundNo === '') {
            throw new \Exception('退款单号不能为空');
        }

        Db::startTrans();
        try {
            $doc = Db::name('refund')->where('refund_no', $refundNo)->lock(true)->find();
            if (empty($doc)) {
                throw new \Exception('售后单不存在');
            }
            $from = intval($doc['status']);
            if (!in_array($from, [RefundStatus::REJECTED, RefundStatus::CLOSED], true)) {
                throw new \Exception('该售后单当前状态不支持重新处理');
            }
            $order = Db::name('orders')->where('order_no', (string)$doc['order_no'])->find();
            if (empty($order)) {
                throw new \Exception('订单不存在');
            }
            if (intval($order['refund'] ?? 0) === 4) {
                throw new \Exception('该订单已完成退款，无需重新处理');
            }

            // 按当前订单重新计算应退金额与去向，避免历史单据金额与最新口径不一致导致执行器拒绝
            $policy = PolicyRegistry::resolve((string)$doc['app']);
            $amount = $policy->refundableAmount($order);
            $target = intval($doc['refund_to']);
            if (!in_array($target, $policy->allowedTargets($order), true)) {
                $target = self::decideTarget($order, $policy, $amount);
            }

            $now = time();
            Db::name('refund')->where('id', intval($doc['id']))->update([
                'status'        => RefundStatus::WAIT_AUDIT,
                'refund_fee'    => $amount,
                'refund_to'     => $target,
                'complete_time' => 0,
                // 重新处理等同重新走一轮审核：清空上一轮的运费方案与网关痕迹，
                // 否则 refundableAmount 重算为「不含运费」，approve 却沿用旧 include_delivery_fee=1 又算回全额
                'include_delivery_fee' => 0,
                'gateway_result'       => null,
                'out_refund_no'        => '',
                // 重新处理等同重新走一轮审核：清空上一轮退货物流，否则用户端不会再出现「填写退货物流」入口
                'return_company' => '',
                'return_no'      => '',
                'return_time'    => 0,
                // 新一轮审核不继承上一轮的「已收到退回商品」决策
                'goods_received' => 0,
                // 重置创建时间，避免超时关闭任务按旧申请时间立即关闭重开的单据
                'create_time'   => $now,
                'update_time'   => $now,
            ]);
            $affected = Db::name('orders')
                ->where('id', intval($order['id']))
                ->where('refund', '<>', 4)
                ->update(['refund' => 1, 'update_time' => $now]);
            // 订单本已是「申请中」且同一秒写入时受影响行数可能为 0，不能直接判为状态冲突
            if (intval($affected) !== 1
                && intval(Db::name('orders')->where('id', intval($order['id']))->value('refund')) !== 1) {
                throw new \Exception('订单状态已变更，请刷新后重试');
            }
            RefundLog::write($refundNo, (string)$doc['order_no'], $from, RefundStatus::WAIT_AUDIT, '后台重新处理售后', $remark, 2, self::operatorId($operator));
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        Log::info('[售后] 后台重新处理售后单，refund_no=' . $refundNo);
        return [
            'refund_no'  => $refundNo,
            'status'     => RefundStatus::WAIT_AUDIT,
            'refund_to'  => intval($target),
            'refund_fee' => intval($amount),
        ];
    }

    /**
     * 用户查询售后详情与处理进度
     *
     * @param string $orderNo 订单号
     * @param int    $uid     当前用户ID
     * @return array refund（无售后单时为 null）/ logs
     * @throws \Exception
     */
    public static function userDetail(string $orderNo, int $uid): array
    {
        if ($orderNo === '' || $uid <= 0) {
            throw new \Exception('订单参数错误');
        }
        $order = Db::name('orders')->where('order_no', $orderNo)->find();
        if (empty($order) || intval($order['uid'] ?? 0) !== $uid) {
            throw new \Exception('订单不存在');
        }
        $refund = RefundQuery::latestByOrderNo($orderNo);
        if (empty($refund)) {
            return ['refund' => null, 'logs' => []];
        }
        // 与后台/通用订单详情统一展示口径：补充退款单位（元/积分）与可选退款去向
        $refund = RefundQuery::decorate($refund, $order);
        $logs = Db::name('refund_log')
            ->where('refund_no', (string)$refund['refund_no'])
            ->order('id desc')
            ->select()
            ->toArray();
        $logs = array_map(function (array $log) {
            return [
                'action'        => (string)($log['action'] ?? ''),
                'remark'        => (string)($log['remark'] ?? ''),
                'operator_type' => intval($log['operator_type'] ?? 0),
                'create_time'   => !empty($log['create_time']) ? date('Y-m-d H:i:s', intval($log['create_time'])) : '',
            ];
        }, $logs);
        return ['refund' => $refund, 'logs' => $logs];
    }

    /**
     * 用户撤销售后申请（待审核；退货中且尚未寄回时可撤销）
     *
     * @param string $refundNo 退款单号
     * @param int    $uid      当前用户ID
     * @param string $remark   撤销原因
     * @return void
     * @throws \Exception
     */
    public static function cancelByUser(string $refundNo, int $uid, string $remark = ''): void
    {
        if ($refundNo === '' || $uid <= 0) {
            throw new \Exception('售后单参数错误');
        }
        Db::startTrans();
        try {
            $row = Db::name('refund')->where('refund_no', $refundNo)->lock(true)->find();
            if (empty($row) || intval($row['uid'] ?? 0) !== $uid) {
                throw new \Exception('售后单不存在');
            }
            $from = intval($row['status']);
            // 待审核允许撤销；退货中仅在买家尚未寄回（无物流单号）时允许撤销，
            // 否则会出现「货已寄出、售后单关闭、商家无单据可确认收货打款」的钱货两空风险。
            $cancelable = [RefundStatus::WAIT_AUDIT, RefundStatus::RETURNING];
            if (!in_array($from, $cancelable, true)) {
                throw new \Exception('当前售后状态不可撤销，请联系客服');
            }
            if ($from === RefundStatus::RETURNING && trim((string)($row['return_no'] ?? '')) !== '') {
                throw new \Exception('商品已寄回，请联系商家处理，勿自行撤销退货');
            }
            $now = time();
            $affected = Db::name('refund')
                ->where('id', intval($row['id']))
                ->where('status', 'in', $cancelable)
                ->update([
                    'status'        => RefundStatus::CLOSED,
                    'complete_time' => $now,
                    'update_time'   => $now,
                ]);
            if ($affected !== 1) {
                throw new \Exception('售后单状态已变更，请刷新后重试');
            }
            $orderAffected = self::updateOrderRefund($row, 0, [1, 2], $now);
            if (intval($orderAffected) !== 1) {
                throw new \Exception('订单退款状态已变更，请刷新后重试');
            }
            RefundLog::write($refundNo, (string)$row['order_no'], $from, RefundStatus::CLOSED, $from === RefundStatus::RETURNING ? '用户撤销退货申请' : '用户撤销售后申请', $remark, 1, $uid);
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }
        Log::info('[售后] 用户撤销售后申请，refund_no=' . $refundNo);
        self::notifyProgress($refundNo, 'cancel', '售后申请已撤销', $remark);
    }

    /**
     * 用户填写退货物流（退货中单据）
     *
     * @param string $refundNo  退款单号
     * @param int    $uid       当前用户ID
     * @param string $company   物流公司
     * @param string $logisticNo 物流单号
     * @return array 最新售后单信息
     * @throws \Exception
     */
    public static function submitReturnLogistics(string $refundNo, int $uid, string $company, string $logisticNo): array
    {
        $company = trim($company);
        $logisticNo = trim($logisticNo);
        if ($refundNo === '' || $uid <= 0) {
            throw new \Exception('售后单参数错误');
        }
        if ($company === '' || $logisticNo === '') {
            throw new \Exception('请填写退货物流公司与单号');
        }
        Db::startTrans();
        try {
            $row = Db::name('refund')->where('refund_no', $refundNo)->lock(true)->find();
            if (empty($row) || intval($row['uid'] ?? 0) !== $uid) {
                throw new \Exception('售后单不存在');
            }
            if (intval($row['status']) !== RefundStatus::RETURNING) {
                throw new \Exception('当前售后状态无需填写退货物流');
            }
            $now = time();
            // 允许更正单号，但保留首次寄回时间作为在途缓冲起点，避免反复改单号无限延长超时窗口
            $isUpdate = trim((string)($row['return_no'] ?? '')) !== '';
            $returnTime = intval($row['return_time'] ?? 0) > 0 ? intval($row['return_time']) : $now;
            Db::name('refund')->where('id', intval($row['id']))->update([
                'return_company' => $company,
                'return_no'      => $logisticNo,
                'return_time'    => $returnTime,
                'update_time'    => $now,
            ]);
            RefundLog::write(
                $refundNo,
                (string)$row['order_no'],
                RefundStatus::RETURNING,
                RefundStatus::RETURNING,
                $isUpdate ? '买家修改退货物流' : '买家填写退货物流',
                $company . ' ' . $logisticNo,
                1,
                $uid
            );
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }
        self::notifyReturnLogisticToAdmin(
            $refundNo,
            (string)$row['order_no'],
            (string)$row['app'],
            $company,
            $logisticNo,
            $returnTime,
            $now
        );
        return (array)RefundQuery::latestByOrderNo((string)$row['order_no']);
    }

    /**
     * 审核通过：状态置「已同意」后走公共执行器打款
     *
     * 原路退回失败且网关未受理时自动回落余额，保证资金不挂账；其他失败保留「已同意」等待重试。
     *
     * @param string $refundNo 退款单号
     * @param array  $operator 操作人：id / name
     * @param string $remark   审核备注
     * @param array  $options  附加退款参数（如 minishop 的 restore_stock 库存回补开关；
     *                          goods_received=true 表示已收到买家退回商品，用于放行「退货中」单据打款；
     *                          fallback_to_balance=false 表示原路失败时不自动回落余额，交由管理员改选；
     *                          其余键如 refund_to / force / source / items 透传给执行器）
     * @return array
     * @throws \Exception
     */
    public static function approve(string $refundNo, array $operator = [], string $remark = '', array $options = []): array
    {
        // 打款意图显式传入，避免并发「同意退货」后按退款口径直接打款
        $goodsReceived = (bool)($options['goods_received'] ?? false);
        unset($options['goods_received']);
        // 原路退回失败是否自动回落余额：默认回落（与原有行为一致），
        // 后台审核可显式传 false，把失败交回管理员改选退款方式，避免静默降级。
        $allowFallback = (bool)($options['fallback_to_balance'] ?? true);
        unset($options['fallback_to_balance']);

        $row = Db::name('refund')->where('refund_no', $refundNo)->find();
        if (empty($row)) {
            throw new \Exception('退款单不存在');
        }
        // 「已收到退回商品」是退货确认时做出的决策，必须跨重试保留：
        // 本次未显式传入时沿用售后单持久化值，确保异步到账/对账重试仍按已收货口径回补库存
        if (!$goodsReceived && intval($row['goods_received'] ?? 0) === 1) {
            $goodsReceived = true;
        }
        // 已确认收到退回商品时，库存回补不再受「订单是否已发货」影响
        if ($goodsReceived) {
            $options['restore_stock'] = true;
        }
        // 「全额退款含运费」以售后单持久化值为准；本次显式传参可覆盖，未传则沿用历史决策
        $includeDeliveryFee = array_key_exists('include_delivery_fee', $options)
            ? (intval($options['include_delivery_fee']) === 1 ? 1 : 0)
            : intval($row['include_delivery_fee'] ?? 0);
        unset($options['include_delivery_fee']);
        $from = intval($row['status']);
        if ($from === RefundStatus::COMPLETED) {
            throw new \Exception('该退款单已完成，无需重复审核');
        }
        if ($from === RefundStatus::REJECTED) {
            throw new \Exception('该退款单已拒绝，无法再次审核');
        }
        if ($from === RefundStatus::PROCESSING) {
            throw new \Exception('退款正在处理中，请稍后查询');
        }

        $order = Db::name('orders')->where('id', intval($row['order_id']))->find();
        if (empty($order)) {
            $order = Db::name('orders')->where('order_no', (string)$row['order_no'])->find();
        }
        if (empty($order)) {
            throw new \Exception('订单不存在，无法退款');
        }
        $orderRefundFlag = intval($order['refund'] ?? 0);
        if ($orderRefundFlag === 4) {
            throw new \Exception('该订单已完成退款，请刷新后查看');
        }
        // 订单侧闸门：用户撤销 / 人工关闭 / 退货超时关闭都会把订单 refund 回退为 0/-1。
        // approve() 的 fromStatuses 兼容 CLOSED 单据重试（渠道失败后回置），但前提是订单仍在
        // 售后流程中；否则滞后的审核会把已关闭单据复活为 AGREED 并完成打款。
        if (!in_array($orderRefundFlag, [1, 2], true)) {
            throw new \Exception('订单已不在退款流程中，请刷新后重试');
        }
        // 退货中（含历史遗留「已同意」但订单仍为退货中）必须先收到商品再打款
        $waitingReturn = $from === RefundStatus::RETURNING || $orderRefundFlag === 2;
        if ($waitingReturn && !$goodsReceived) {
            throw new \Exception('买家尚未退回商品，请收到商品后再确认退款');
        }

        // 退款口径变更后（如未发货改为全额退还运费），在途待审核单据仍保存旧金额，
        // 执行器会做金额复核并拒绝；这里先按最新策略校正单据金额，避免在途售后卡死。
        if ((string)$row['app'] === 'minishop') {
            $policy = PolicyRegistry::resolve((string)$row['app']);
            // 已收到退回商品且选择「全额退款（含运费）」时，按持久化决策校正单据金额
            $policyOrder = $order;
            if ($includeDeliveryFee === 1) {
                $policyOrder['refund_include_delivery_fee'] = 1;
            }
            $currentAmount = $policy->refundableAmount($policyOrder);
            $storedInclude = intval($row['include_delivery_fee'] ?? 0);
            $amountChanged = $currentAmount !== intval($row['refund_fee']);
            $includeChanged = $includeDeliveryFee !== $storedInclude;
            if ($amountChanged || $includeChanged) {
                $update = ['update_time' => time()];
                if ($amountChanged) {
                    $update['refund_fee'] = $currentAmount;
                }
                if ($includeChanged) {
                    $update['include_delivery_fee'] = $includeDeliveryFee;
                }
                Db::name('refund')->where('id', intval($row['id']))->update($update);
                $remarks = [];
                if ($amountChanged) {
                    $remarks[] = '原金额 ' . intval($row['refund_fee']) . ' 分，新金额 ' . $currentAmount . ' 分';
                }
                if ($includeChanged) {
                    $remarks[] = '含运费 ' . $storedInclude . '→' . $includeDeliveryFee;
                }
                RefundLog::write(
                    $refundNo,
                    (string)$row['order_no'],
                    $from,
                    $from,
                    '按最新退款口径校正金额',
                    implode('；', $remarks),
                    2,
                    self::operatorId($operator)
                );
                $row['refund_fee'] = $currentAmount;
                $row['include_delivery_fee'] = $includeDeliveryFee;
            }
        }

        $now = time();
        // 审核时可改判退款去向（如积分订单退积分、线下人工处理），未指定则沿用申请时的去向。
        // 必须先校验再置「已同意」并写「审核通过」日志，避免非法去向留下不一致的状态与日志
        if (array_key_exists('refund_to', $options)) {
            $targetOverride = intval($options['refund_to']);
            $policy = PolicyRegistry::resolve((string)$row['app']);
            if (!in_array($targetOverride, $policy->allowedTargets($order), true)) {
                throw new \Exception('该订单不支持此退款方式');
            }
            Db::name('refund')->where('id', intval($row['id']))->update([
                'refund_to'   => $targetOverride,
                'update_time' => $now,
            ]);
            $row['refund_to'] = $targetOverride;
        }
        // 已同意单直接重试打款，无需再次变更状态（避免同秒重试时受影响行数为 0 被误判为状态冲突）
        if ($from !== RefundStatus::AGREED) {
            // 退货中单据在确认收到商品后同样收敛为「已同意」，与退款单并行审批互斥
            $fromStatuses = $from === RefundStatus::RETURNING
                ? [RefundStatus::RETURNING]
                : [RefundStatus::WAIT_AUDIT, RefundStatus::CLOSED];
            $affected = Db::name('refund')
                ->where('id', intval($row['id']))
                ->where('status', 'in', $fromStatuses)
                ->update(['status' => RefundStatus::AGREED, 'update_time' => $now]);
            if (intval($affected) !== 1) {
                throw new \Exception('退款单状态已变更，请刷新后重试');
            }
        }
        // 持久化「已收到退回商品」决策：原路退款可能异步到账，后续通知/对账重试必须沿用本次确认，
        // 否则已发货实物订单会因「未收货」被跳过库存回补
        if ($goodsReceived && intval($row['goods_received'] ?? 0) !== 1) {
            Db::name('refund')->where('id', intval($row['id']))->update([
                'goods_received' => 1,
                'update_time'    => $now,
            ]);
            $row['goods_received'] = 1;
        }
        RefundLog::write($refundNo, (string)$row['order_no'], $from, RefundStatus::AGREED, $from === RefundStatus::AGREED ? '重新打款' : '审核通过', $remark, 2, self::operatorId($operator));

        $params = $options + [
            'app'                  => (string)$row['app'],
            'refund_to'            => intval($row['refund_to']),
            'refund_fee'           => intval($row['refund_fee']),
            'include_delivery_fee' => $includeDeliveryFee,
            'remark'               => $remark !== '' ? $remark : (string)$row['reason'],
            'source'               => intval($row['source']) ?: 1,
            // 复用售后单自身的退款单号：本地生活多轮部分退款每轮单号不同，
            // 执行器不能按订单重新派生，否则会打到已完成的历史单上。
            'refund_no'            => $refundNo,
            // 打款前由执行器复核单据仍为「已同意」，避免并发拒绝/关闭后继续打款
            'require_doc_status' => RefundStatus::AGREED,
            // 透传给策略：确认收到退回商品时允许回补库存（策略会结合持锁后的订单状态复核）
            'goods_received'     => $goodsReceived,
        ];
        // 打款须在持锁重读后确认订单退款状态与审核时一致，防止并发关单/撤销改变订单状态后仍打款。
        // 所有审核场景都透传此约束（原仅退货打款约束 refund=2），堵住「审核与关闭并发时
        // CLOSED 单据被复活」的竞态窗口。
        $params['require_order_refund'] = $orderRefundFlag;
        if ($waitingReturn) {
            // 退货打款只能是「退货中」，避免审核期间被人工改成其它在途状态后仍打款
            $params['require_order_refund'] = 2;
        } elseif (self::supportsReturnGuard((string)$row['app'], $order)) {
            // 仅对「有实物、发货后必须先退货」的业务（当前为 minishop 实物商品）复核未发货：
            // 审核期间卖家可能已发货（后台发货或 ERP 回调），此时直接打款会「钱已退、货已发」，
            // 必须让管理员改走退货流程，收到退回商品后再打款。
            // 不能无条件加此限制：local 的「按未核销份数退款」、classroom/exam 等虚拟权益退款
            // 发生在订单已核销/已开通之后（status>2），无条件限制会把它们的正常退款全部拦死。
            $params['require_order_max_status'] = 2;
        }

        try {
            $result = (new RefundExecutor())->execute($order, $params);
        } catch (RefundResultUnknownException $e) {
            // 网关结果未知（可能已打款）：退款单保留「打款中」等待对账，
            // 既不能回落余额（重复打款），也不能回置「已同意」（会诱导再次打款）
            Log::error('[售后审核] 原路退回结果未知，保留打款中等待对账，refund_no=' . $refundNo . '：' . $e->getMessage());
            throw $e;
        } catch (RefundPendingException $e) {
            // 渠道已受理、资金未到账：退款单保持「打款中」，不得回落余额，等退款通知/对账收敛
            RefundLog::write($refundNo, (string)$row['order_no'], RefundStatus::AGREED, RefundStatus::PROCESSING, '渠道已受理退款，等待到账', '', 2, self::operatorId($operator));
            Log::info('[售后审核] 原路退回已受理，等待渠道到账，refund_no=' . $refundNo);
            return [
                'refund_to'     => intval($params['refund_to']),
                'refund_no'     => $refundNo,
                'refund_result' => 'PROCESSING',
                'pending'       => true,
            ];
        } catch (\Throwable $e) {
            // 打款失败后若订单已被并发关闭/撤销（refund 不在 1/2），同步终止售后单：
            // 否则单据停留在 AGREED/PROCESSING，hasActive() 会持续阻塞订单生命周期，
            // 而后台再次审核又会被订单侧闸门拦住，形成永久卡死。
            // RefundResultUnknownException 已在上方 catch 单独处理（结果未知不得关闭），不会走到这里。
            $currentOrderRefund = intval(Db::name('orders')->where('id', intval($order['id'] ?? 0))->value('refund'));
            if (!in_array($currentOrderRefund, [1, 2], true)) {
                self::closeAbortedDoc($refundNo, $row, $e->getMessage());
                throw $e;
            }
            // 渠道已确认退款成功（资金已退出）：只允许重试本地落账，
            // 绝不能回落余额或重新发起原路退款，否则就是重复打款
            $freshDoc = Db::name('refund')->where('refund_no', $refundNo)->find();
            if (!empty($freshDoc) && self::hasGatewaySuccess($freshDoc)) {
                self::writeSyncFailureLog(
                    $refundNo,
                    (string)$row['order_no'],
                    intval($freshDoc['status'] ?? RefundStatus::PROCESSING),
                    '渠道已退款成功，本地落账失败：' . $e->getMessage()
                );
                Log::warning('[售后审核] 渠道已退款成功但本地落账失败，禁止重复发起，refund_no=' . $refundNo . '：' . $e->getMessage());
                throw new \Exception('渠道已退款成功，本地落账失败，请稍后重试或联系技术人员处理：' . $e->getMessage());
            }
            // 原路退回失败：网关未受理时回落余额，避免资金挂账
            if ($params['refund_to'] === 1 && $allowFallback
                && !self::refundInFlight((string)$row['app'], (string)$row['order_no'], $refundNo)) {
                $policy = PolicyRegistry::resolve((string)$row['app']);
                if (in_array(0, $policy->allowedTargets($order), true)
                    && self::reopenForBalanceFallback($refundNo, $row, $e->getMessage())) {
                    try {
                        // 记录回落前的原退款去向，余额回落也失败时用于还原，避免下次重试静默改走余额
                        $originalRefundTo = intval($params['refund_to']);
                        // 渠道失败时执行器已把单据置为「已关闭」，必须先回置为「已同意」，
                        // 否则带 require_doc_status=AGREED 的余额重试会被 createPending 拒绝。
                        $affected = Db::name('refund')
                            ->where('id', intval($row['id']))
                            ->where('status', RefundStatus::AGREED)
                            ->update([
                                'refund_to'   => 0,
                                'update_time' => time(),
                            ]);
                        if (intval($affected) !== 1) {
                            throw new \Exception('退款单状态已变更，请刷新后重试');
                        }
                        $params['refund_to'] = 0;
                        $result = (new RefundExecutor())->execute($order, $params);
                        RefundLog::write($refundNo, (string)$row['order_no'], RefundStatus::AGREED, RefundStatus::AGREED, '原路退回失败，回落余额', $e->getMessage(), 2, self::operatorId($operator));
                        Log::warning('[售后审核] 原路退回失败已回落余额，refund_no=' . $refundNo . '：' . $e->getMessage());
                        return self::approveResult($refundNo, $order, $params, $result);
                    } catch (\Throwable $fallbackError) {
                        // 落账/渠道失败后执行器可能留下「处理中」或「已关闭」，回置为「已同意」保留重试入口
                        self::restoreAgreedAfterFailure($refundNo, $row, $fallbackError->getMessage());
                        // 余额回落同样失败：恢复原退款去向，避免管理员下次重试时被静默改走余额
                        Db::name('refund')
                            ->where('id', intval($row['id']))
                            ->where('status', RefundStatus::AGREED)
                            ->update(['refund_to' => $originalRefundTo, 'update_time' => time()]);
                        RefundLog::write($refundNo, (string)$row['order_no'], RefundStatus::AGREED, RefundStatus::AGREED, '退款失败，待重试', $fallbackError->getMessage(), 2, self::operatorId($operator));
                        throw new \Exception('退款失败：' . $fallbackError->getMessage());
                    }
                }
            }
            // 失败后回置为「已同意」，避免单据残留「处理中/已关闭」导致后台无法再次发起退款
            self::restoreAgreedAfterFailure($refundNo, $row, $e->getMessage());
            RefundLog::write($refundNo, (string)$row['order_no'], RefundStatus::AGREED, RefundStatus::AGREED, '审核通过后打款失败', $e->getMessage(), 2, self::operatorId($operator));
            throw $e;
        }

        return self::approveResult($refundNo, $order, $params, $result);
    }

    /**
     * 原路失败回落余额前，把「本次渠道失败导致关闭」的退款单回置为「已同意」
     *
     * 执行器在渠道失败时先 markClosed，再抛异常；回落重试携带 require_doc_status=AGREED，
     * 若不先回置，createPending 会以「退款单状态已变更」直接拒绝，余额永远不会到账。
     * 仅回置仍处于售后流程（订单 refund=1/2）的单据，人工关闭/用户撤销不会被重新激活。
     *
     * @param string $refundNo 退款单号
     * @param array  $row      审核时的售后单快照
     * @param string $reason   渠道失败原因
     * @return bool 是否可以继续以余额退款
     */
    private static function reopenForBalanceFallback(string $refundNo, array $row, string $reason): bool
    {
        $id = intval($row['id'] ?? 0);
        if ($id <= 0) {
            return false;
        }
        // 渠道已确认退款成功：资金已退出，绝不能回置复活后改走余额，否则会二次打款
        $doc = Db::name('refund')->where('id', $id)->find();
        if (!empty($doc) && self::hasGatewaySuccess($doc)) {
            return false;
        }
        $status = intval(Db::name('refund')->where('id', $id)->value('status'));
        if ($status === RefundStatus::AGREED) {
            // 失败发生在建单之前，单据仍为「已同意」，可直接回落
            return true;
        }
        if ($status !== RefundStatus::CLOSED) {
            // 已拒绝/已完成/处理中：不回落（处理中可能网关已受理）
            return false;
        }
        $orderId = intval($row['order_id'] ?? 0);
        $orderRefund = $orderId > 0
            ? intval(Db::name('orders')->where('id', $orderId)->value('refund'))
            : intval(Db::name('orders')->where('order_no', (string)$row['order_no'])->value('refund'));
        if (!in_array($orderRefund, [1, 2], true)) {
            // 订单已被人工关闭/撤销，不能借回落把售后单重新激活
            return false;
        }
        $affected = Db::name('refund')
            ->where('id', $id)
            ->where('status', RefundStatus::CLOSED)
            ->update([
                'status'         => RefundStatus::AGREED,
                'gateway_result' => json_encode(['fallback_from_error' => $reason], JSON_UNESCAPED_UNICODE),
                'complete_time'  => 0,
                'update_time'    => time(),
            ]);
        if (intval($affected) !== 1) {
            // 并发改写：只有最终确实为「已同意」时才允许继续
            return intval(Db::name('refund')->where('id', $id)->value('status')) === RefundStatus::AGREED;
        }
        RefundLog::write($refundNo, (string)$row['order_no'], RefundStatus::CLOSED, RefundStatus::AGREED, '原路退回失败，回置待余额回落', $reason, 2, 0);

        return true;
    }

    /**
     * 打款失败后将售后单回置为「已同意」，保留后台重试入口
     *
     * 执行器落账/渠道失败时会把单据置为「关闭」或停留在「处理中」，
     * 若不复位，后台会把单据当成已终结并误走旧退款链路。
     *
     * @param string $refundNo 退款单号
     * @param array  $row      审核时的售后单快照
     * @param string $reason   失败原因
     * @return void
     */
    private static function restoreAgreedAfterFailure(string $refundNo, array $row, string $reason): void
    {
        $id = intval($row['id'] ?? 0);
        if ($id <= 0) {
            return;
        }
        $from = intval(Db::name('refund')->where('id', $id)->value('status'));
        if (!in_array($from, [RefundStatus::PROCESSING, RefundStatus::CLOSED], true)) {
            return;
        }
        // 订单仍处于退货中时回置为「退货中」，避免单据显示为已同意却被再次直接打款
        $orderId = intval($row['order_id'] ?? 0);
        $orderRefund = $orderId > 0
            ? intval(Db::name('orders')->where('id', $orderId)->value('refund'))
            : intval(Db::name('orders')->where('order_no', (string)$row['order_no'])->value('refund'));
        // 订单已被关闭/撤销/完成（refund 不在 1/2）：保持售后单关闭，不得借失败回置重新激活，
        // 否则 hasActive() 会继续阻塞订单生命周期，且后台可再次审核对已撤销的售后打款。
        if (!in_array($orderRefund, [1, 2], true)) {
            return;
        }
        $to = $orderRefund === 2 ? RefundStatus::RETURNING : RefundStatus::AGREED;
        $affected = Db::name('refund')
            ->where('id', $id)
            ->where('status', 'in', [RefundStatus::PROCESSING, RefundStatus::CLOSED])
            ->update([
                'status'         => $to,
                'gateway_result' => json_encode(['last_error' => $reason], JSON_UNESCAPED_UNICODE),
                'complete_time'  => 0,
                'update_time'    => time(),
            ]);
        if (intval($affected) === 1) {
            RefundLog::write($refundNo, (string)$row['order_no'], $from, $to, '打款失败，回置待重试', $reason, 2, 0);
        }
    }

    /**
     * 订单已不在售后流程时终止售后单（并发关闭/撤销后的兜底）
     *
     * 仅在审核打款失败且订单 refund 已被回退为 0/-1 时调用；网关结果未知的场景
     * 由 RefundResultUnknownException 单独处理，绝不走这里关闭，避免误伤在途资金。
     *
     * @param string $refundNo 退款单号
     * @param array  $row      审核时的售后单快照
     * @param string $reason   终止原因
     * @return void
     */
    private static function closeAbortedDoc(string $refundNo, array $row, string $reason): void
    {
        $id = intval($row['id'] ?? 0);
        if ($id <= 0) {
            return;
        }
        $from = intval(Db::name('refund')->where('id', $id)->value('status'));
        if (!in_array($from, [
            RefundStatus::WAIT_AUDIT, RefundStatus::AGREED, RefundStatus::PROCESSING,
            RefundStatus::CLOSED, RefundStatus::RETURNING,
        ], true)) {
            return;
        }
        $affected = Db::name('refund')
            ->where('id', $id)
            ->where('status', $from)
            ->update([
                'status'         => RefundStatus::CLOSED,
                'gateway_result' => json_encode(['abort_reason' => $reason], JSON_UNESCAPED_UNICODE),
                'complete_time'  => time(),
                'update_time'    => time(),
            ]);
        if (intval($affected) === 1) {
            RefundLog::write($refundNo, (string)$row['order_no'], $from, RefundStatus::CLOSED,
                '订单已不在退款流程，售后单终止', $reason, 2, 0);
        }
    }

    /**
     * 审核拒绝：待审核、退货中或已同意未打款单可拒绝，订单回到未申请状态
     *
     * 已同意单允许改判拒绝，避免渠道持续故障时订单长期卡在退款申请中。
     */
    public static function reject(string $refundNo, array $operator = [], string $remark = ''): void
    {
        $row = Db::name('refund')->where('refund_no', $refundNo)->find();
        if (empty($row)) {
            throw new \Exception('退款单不存在');
        }
        $from = intval($row['status']);
        if (!in_array($from, [RefundStatus::WAIT_AUDIT, RefundStatus::AGREED, RefundStatus::RETURNING], true)) {
            throw new \Exception('该退款单已处理，无法拒绝');
        }
        // 买家已回寄商品时，拒绝/关闭必须留下处理原因：退货物流已存在却被直接拒绝会把订单退款标记回 0，
        // 可能出现「货已退、款未退」且无迹可查；与用户端撤销售后的 return_no 护栏保持同一口径
        if ($from === RefundStatus::RETURNING
            && trim((string)($row['return_no'] ?? '')) !== ''
            && trim($remark) === '') {
            throw new \Exception('买家已回寄商品，拒绝前请填写处理原因（如未收到退货）');
        }
        $now = time();
        Db::startTrans();
        try {
            $affected = Db::name('refund')
                ->where('id', intval($row['id']))
                ->where('status', 'in', [RefundStatus::WAIT_AUDIT, RefundStatus::AGREED, RefundStatus::RETURNING])
                ->update(['status' => RefundStatus::REJECTED, 'complete_time' => $now, 'update_time' => $now]);
            if (intval($affected) !== 1) {
                throw new \Exception('退款单状态已变更，请刷新后重试');
            }
            $orderAffected = self::updateOrderRefund($row, 0, [1, 2], $now);
            if (intval($orderAffected) !== 1) {
                throw new \Exception('订单退款状态已变更，请刷新后重试');
            }
            RefundLog::write($refundNo, (string)$row['order_no'], $from, RefundStatus::REJECTED, '审核拒绝', $remark, 2, self::operatorId($operator));
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        self::notifyProgress($refundNo, 'reject', '售后申请未通过', $remark);
    }

    /**
     * 同意退货（已发货订单）：售后单置「退货中」但不立即打款，订单转为「退货中」
     *
     * 买家退回商品后再由 approve() 执行打款并回补库存，避免未收到货即退款造成货款两失。
     *
     * @param string $refundNo 退款单号
     * @param array  $operator 操作人：id / name
     * @param string $remark   审核备注
     * @return void
     * @throws \Exception
     */
    public static function agreeReturn(string $refundNo, array $operator = [], string $remark = ''): void
    {
        $row = Db::name('refund')->where('refund_no', $refundNo)->find();
        if (empty($row)) {
            throw new \Exception('退款单不存在');
        }
        $from = intval($row['status']);
        if ($from === RefundStatus::COMPLETED) {
            throw new \Exception('该退款单已完成，无需重复审核');
        }
        if ($from === RefundStatus::REJECTED) {
            throw new \Exception('该退款单已拒绝，无法再次审核');
        }
        if ($from === RefundStatus::PROCESSING) {
            throw new \Exception('退款正在处理中，请稍后查询');
        }
        if (!in_array($from, [RefundStatus::WAIT_AUDIT, RefundStatus::AGREED, RefundStatus::RETURNING, RefundStatus::CLOSED], true)) {
            throw new \Exception('该退款单状态不支持同意退货');
        }
        $now = time();
        Db::startTrans();
        try {
            // 转为独立的「退货中」状态：即使单据此前已是「已同意」，也必须让并发的 approve 复核失败，
            // 否则直接打款会把「等待退货」的意图覆盖掉
            if ($from !== RefundStatus::RETURNING) {
                $affected = Db::name('refund')
                    ->where('id', intval($row['id']))
                    ->where('status', 'in', [RefundStatus::WAIT_AUDIT, RefundStatus::AGREED, RefundStatus::CLOSED])
                    ->update(['status' => RefundStatus::RETURNING, 'complete_time' => 0, 'update_time' => $now]);
                if (intval($affected) !== 1) {
                    throw new \Exception('退款单状态已变更，请刷新后重试');
                }
                RefundLog::write($refundNo, (string)$row['order_no'], $from, RefundStatus::RETURNING, '同意退货，待买家退回商品', $remark, 2, self::operatorId($operator));
            }
            // 已关闭单的订单侧已回退为「未申请」，重开退货时一并置为「退货中」。
            // 必须校验回写结果：否则历史 refund=3 等异常订单会出现「售后单退货中、订单未退货」的悬挂组合。
            $orderAffected = self::updateOrderRefund($row, 2, $from === RefundStatus::CLOSED ? [0, 1, 2] : [1, 2], $now);
            if (intval($orderAffected) !== 1) {
                throw new \Exception('订单退款状态已变更，请刷新后重试');
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        self::notifyProgress($refundNo, 'return', '商家已同意退货，请寄回商品', $remark);
    }

    /**
     * 关闭退款单（人工关闭或超时自动关闭）
     *
     * 允许关闭待审核单、退货中单与已同意未打款单（如退货流程停滞），订单回到未申请状态。
     *
     * @param string $refundNo        退款单号
     * @param string $reason          关闭原因
     * @param array  $operator        操作人：id / name
     * @param int    $operatorType    操作人类型（0系统 1用户 2管理员）
     * @param array  $expect          期望快照（供定时任务使用）：status / create_time，
     *                                 候选单被选出后若被用户重新申请或审核改写，条件更新失败即放弃关闭
     * @return void
     * @throws \Exception
     */
    public static function close(string $refundNo, string $reason = '', array $operator = [], int $operatorType = 2, array $expect = []): void
    {
        $row = Db::name('refund')->where('refund_no', $refundNo)->find();
        if (empty($row)) {
            throw new \Exception('退款单不存在');
        }
        $from = intval($row['status']);
        if (!in_array($from, [RefundStatus::WAIT_AUDIT, RefundStatus::RETURNING, RefundStatus::AGREED], true)) {
            throw new \Exception('仅待审核、退货中或已同意未打款的退款单可关闭');
        }
        $now = time();
        $expectCreateTime = intval($expect['create_time'] ?? 0);
        // WAIT_AUDIT 为 0，需按「是否传入」判断而非按值判断
        $statuses = array_key_exists('status', $expect)
            ? [intval($expect['status'])]
            : [RefundStatus::WAIT_AUDIT, RefundStatus::RETURNING, RefundStatus::AGREED];
        Db::startTrans();
        try {
            $query = Db::name('refund')
                ->where('id', intval($row['id']))
                ->where('status', 'in', $statuses);
            if ($expectCreateTime > 0) {
                // 申请时间已刷新说明用户已重新提交，本次关闭失效
                $query->where('create_time', $expectCreateTime);
            }
            $affected = $query->update([
                'status'          => RefundStatus::CLOSED,
                'gateway_result'  => json_encode(['close_reason' => $reason], JSON_UNESCAPED_UNICODE),
                'complete_time'   => $now,
                'update_time'     => $now,
            ]);
            if (intval($affected) !== 1) {
                throw new \Exception('退款单状态已变更，请刷新后重试');
            }
            // 与申请流程串行：单据行锁持有期间订单回退，避免用户重新申请写入的订单状态被旧任务覆盖
            $orderAffected = self::updateOrderRefund($row, 0, [1, 2], $now);
            if (intval($orderAffected) !== 1) {
                throw new \Exception('订单退款状态已变更，请刷新后重试');
            }
            RefundLog::write($refundNo, (string)$row['order_no'], $from, RefundStatus::CLOSED, '关闭退款单', $reason, $operatorType, self::operatorId($operator));
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        self::notifyProgress($refundNo, 'close', '售后单已关闭', $reason);
    }

    /**
     * 售后通知轮次标识：取本轮「开始处理」日志的自增 ID
     *
     * create_time 为秒级时间戳，同一秒内驳回后重提不会变化，无法区分轮次；
     * refund_log.id 为数据库自增主键，每轮申请/重开/转人工都会写入新日志，
     * 用它做轮次标识可保证同轮内通知幂等、跨轮次通知互不吞没。
     *
     * @param string $refundNo 退款单号
     * @return int 轮次 ID，无日志时返回 0
     */
    private static function notifyRound(string $refundNo): int
    {
        $round = Db::name('refund_log')
            ->where('refund_no', $refundNo)
            ->whereIn('action', [
                '用户申请售后', '用户重新申请售后', '后台重新处理售后',
                '转入后台退款队列', '重新转入后台退款队列',
            ])
            ->order('id desc')
            ->value('id');
        return intval($round ?? 0);
    }

    /**
     * 售后进度通知（用户侧）：申请、退货、拒绝、关闭各自独立 biz_key，互不覆盖
     *
     * @param string $refundNo   退款单号
     * @param string $scene      进度场景（apply/return/reject/close）
     * @param string $statusText 状态文案
     * @param string $remark     备注
     * @return void
     */
    private static function notifyProgress(string $refundNo, string $scene, string $statusText, string $remark = ''): void
    {
        try {
            $row = Db::name('refund')->where('refund_no', $refundNo)->find();
            if (empty($row)) {
                return;
            }
            $shopid = intval($row['shopid'] ?? 0);
            $uid = intval($row['uid'] ?? 0);
            if ($shopid < 0 || $uid <= 0) {
                return;
            }
            $products = Db::name('orders')->where('order_no', (string)$row['order_no'])->value('products');
            $products = is_string($products) ? (json_decode($products, true) ?: []) : (array)$products;

            MessageCenter::send('order.aftersale_progress', [
                'type'  => 'uids',
                'value' => [$uid],
            ], [
                'order_no'     => (string)$row['order_no'],
                'product_name' => (string)($products['title'] ?? '商品'),
                'status_text'  => $statusText,
                'remark'       => $remark,
            ], [
                'shopid'   => $shopid,
                // 用自增日志 ID 做轮次标识：同轮内重试仍幂等，同秒重提/重开的新事件不再被吞
                'biz_key'  => 'aftersale_' . $refundNo . '_' . self::notifyRound($refundNo) . '_' . $scene,
                'channels' => ['inbox'],
            ]);
        } catch (\Throwable $e) {
            // 售后状态已落库，通知异常不得反向影响售后流程
            Log::warning('[message] aftersale notify failed: ' . $e->getMessage());
        }
    }

    /**
     * 新售后申请通知（运营侧）
     *
     * @param string $refundNo  退款单号
     * @param string $orderNo   订单号
     * @param string $app       订单所属应用
     * @param int    $refundFee 退款金额（分）
     * @param int    $applyTime 申请时间
     * @return void
     */
    private static function notifyAppliedToAdmin(string $refundNo, string $orderNo, string $app, int $refundFee, int $applyTime): void
    {
        try {
            $shopid = intval(Db::name('refund')->where('refund_no', $refundNo)->value('shopid'));
            $order = Db::name('orders')->where('order_no', $orderNo)->find();
            $isScore = !empty($order)
                && ((string)($order['pay_channel'] ?? '') === 'score' || (string)($order['channel'] ?? '') === 'score');
            MessageCenter::send('order.aftersale_applied_admin', [
                'type'  => 'template',
                'value' => [],
            ], [
                'order_no'        => $orderNo,
                'app_name'        => $app,
                'refund_fee'      => $isScore ? (string)$refundFee : number_format($refundFee / 100, 2, '.', ''),
                'refund_fee_unit' => $isScore ? '积分' : '元',
                'apply_time'      => $applyTime > 0 ? date('Y-m-d H:i:s', $applyTime) : date('Y-m-d H:i:s'),
            ], [
                'shopid'   => $shopid,
                // 用自增日志 ID 做轮次标识，避免同一秒内重提时运营侧申请通知被误判为重复
                'biz_key'  => 'aftersale_' . $refundNo . '_' . self::notifyRound($refundNo) . '_admin',
                'channels' => ['inbox'],
            ]);
        } catch (\Throwable $e) {
            Log::warning('[message] aftersale admin notify failed: ' . $e->getMessage());
        }
    }

    /**
     * 买家提交/更正退货物流通知（运营侧）
     */
    private static function notifyReturnLogisticToAdmin(
        string $refundNo,
        string $orderNo,
        string $app,
        string $company,
        string $logisticNo,
        int $returnTime,
        int $notifyTime = 0
    ): void {
        try {
            $shopid = intval(Db::name('refund')->where('refund_no', $refundNo)->value('shopid'));
            MessageCenter::send('order.aftersale_return_logistic_admin', [
                'type'  => 'template',
                'value' => [],
            ], [
                'order_no'       => $orderNo,
                'app_name'       => $app,
                'refund_no'      => $refundNo,
                'return_company' => $company,
                'return_no'      => $logisticNo,
                'return_time'    => $returnTime > 0 ? date('Y-m-d H:i:s', $returnTime) : date('Y-m-d H:i:s'),
            ], [
                'shopid'   => $shopid,
                // 更正单号属于新事件，biz_key 带本次提交时间，避免被消息中心按旧单号幂等吞掉
                'biz_key'  => 'aftersale_' . $refundNo . '_return_logistic_' . intval($notifyTime ?: $returnTime),
                'channels' => ['inbox'],
            ]);
        } catch (\Throwable $e) {
            Log::warning('[message] aftersale return logistic notify failed: ' . $e->getMessage());
        }
    }

    /**
     * 按售后单定位订单并更新退款状态
     *
     * @param array $row    售后单数据
     * @param int   $to     目标退款状态
     * @param array $from   允许变更的当前状态
     * @param int   $now    操作时间
     * @return int 1-已处于目标状态或更新成功；0-订单状态不在允许范围
     */
    private static function updateOrderRefund(array $row, int $to, array $from, int $now): int
    {
        $orderId = intval($row['order_id'] ?? 0);
        $current = $orderId > 0
            ? Db::name('orders')->where('id', $orderId)->value('refund')
            : Db::name('orders')->where('order_no', (string)$row['order_no'])->value('refund');
        if ($current === null) {
            return 0;
        }
        // 已经是目标值：视为成功。关闭/拒绝/撤销的目标值是 0，而 $from 通常为 [1,2]，
        // 必须先判断幂等成功，否则 order.refund 已被其他流程回置为 0 时会被误判为状态冲突。
        if (intval($current) === $to) {
            return 1;
        }
        if (!in_array(intval($current), $from, true)) {
            return 0;
        }
        $affected = $orderId > 0
            ? Db::name('orders')->where('id', $orderId)->where('refund', 'in', $from)->update(['refund' => $to, 'update_time' => $now])
            : Db::name('orders')->where('order_no', (string)$row['order_no'])->where('refund', 'in', $from)->update(['refund' => $to, 'update_time' => $now]);

        return intval($affected);
    }

    /**
     * 关闭超时未审核的退款单
     *
     * @param int $hours  超过多少小时未审核即关闭
     * @param int $limit  单次处理上限（避免定时任务长时间占用）
     * @param int $shopid 店铺ID，0 表示全平台
     * @return int 实际关闭数量
     */
    public static function closeExpired(int $hours, int $limit = 200, int $shopid = 0): int
    {
        if ($hours <= 0) {
            return 0;
        }
        $limit = max(1, min($limit, 500));
        $map = [
            ['status', '=', RefundStatus::WAIT_AUDIT],
            ['create_time', '<', time() - $hours * 3600],
        ];
        if ($shopid > 0) {
            $map[] = ['shopid', '=', $shopid];
        }
        $rows = Db::name('refund')->where($map)->order('id asc')->limit($limit)->select()->toArray();
        $closed = 0;
        foreach ($rows as $row) {
            try {
                // 带上候选快照：被选出后用户重新申请会刷新 create_time，此时不得再关闭新申请
                self::close((string)$row['refund_no'], '超时未审核自动关闭', [], 0, [
                    'status'      => RefundStatus::WAIT_AUDIT,
                    'create_time' => intval($row['create_time']),
                ]);
                $closed++;
            } catch (\Throwable $e) {
                Log::warning('[售后超时关闭] refund_no=' . (string)$row['refund_no'] . '：' . $e->getMessage());
            }
        }
        return $closed;
    }

    /**
     * 关闭超时未收到退回商品的售后单
     *
     * 已发货订单同意退货后，订单停在「退货中」等待买家寄回商品，
     * 若长期无人处理会永久卡住订单。仅关闭订单仍为「退货中」的已同意单，
     * 避免误关「已同意未打款」等待人工重试的单据。
     *
     * @param int $days   未提交退货物流时，超过多少天未更新即视为退货超时
     * @param int $limit  单次处理上限（避免定时任务长时间占用）
     * @param int $shopid 店铺ID，0 表示全平台
     * @return int 实际关闭数量
     */
    public static function closeReturnTimeout(int $days = 7, int $limit = 200, int $shopid = 0): int
    {
        if ($days <= 0) {
            return 0;
        }
        $limit = max(1, min($limit, 500));
        $map = [
            ['status', 'in', [RefundStatus::RETURNING, RefundStatus::AGREED]],
            ['update_time', '<', time() - $days * 86400],
        ];
        if ($shopid > 0) {
            $map[] = ['shopid', '=', $shopid];
        }
        $rows = Db::name('refund')->where($map)->order('id asc')->limit($limit)->select()->toArray();
        $closed = 0;
        foreach ($rows as $row) {
            $orderId = intval($row['order_id'] ?? 0);
            $order = $orderId > 0
                ? Db::name('orders')->where('id', $orderId)->find()
                : Db::name('orders')->where('order_no', (string)$row['order_no'])->find();
            // 仅退货中的单参与退货超时关闭，已同意未打款单保留重试入口
            if (empty($order) || intval($order['refund'] ?? 0) !== 2) {
                continue;
            }
            // 已提交退货物流的，从退货时间起按「在途缓冲」计算；未提交的按最后更新时间计算，
            // 避免包裹在途超过 7 天被误关（钱货两空）
            $returnTime = intval($row['return_time'] ?? 0);
            $graceDays = $returnTime > 0 ? max($days, self::RETURN_IN_TRANSIT_DAYS) : $days;
            $reference = $returnTime > 0 ? $returnTime : intval($row['update_time'] ?? 0);
            $elapsed = $reference > 0 ? time() - $reference : 0;
            if ($reference > 0 && $elapsed < $graceDays * 86400) {
                // 关单前 1~2 天提醒买家，避免包裹在途被静默关闭；按天生成 scene，消息中心幂等保证每天最多一条
                if ($graceDays > 2 && $elapsed >= ($graceDays - 2) * 86400 && $elapsed < ($graceDays - 1) * 86400) {
                    self::notifyProgress(
                        (string)$row['refund_no'],
                        'return_timeout_' . date('Ymd'),
                        '退货即将超时，请催促商家确认收货',
                        '如商品已寄回，请联系商家尽快确认；超时未处理售后单将自动关闭'
                    );
                    Log::warning('[售后退货超时] 即将关闭，refund_no=' . (string)$row['refund_no']
                        . '，order_no=' . (string)$row['order_no'] . '，已等待 ' . floor($elapsed / 86400) . ' 天');
                }
                continue;
            }
            try {
                // 带上候选快照：被选出后若单据被审核/驳回改写，条件更新失败即放弃关闭
                self::close((string)$row['refund_no'], '退货超时未收到商品，自动关闭', [], 0, [
                    'status'      => intval($row['status']),
                    'create_time' => intval($row['create_time']),
                ]);
                $closed++;
            } catch (\Throwable $e) {
                Log::warning('[售后退货超时] refund_no=' . (string)$row['refund_no'] . '：' . $e->getMessage());
            }
        }
        return $closed;
    }

    /**
     * 对账回置：把超时滞留在「打款中 / 已关闭」的退款单恢复为「已同意」或「退货中」
     *
     * 执行器在渠道打款成功但本地落账失败时会把单据停在「打款中」，
     * 该状态下用户无法重新申请、后台也无法再次审核，资金与订单会长期卡住。
     * 仅回置订单仍处于退款流程（申请中/退货中）的单据，并按订单侧回置为对应状态；
     * 订单已终结的不处理，避免把人工关闭或已完成收尾的单据重新激活。
     *
     * @param int $minutes 单据超过多少分钟未更新即视为滞留
     * @param int $limit   单次处理上限（避免定时任务长时间占用）
     * @param int $shopid  店铺ID，0 表示全平台
     * @return int 实际回置数量
     */
    public static function reconcileStuck(int $minutes = 30, int $limit = 200, int $shopid = 0): int
    {
        if ($minutes <= 0) {
            return 0;
        }
        $limit = max(1, min($limit, 500));
        $map = [
            ['status', 'in', [RefundStatus::PROCESSING, RefundStatus::CLOSED]],
            ['update_time', '<', time() - $minutes * 60],
        ];
        if ($shopid > 0) {
            $map[] = ['shopid', '=', $shopid];
        }
        $rows = Db::name('refund')->where($map)->order('id asc')->limit($limit)->select()->toArray();
        $reverted = 0;
        foreach ($rows as $row) {
            $orderId = intval($row['order_id'] ?? 0);
            $order = $orderId > 0
                ? Db::name('orders')->where('id', $orderId)->find()
                : Db::name('orders')->where('order_no', (string)$row['order_no'])->find();
            $orderRefund = intval($order['refund'] ?? 0);
            // 后台直退（订单无用户申请态 refund=0）也会预建退款单并调用渠道，
            // 渠道异步返回时同样需要查单收敛，不能按「不在售后流程」跳过。
            $directRefund = $orderRefund === 0
                && intval($row['source'] ?? 0) === 2
                && intval($order['paid'] ?? 0) === 1;
            if (empty($order) || (!in_array($orderRefund, [1, 2], true) && !$directRefund)) {
                continue;
            }
            // 打款中：先向渠道核实真实状态。成功则直接收敛；仍在处理则跳过回置，
            // 避免把已受理的在途退款重新开放给后台重复发起
            if (intval($row['status']) === RefundStatus::PROCESSING) {
                if (self::hasTerminalGatewayFailure($row)) {
                    Log::warning('[售后对账] 渠道终态失败单据跳过回置，refund_no=' . (string)$row['refund_no']);
                    continue;
                }
                // 渠道已确认退款成功：只重试本地落账，绝不回置为「已同意」后重新发起。
                // 否则在支付渠道配置缺失等确定性失败下会走余额回落，造成二次打款。
                if (self::hasGatewaySuccess($row)) {
                    $settled = self::syncGatewayRefund([
                        'out_refund_no' => (string)($row['out_refund_no'] ?? '') ?: (string)$row['refund_no'],
                        'refund_status' => 'SUCCESS',
                        'amount'        => ['refund' => intval($row['refund_fee'] ?? 0)],
                    ], 'sync');
                    if (!$settled) {
                        // 落账仍失败：刷新时间避免每轮重复处理，失败原因已由 syncGatewayRefund 写入时间线
                        Db::name('refund')->where('id', intval($row['id']))->update(['update_time' => time()]);
                    }
                    continue;
                }
                $gatewayStatus = self::queryGatewayRefundStatus($row, $order);
                if ($gatewayStatus === 'SUCCESS') {
                    if (self::syncGatewayRefund([
                        'out_refund_no' => (string)($row['out_refund_no'] ?? ''),
                        'refund_status' => 'SUCCESS',
                        'amount'        => ['refund' => intval($row['refund_fee'] ?? 0)],
                    ])) {
                        continue;
                    }
                } elseif ($gatewayStatus === 'PROCESSING') {
                    // 渠道仍在处理：刷新更新时间，避免每轮对账都重复查单
                    Db::name('refund')->where('id', intval($row['id']))->update(['update_time' => time()]);
                    continue;
                } elseif (in_array($gatewayStatus, ['ABNORMAL', 'CLOSED'], true)) {
                    // 渠道明确异常/关闭：资金状态已由渠道定论，不能再自动回置重试。
                    // 收敛到「已关闭」并打终态标记，交给后台「重新处理」人工改走余额/线下。
                    try {
                        (new Refund())->markClosed((string)$row['refund_no'], '渠道退款状态 ' . $gatewayStatus);
                        self::writeTerminalGatewayFailure((string)$row['refund_no'], (string)$gatewayStatus, '对账查单');
                    } catch (\Throwable $e) {
                        Log::warning('[售后对账] 渠道终态收敛失败，refund_no=' . (string)$row['refund_no'] . '：' . $e->getMessage());
                    }
                    Log::warning('[售后对账] 渠道明确 ' . $gatewayStatus . '，停止自动重试并转人工，refund_no=' . (string)$row['refund_no']);
                    continue;
                }
                // 直退单没有「申请中/退货中」订单态可回置：渠道明确无该笔退款时关闭单据交后台重试；
                // 无法查单时保持打款中（仅刷新时间）等待通知，绝不能当成失败重试造成重复打款。
                if ($directRefund) {
                    if ($gatewayStatus === 'NOT_FOUND') {
                        try {
                            (new Refund())->markClosed((string)$row['refund_no'], '渠道未查询到退款记录，转人工重试');
                        } catch (\Throwable $e) {
                            Log::warning('[售后对账] 直退单关闭失败，refund_no=' . (string)$row['refund_no'] . '：' . $e->getMessage());
                        }
                    } else {
                        Db::name('refund')->where('id', intval($row['id']))->update(['update_time' => time()]);
                    }
                    continue;
                }
                // NOT_FOUND / 查询失败：走原有回置，恢复后台重试入口
            } elseif (self::hasTerminalGatewayFailure($row)) {
                // 已关闭且渠道曾明确异常/关闭：不得回置复活，否则 reconcileAgreed 会再次打款形成死循环
                Log::warning('[售后对账] 渠道终态失败单据跳过自动回置，refund_no=' . (string)$row['refund_no']);
                continue;
            }
            // 直退单（订单无申请态）不能按「已同意」回置：reconcileAgreed 只扫 refund=1/2，
            // 回置后既无法自动重试也没有后台入口；保持当前状态交由「重新处理」或等待通知。
            if ($directRefund) {
                continue;
            }
            // 按订单侧意图回置：仍在等待退货的单据必须回到「退货中」，否则会被 approve 当作可直接打款
            $to = $orderRefund === 2 ? RefundStatus::RETURNING : RefundStatus::AGREED;
            $now = time();
            $affected = Db::name('refund')
                ->where('id', intval($row['id']))
                ->where('status', 'in', [RefundStatus::PROCESSING, RefundStatus::CLOSED])
                ->update([
                    'status'        => $to,
                    'complete_time' => 0,
                    'update_time'   => $now,
                ]);
            if (intval($affected) !== 1) {
                continue;
            }
            $reverted++;
            RefundLog::write(
                (string)$row['refund_no'],
                (string)$row['order_no'],
                intval($row['status']),
                $to,
                '对账回置，待重试',
                '处理超过 ' . $minutes . ' 分钟未收敛',
                3,
                0
            );
        }
        return $reverted;
    }

    /**
     * 查询原路退款在渠道侧的真实状态
     *
     * 仅对「原路退回 + 微信 v3」单据生效，其余渠道返回 null 由调用方按原逻辑回置。
     * 查询失败（网络/配置/不支持）也返回 null，避免对账任务因单笔异常中断。
     *
     * @param array $row   退款单
     * @param array $order 订单
     * @return string|null SUCCESS/PROCESSING/ABNORMAL/CLOSED/NOT_FOUND，或 null 表示无法查询
     */
    private static function queryGatewayRefundStatus(array $row, array $order): ?string
    {
        if (intval($row['refund_to'] ?? 0) !== 1 || empty($row['out_refund_no'])) {
            return null;
        }
        $payChannel = (string)($order['pay_channel'] ?? '');
        if ($payChannel !== 'weixin') {
            return null;
        }
        try {
            $config = \app\common\facade\channel\Channel::config((string)($order['channel'] ?? ''), intval($order['shopid'] ?? 0));
            if (empty($config['appid'])) {
                return null;
            }
            $payService = \app\common\facade\channel\Pay::init($config['appid'], $payChannel);
            if (empty($payService) || empty($payService->server)
                || !method_exists($payService->server, 'queryRefund')) {
                return null;
            }
            $result = $payService->server->queryRefund((string)$row['out_refund_no']);
            if (empty($result['return_code']) || $result['return_code'] !== 'SUCCESS') {
                return null;
            }
            $status = strtoupper((string)($result['status'] ?? ''));
            return $status !== '' ? $status : null;
        } catch (\Throwable $e) {
            Log::warning('[售后对账] 退款查单失败，refund_no=' . (string)($row['refund_no'] ?? '') . '：' . $e->getMessage());
            return null;
        }
    }

    /**
     * 「已同意」滞留单收敛：重试打款 / 自动转退货 / 超期关闭
     *
     * 打款失败（余额不足、网关报错、并发改单）后单据会回置为「已同意」，订单仍为「申请中」。
     * 该状态下订单被售后单判为在途：用户不能确认收货、自动收货跳过、佣金与 ERP 交易成功都不触发，
     * 而后台如果没有再点一次「同意退款」，订单会永久卡死。这里给出自动收敛通道：
     *   1. 订单仍为「退货中」或已发货且业务要求退货 → 自动转「退货中」，等买家寄回；
     *   2. 未发货/无需退货 → 按同一退款单号重试打款（渠道单号固定，天然幂等）；
     *   3. 超过保留期仍未成功 → 关闭售后单并回退订单申请状态，恢复用户确认收货/重新申请的能力。
     *
     * @param int $retryMinutes 距上次尝试的间隔（分钟）
     * @param int $expireDays   超过该天数仍失败则关闭
     * @param int $limit        单轮上限
     * @param int $shopid       站点，0 表示全部
     * @return array{retried:int, converted:int, closed:int, failed:int}
     */
    public static function reconcileAgreed(int $retryMinutes = 30, int $expireDays = 7, int $limit = 200, int $shopid = 0): array
    {
        $stat = ['retried' => 0, 'converted' => 0, 'closed' => 0, 'failed' => 0];
        if ($retryMinutes <= 0) {
            return $stat;
        }
        $limit = max(1, min($limit, 500));
        $map = [
            ['status', '=', RefundStatus::AGREED],
            ['update_time', '<', time() - $retryMinutes * 60],
        ];
        if ($shopid > 0) {
            $map[] = ['shopid', '=', $shopid];
        }
        $rows = Db::name('refund')->where($map)->order('id asc')->limit($limit)->select()->toArray();
        $operator = ['id' => 0, 'name' => '系统自动对账', 'type' => 0];
        $expireSeconds = max(1, $expireDays) * 86400;

        foreach ($rows as $row) {
            $refundNo = (string)$row['refund_no'];
            $orderId = intval($row['order_id'] ?? 0);
            $order = $orderId > 0
                ? Db::name('orders')->where('id', $orderId)->find()
                : Db::name('orders')->where('order_no', (string)$row['order_no'])->find();
            if (empty($order)) {
                continue;
            }
            $orderRefund = intval($order['refund'] ?? 0);
            // 订单已不在售后流程（已退款/已关闭/被人工改单）：单据留给后台处理，不自动打款
            if (!in_array($orderRefund, [1, 2], true)) {
                continue;
            }
            // 订单已是「退货中」但单据停在「已同意」：按订单意图回置，避免后续被当作可直接打款
            if ($orderRefund === 2) {
                try {
                    $affected = Db::name('refund')->where('id', intval($row['id']))->where('status', RefundStatus::AGREED)->update([
                        'status'      => RefundStatus::RETURNING,
                        'update_time' => time(),
                    ]);
                    // 单据被并发改写时不能记日志/计数，否则任务统计与真实状态不一致
                    if (intval($affected) !== 1) {
                        continue;
                    }
                    RefundLog::write($refundNo, (string)$row['order_no'], RefundStatus::AGREED, RefundStatus::RETURNING, '对账回置退货中', '', 3, 0);
                    $stat['converted']++;
                } catch (\Throwable $e) {
                    Log::warning('[售后对账] 回置退货中失败，refund_no=' . $refundNo . '：' . $e->getMessage());
                }
                continue;
            }

            // 超期未完成：关闭售后单，释放订单（用户可确认收货或重新申请），并留痕便于客服回溯。
            // 按 create_time（本次申请时间）计算，避免每次重试刷新 update_time 导致永远不到期
            if (intval($row['create_time'] ?? 0) < time() - $expireSeconds) {
                try {
                    self::close($refundNo, '退款长时间未能完成，售后单已关闭，请重新申请或联系商家', $operator, 0, [
                        'status' => RefundStatus::AGREED,
                    ]);
                    Log::warning('[售后对账] 已同意超期未完成，关闭售后单，refund_no=' . $refundNo);
                    $stat['closed']++;
                } catch (\Throwable $e) {
                    Log::warning('[售后对账] 关闭超期售后单失败，refund_no=' . $refundNo . '：' . $e->getMessage());
                }
                continue;
            }

            // 已发货且业务要求退货：自动转退货流程（不涉及资金动作，避免「钱已退、货在路上」）
            try {
                $policy = PolicyRegistry::resolve((string)$row['app']);
            } catch (\Throwable $e) {
                $policy = null;
            }
            $hasReturnCapability = $policy !== null && method_exists($policy, 'needsReturn');
            $needReturn = $hasReturnCapability && (bool)$policy->needsReturn($order);
            if (intval($order['status'] ?? 0) > 2 && $needReturn) {
                try {
                    self::agreeReturn($refundNo, $operator, '订单已发货，自动转退货流程');
                    $stat['converted']++;
                } catch (\Throwable $e) {
                    Log::warning('[售后对账] 自动转退货失败，refund_no=' . $refundNo . '：' . $e->getMessage());
                }
                continue;
            }

            // 其余情况按同一单号重试打款（原路渠道单号固定，网关按单号幂等）。
            // 库存回补口径：未发货直接退、或业务声明无需退货（虚拟商品）时回补；
            // 其余模块保持原口径（仅未发货时回补），避免重复回补库存
            try {
                self::approve($refundNo, $operator, '售后单长期未完成，系统自动重试打款', [
                    'restore_stock'        => intval($order['status'] ?? 0) === 2 || ($hasReturnCapability && !$needReturn),
                    // 显式透传售后单持久化的含运费决策，避免重试时按默认口径重算
                    'include_delivery_fee' => intval($row['include_delivery_fee'] ?? 0),
                ]);
                $stat['retried']++;
            } catch (\Throwable $e) {
                $stat['failed']++;
                Log::warning('[售后对账] 重试打款失败，refund_no=' . $refundNo . '：' . $e->getMessage());
            }
        }

        return $stat;
    }

    /**
     * 历史订单与售后单对账补建（只补记录，不触发打款）
     *
     * 处理口径：
     *   - orders.refund IN (1,2) 且无售后单 → ensureDoc() 补建待审核/退货中单
     *   - orders.refund=4 且无售后单：有已完成退款流水时按流水补记完成单；
     *     无流水（线下/积分/口令或更早数据）时只出人工复核清单，不伪造完成态
     *   - orders.refund=4 且 paid=1 的脏状态 → 修复为 paid=0
     *   - 售后单在途/已完成但订单状态不符 → 只出人工复核清单，不自动收敛
     *
     * 默认 dry_run=true，不写任何数据；按 id 升序分批，after_id 可续跑。
     *
     * @param array $options shopid / app / limit / after_id / dry_run
     * @return array{summary:array, rows:array, last_id:int}
     */
    public static function reconcileLegacy(array $options = []): array
    {
        $shopid = max(0, intval($options['shopid'] ?? 0));
        $app = trim((string)($options['app'] ?? ''));
        $limit = max(1, min(intval($options['limit'] ?? 200), 500));
        $afterId = max(0, intval($options['after_id'] ?? 0));
        $dryRun = (bool)($options['dry_run'] ?? true);

        $summary = [
            'dry_run'       => $dryRun,
            'scanned'       => 0,
            'pending_doc'   => 0,
            'completed_doc' => 0,
            'paid_fixed'    => 0,
            'manual'        => 0,
            'skipped'       => 0,
            'failed'        => 0,
        ];
        $rows = [];
        $lastId = $afterId;

        // 只扫描非「未申请」状态；refund=0 的反向异常需另行 SQL 巡检
        $query = Db::name('orders')
            ->where('id', '>', $afterId)
            ->where('refund', 'in', [1, 2, 3, 4])
            ->order('id asc')
            ->limit($limit);
        if ($shopid > 0) {
            $query->where('shopid', $shopid);
        }
        if ($app !== '') {
            $query->where('app', $app);
        }
        $orders = $query->select()->toArray();

        foreach ($orders as $o) {
            $lastId = intval($o['id']);
            $summary['scanned']++;

            $orderRefund = intval($o['refund'] ?? 0);
            $orderNo = (string)($o['order_no'] ?? '');
            $appName = (string)($o['app'] ?? '');
            $doc = Db::name('refund')->where('order_no', $orderNo)->order('id desc')->find();
            $docStatus = empty($doc) ? null : intval($doc['status']);

            $action = 'skipped';
            $detail = '';
            $paidFixed = false;

            if ($docStatus === RefundStatus::COMPLETED && $orderRefund !== 4) {
                $action = 'manual';
                $detail = '售后单已完成但 orders.refund=' . $orderRefund . '，需人工核实';
            } elseif (in_array($orderRefund, [1, 2], true)) {
                if (empty($doc)) {
                    if (!self::supports($appName)) {
                        $action = 'manual';
                        $detail = '应用未接入售后策略，需先补 Policy 再补建';
                    } else {
                        $action = 'pending_doc';
                        $detail = '补建' . ($orderRefund === 2 ? '退货中' : '待审核') . '售后单';
                        if (!$dryRun) {
                            try {
                                self::ensureDoc($o);
                            } catch (\Throwable $e) {
                                $action = 'failed';
                                $detail = '补建失败：' . $e->getMessage();
                            }
                        }
                    }
                }
            } elseif ($orderRefund === 3 && empty($doc)) {
                $action = 'manual';
                $detail = '订单已退货但无售后单，需人工核实';
            } elseif ($orderRefund === 4) {
                // 已退款仍为已支付：与 autoRefund 的脏状态修复同口径
                if (intval($o['paid'] ?? 0) === 1) {
                    $paidFixed = true;
                    $detail = '修复已退款但仍为已支付（paid=0）';
                    if (!$dryRun) {
                        Db::name('orders')->where('id', intval($o['id']))->where('paid', 1)
                            ->update(['paid' => 0, 'update_time' => time()]);
                    }
                }

                if ($docStatus !== RefundStatus::COMPLETED) {
                    if (!empty($doc)) {
                        $action = 'manual';
                        $detail = ($detail !== '' ? $detail . '；' : '')
                            . '已有售后单但非完成态(status=' . $docStatus . ')，结果未知不可自动收敛';
                    } else {
                        // 与 RefundExecutor::findCompletedFlow 同口径：排除分账/佣金收入流水，
                        // 避免把「服务人员收入」误判为已退款而静默收敛订单
                        $flow = (array)(Db::name('capital_flow')
                            ->where('order_no', $orderNo)
                            ->where('shopid', intval($o['shopid'] ?? 0))
                            ->where('app', $appName)
                            ->where('uid', intval($o['uid'] ?? 0))
                            ->where('type', 2)
                            ->where('status', 1)
                            ->where('remark', 'not like', '%的收入%')
                            ->where('remark', 'not like', '%佣金%')
                            ->find() ?: []);

                        if (!empty($flow)) {
                            $action = 'completed_doc';
                            $detail = ($detail !== '' ? $detail . '；' : '') . '按已完成流水补记完成态售后单（不重新打款）';
                            if (!$dryRun) {
                                try {
                                    (new Refund())->recordCompleted(
                                        self::buildRefundNo($appName, $orderNo),
                                        $o,
                                        ['remark' => '历史数据补记', 'source' => 2],
                                        intval($flow['price'] ?? 0),
                                        (string)($flow['channel'] ?? '') === 'balance' ? 0 : 1,
                                        [
                                            'channel' => (string)($flow['channel'] ?? ''),
                                            'flow_no' => (string)($flow['flow_no'] ?? ''),
                                            'legacy'  => true,
                                        ]
                                    );
                                } catch (\Throwable $e) {
                                    $action = 'failed';
                                    $detail = '补记失败：' . $e->getMessage();
                                }
                            }
                        } else {
                            $action = 'manual';
                            $detail = ($detail !== '' ? $detail . '；' : '')
                                . '无已完成退款流水（线下/积分/口令或更早数据），需人工确认是否已打款';
                        }
                    }
                }
            }

            if ($paidFixed && $action === 'skipped') {
                $action = 'paid_fixed';
            }
            // paid_fixed 是附加统计维度，避免同一行被 action 与 paid_fixed 重复计数
            if ($action !== 'paid_fixed' && isset($summary[$action])) {
                $summary[$action]++;
            }
            if ($paidFixed) {
                $summary['paid_fixed']++;
            }

            $rows[] = [
                'order_no'     => $orderNo,
                'app'          => $appName,
                'shopid'       => intval($o['shopid'] ?? 0),
                'order_refund' => $orderRefund,
                'doc_status'   => $docStatus,
                'action'       => $action,
                'paid_fixed'   => $paidFixed ? 1 : 0,
                'detail'       => $detail,
            ];
        }

        return ['summary' => $summary, 'rows' => $rows, 'last_id' => $lastId];
    }

    /**
     * 退款去向自动判定：在策略允许的去向范围内按支付能力择优
     *
     * 供后台直退等未走售后单的入口复用，保证「去向判定」只有一份实现。
     *
     * @param array $order  订单数据
     * @param mixed $policy 已解析的退款策略（实现 RefundPolicyInterface）
     * @param int   $amount 应退金额（分）
     * @param array $items  退款明细
     * @return int 退款去向：0余额 1原路 2线下 3积分
     */
    public static function decideTarget(array $order, $policy, int $amount, array $items = []): int
    {
        $allowed = array_values(array_map('intval', (array)$policy->allowedTargets($order)));
        if (empty($allowed)) {
            throw new \Exception('该订单不支持退款');
        }

        $preferred = [];
        if ($amount <= 0) {
            // 无资金可退：走线下登记以收回权益
            $preferred = [2];
        } else {
            $payChannel = (string)($order['pay_channel'] ?? '');
            $channel = (string)($order['channel'] ?? '');
            if ($payChannel === 'score' || $channel === 'score') {
                $preferred = [3, 2];
            } elseif ($payChannel === 'balance' || $channel === 'balance') {
                $preferred = [0, 2];
            } elseif ($payChannel !== '' && $channel !== '') {
                $preferred = [1, 0, 2];
            } else {
                $preferred = [0, 2];
            }
        }

        foreach ($preferred as $target) {
            if (in_array($target, $allowed, true)) {
                return $target;
            }
        }
        return $allowed[0];
    }

    /**
     * 审核通过结果组装
     */
    private static function approveResult(string $refundNo, array $order, array $params, array $result): array
    {
        return [
            'refund_no'  => (string)($result['refund_no'] ?? $refundNo),
            'order_no'   => (string)($order['order_no'] ?? ''),
            'status'     => RefundStatus::COMPLETED,
            'refund_to'  => intval($result['refund_to'] ?? $params['refund_to']),
            'refund_fee' => intval($params['refund_fee']),
            'result'     => $result,
        ];
    }

    /**
     * 从操作人信息中解析操作人ID
     */
    private static function operatorId(array $operator): int
    {
        return intval($operator['id'] ?? ($operator['uid'] ?? 0));
    }

    /**
     * 该业务是否属于「发货后必须先收到退货才能退款」的类型
     *
     * 由业务策略的 needsReturn() 声明（未声明视为否）：只有实体商品发出去之后才存在
     * 「钱已退、货在路上」的问题，虚拟权益（核销/开通/观看）与按份退款不受此限制。
     *
     * @param string $app   应用标识
     * @param array  $order 订单数据
     * @return bool
     */
    private static function supportsReturnGuard(string $app, array $order): bool
    {
        try {
            $policy = PolicyRegistry::resolve($app);
        } catch (\Throwable $e) {
            return false;
        }
        if (!method_exists($policy, 'needsReturn')) {
            return false;
        }
        try {
            return (bool)$policy->needsReturn($order);
        } catch (\Throwable $e) {
            Log::warning('[售后审核] 判定是否需要退货失败，按不需要退货处理：' . $e->getMessage());
            return false;
        }
    }

    /**
     * 退款单是否处于「打款中」：网关已受理但本地落库未完成，禁止再走余额回落以免重复打款
     * @param string $app     应用标识
     * @param string $orderNo 订单号
     * @return bool
     */
    private static function refundInFlight(string $app, string $orderNo, string $refundNo = ''): bool
    {
        if ($refundNo === '') {
            $refundNo = self::buildRefundNo($app, $orderNo);
        }
        $row = Db::name('refund')->where('refund_no', $refundNo)->find();
        return !empty($row) && intval($row['status'] ?? 0) === RefundStatus::PROCESSING;
    }

    /**
     * 写入渠道终态失败标记：ABNORMAL/CLOSED 已由渠道定论，禁止对账任务自动回置重试
     *
     * 与「本地落账失败导致关闭」区分开：后者由 reconcileStuck 回置后重试是安全的；
     * 前者重试不会改变渠道结论，只会让订单长期卡在售后流程。
     */
    private static function writeTerminalGatewayFailure(string $refundNo, string $status, string $source): void
    {
        $row = Db::name('refund')->where('refund_no', $refundNo)->find();
        $gateway = json_decode((string)($row['gateway_result'] ?? ''), true);
        if (!is_array($gateway)) {
            $gateway = [];
        }
        $gateway['terminal_failure']  = true;
        $gateway['refund_status']     = strtoupper($status);
        $gateway['failure_source']    = $source;
        $gateway['terminal_failure_at'] = time();
        Db::name('refund')->where('refund_no', $refundNo)->update([
            'gateway_result' => json_encode($gateway, JSON_UNESCAPED_UNICODE),
            'update_time'    => time(),
        ]);
        RefundLog::write($refundNo, (string)($row['order_no'] ?? ''), RefundStatus::CLOSED, RefundStatus::CLOSED,
            '渠道终态失败，转人工处理', $status . '（' . $source . '）', 3, 0);
    }

    /**
     * 售后单是否已被渠道判定为终态失败（ABNORMAL/CLOSED）
     */
    private static function hasTerminalGatewayFailure(array $row): bool
    {
        $gateway = json_decode((string)($row['gateway_result'] ?? ''), true);
        return is_array($gateway) && !empty($gateway['terminal_failure']);
    }

    /**
     * 售后单是否已被渠道确认退款成功（资金已退出）
     *
     * 与「本地落账是否完成」解耦：落账失败的单据仍会被标记成功，
     * 审核/对账据此只重试本地落账，严禁回落余额或重新发起原路退款。
     *
     * @param array $row 售后单数据
     * @return bool
     */
    private static function hasGatewaySuccess(array $row): bool
    {
        $gateway = json_decode((string)($row['gateway_result'] ?? ''), true);
        return is_array($gateway) && strtoupper((string)($gateway['gateway_status'] ?? '')) === 'SUCCESS';
    }

    /**
     * 记录渠道到账同步/本地落账失败原因（连续相同原因只记一次，避免时间线被重试刷屏）
     *
     * @param string $refundNo 退款单号
     * @param string $orderNo  订单号
     * @param int    $status   当前售后单状态
     * @param string $reason   失败原因
     * @return void
     */
    private static function writeSyncFailureLog(string $refundNo, string $orderNo, int $status, string $reason): void
    {
        $reason = trim($reason);
        if ($refundNo === '' || $reason === '') {
            return;
        }
        try {
            $last = Db::name('refund_log')->where('refund_no', $refundNo)->order('id', 'desc')->find();
            // 同一失败原因连续出现时不再重复写，避免微信退避重推/对账重试把时间线刷满
            if (!empty($last)
                && (string)($last['action'] ?? '') === '渠道到账落账失败'
                && (string)($last['remark'] ?? '') === $reason) {
                return;
            }
            RefundLog::write($refundNo, $orderNo, $status, $status, '渠道到账落账失败', $reason, 3, 0);
        } catch (\Throwable $e) {
            // 审计日志失败不影响退款主流程
        }
    }

    /**
     * 是否为唯一键冲突（并发重复提交时由数据库唯一索引抛出）
     */
    private static function isDuplicateKey(\Throwable $e): bool
    {
        $message = $e->getMessage();
        return strpos($message, 'Duplicate entry') !== false
            || strpos($message, '1062') !== false
            || strpos($message, 'uk_refund_no') !== false;
    }

    /**
     * 幂等退款单号：同一订单固定派生，重试复用同一渠道单号
     */
    public static function buildRefundNo(string $app, string $orderNo): string
    {
        return RefundExecutor::buildRefundNo($app, $orderNo);
    }

    /**
     * 同步支付网关退款结果（微信退款异步通知入口）
     *
     * 微信退款是异步的，申请接口返回 PROCESSING 只代表受理，最终结果通过退款通知下发。
     * 本方法按 out_refund_no 找到售后单后收敛：
     *   - SUCCESS：以通知/查单结果直接落账，不再调用退款接口，保证资金/库存/权益口径与正常退款一致
     *   - ABNORMAL/CLOSED：关闭售后单，订单保留在售后流程，由后台改走余额/线下或重试
     *   - 其他（PROCESSING）：保持打款中，等待后续通知
     *
     * @param array $resource 微信退款通知解密后的 resource（含 out_refund_no / refund_status / amount）
     * @param string $source  结果来源：notify 渠道通知 / sync 定时对账 / manual 管理员手工确认
     * @param string|null $error 失败原因（按引用返回，供后台兜底提示）
     * @return bool 是否已处理
     */
    public static function syncGatewayRefund(array $resource, string $source = 'sync', ?string &$error = null): bool
    {
        $error = null;
        $outRefundNo = trim((string)($resource['out_refund_no'] ?? ''));
        $refundStatus = strtoupper(trim((string)($resource['refund_status'] ?? '')));
        if ($outRefundNo === '' || $refundStatus === '') {
            $error = '退款单号或退款状态为空';
            return false;
        }
        $row = Db::name('refund')->where('out_refund_no', $outRefundNo)->find();
        if (empty($row)) {
            $row = Db::name('refund')->where('refund_no', $outRefundNo)->find();
        }
        if (empty($row)) {
            $error = '未找到退款单 ' . $outRefundNo;
            Log::warning('[售后通知] 未找到退款单，out_refund_no=' . $outRefundNo);
            return false;
        }
        $refundNo = (string)$row['refund_no'];
        // 已完成：通知重复投递，幂等返回
        if (intval($row['status']) === RefundStatus::COMPLETED) {
            return true;
        }

        $orderId = intval($row['order_id'] ?? 0);
        $order = $orderId > 0
            ? Db::name('orders')->where('id', $orderId)->find()
            : Db::name('orders')->where('order_no', (string)$row['order_no'])->find();
        if (empty($order)) {
            $error = '退款单对应订单不存在';
            Log::warning('[售后通知] 退款单对应订单不存在，refund_no=' . $refundNo);
            self::writeSyncFailureLog($refundNo, (string)($row['order_no'] ?? ''), intval($row['status']), $error);
            return false;
        }

        if (in_array($refundStatus, ['ABNORMAL', 'CLOSED'], true)) {
            // 渠道退款异常/关闭：单据置关闭，释放「打款中」，订单仍在售后流程，
            // 由后台「重新处理」人工改走余额/线下。必须打终态标记，否则 reconcileStuck
            // 会在 30 分钟后无条件回置，reconcileAgreed 再自动重试，形成永不收敛的死循环。
            if (intval($row['status']) === RefundStatus::PROCESSING) {
                (new Refund())->markClosed($refundNo, '渠道退款状态 ' . $refundStatus);
            }
            self::writeTerminalGatewayFailure($refundNo, $refundStatus, '异步通知');
            Log::warning('[售后通知] 渠道退款失败，停止自动重试并转人工，refund_no=' . $refundNo . '，status=' . $refundStatus);
            return true;
        }
        if ($refundStatus !== 'SUCCESS') {
            // PROCESSING 等中间态：保持打款中
            return true;
        }

        // 渠道已确认退款成功（资金已退出）：先落「渠道成功」标记。
        // 即便后续金额/策略校验或本地落账失败，审核与对账也必须只重试落账，
        // 不得回落余额或重新发起原路退款，从根上避免重复打款。
        (new Refund())->markGatewaySuccess($refundNo, $source);

        // 通知金额必须与售后单一致，避免按错误金额收敛
        $notifiedRefund = intval($resource['amount']['refund'] ?? 0);
        if ($notifiedRefund > 0 && $notifiedRefund !== intval($row['refund_fee'])) {
            $error = '通知退款金额与售后单不一致（notify=' . $notifiedRefund . '，doc=' . intval($row['refund_fee']) . '）';
            Log::error('[售后通知] 通知退款金额与售后单不一致，refund_no=' . $refundNo
                . '，notify=' . $notifiedRefund . '，doc=' . intval($row['refund_fee']));
            self::writeSyncFailureLog($refundNo, (string)($row['order_no'] ?? ''), intval($row['status']), $error);
            return false;
        }

        // 订单已收敛（如管理员已重试成功）：只补记单据完成，不重复调用执行器
        if (intval($order['refund'] ?? 0) === 4) {
            (new Refund())->markCompleted($refundNo, [
                'channel' => 'wechat',
                'status'  => 'SUCCESS',
                'sync'    => 'notify',
            ], intval($row['refund_fee']), (string)($row['out_refund_no'] ?? ''));
            return true;
        }
        $orderRefund = intval($order['refund'] ?? 0);
        // 后台直退（无用户申请）预建单：订单仍为未申请但退款单已进入打款流程，
        // 属于直退在途场景；若按「订单已不在退款流程」丢弃通知，会出现钱已退、订单不收敛。
        $directRefund = $orderRefund === 0
            && intval($row['source'] ?? 0) === 2
            && intval($order['paid'] ?? 0) === 1;
        if (!in_array($orderRefund, [1, 2], true) && !$directRefund) {
            $error = '订单已不在退款流程（refund=' . $orderRefund . '）';
            Log::warning('[售后通知] 订单已不在退款流程，refund_no=' . $refundNo);
            self::writeSyncFailureLog($refundNo, (string)($row['order_no'] ?? ''), intval($row['status']), $error);
            return false;
        }

        try {
            $policy = PolicyRegistry::resolve((string)$row['app']);
        } catch (\Throwable $e) {
            $error = '应用售后策略不可用：' . $e->getMessage();
            Log::warning('[售后通知] 应用售后策略不可用，refund_no=' . $refundNo . '：' . $e->getMessage());
            self::writeSyncFailureLog($refundNo, (string)($row['order_no'] ?? ''), intval($row['status']), $error);
            return false;
        }

        // 金额必须与策略口径一致才能自动收敛；不一致（如按份部分退款）留人工核对，避免多退/少退
        $policyOrder = $order;
        if (intval($row['include_delivery_fee'] ?? 0) === 1) {
            $policyOrder['refund_include_delivery_fee'] = 1;
        }
        $expected = $policy->refundableAmount($policyOrder);
        if ($expected !== intval($row['refund_fee'])) {
            $error = '退款金额与策略口径不一致（doc=' . intval($row['refund_fee']) . '，expected=' . $expected . '）';
            Log::warning('[售后通知] 退款金额与策略口径不一致，转人工核对，refund_no=' . $refundNo
                . '，doc=' . intval($row['refund_fee']) . '，expected=' . $expected);
            self::writeSyncFailureLog($refundNo, (string)($row['order_no'] ?? ''), intval($row['status']), $error);
            return false;
        }

        $status = intval($order['status'] ?? 0);
        $needReturn = method_exists($policy, 'needsReturn') ? (bool)$policy->needsReturn($order) : true;
        // 「已收到退回商品」由商家在退货确认时写入售后单，异步到账必须沿用该决策；
        // 不能只看订单当前状态，否则已发货实物订单会在通知收敛时丢失库存回补
        $goodsReceived = intval($row['goods_received'] ?? 0) === 1;
        $params = [
            'app'                  => (string)$row['app'],
            'refund_to'            => intval($row['refund_to']),
            'include_delivery_fee' => intval($row['include_delivery_fee'] ?? 0) === 1 ? 1 : 0,
            'remark'               => '渠道退款到账同步',
            // 到账同步属于系统结算：按人工口径放行策略校验，
            // 避免订单状态在途变化后（如虚拟商品已发货）被用户申请规则误拦
            'source'               => 2,
            'force'                => true,
            // 通知/查单已确认资金退出：执行器只做本地落账，禁止再次调用退款接口，
            // 避免幂等重放遇到 PROCESSING/参数错误后把单据永久留在「打款中」
            'gateway_confirmed'    => true,
            'gateway_payload'      => $resource,
            'gateway_source'       => $source,
            // 库存回补的三种确定场景：未发货（货未发出）、无需退货（虚拟商品）、
            // 或商家已在退货确认时明确「已收到退回商品」并持久化到售后单
            'restore_stock'        => $status === 2 || !$needReturn || $goodsReceived,
            'goods_received'       => $goodsReceived,
            'require_order_refund' => intval($order['refund']),
        ];

        try {
            (new RefundExecutor())->execute($order, $params);
            Log::info('[售后通知] 渠道退款到账同步完成，refund_no=' . $refundNo);
            return true;
        } catch (RefundPendingException $e) {
            // 渠道仍未到账：保持打款中，等下一次通知/对账
            Log::info('[售后通知] 渠道退款仍处理中，refund_no=' . $refundNo);
            return true;
        } catch (\Throwable $e) {
            $error = $e->getMessage();
            Log::error('[售后通知] 渠道退款到账同步失败，refund_no=' . $refundNo . '：' . $e->getMessage());
            // 失败原因写入售后时间线，便于后台直接看到「渠道已成功但本地落账失败」的具体原因
            self::writeSyncFailureLog($refundNo, (string)($row['order_no'] ?? ''), intval($row['status']), $error);
            return false;
        }
    }

    /**
     * 管理员手动同步「打款中」售后单的渠道状态
     *
     * 仅处理微信原路退回：主动查微信退款单，成功则按本地正常退款落账；
     * 渠道处理中 / 未查询到 / 异常关闭均如实返回，不擅自把单据标成完成。
     *
     * @param string $refundNo 售后单号
     * @return array{gateway_status:string,status:int,status_str:string,message:string}
     * @throws \Exception
     */
    public static function syncProcessingRefund(string $refundNo): array
    {
        $row = Db::name('refund')->where('refund_no', $refundNo)->find();
        if (empty($row)) {
            throw new \Exception('售后单不存在');
        }
        $status = intval($row['status']);
        if ($status === RefundStatus::COMPLETED) {
            return [
                'gateway_status' => 'SUCCESS',
                'status'         => RefundStatus::COMPLETED,
                'status_str'     => '已完成',
                'message'        => '该售后单已完成退款',
            ];
        }
        if ($status !== RefundStatus::PROCESSING) {
            throw new \Exception('仅「打款中」的售后单支持同步渠道状态');
        }
        if (intval($row['refund_to'] ?? 0) !== 1) {
            throw new \Exception('仅原路退回支持同步微信退款状态');
        }

        $order = self::findOrderForRefund($row);
        if ((string)($order['pay_channel'] ?? '') !== 'weixin') {
            throw new \Exception('仅微信支付订单支持同步微信退款状态');
        }
        $gatewayStatus = self::queryGatewayRefundStatus($row, $order);
        if ($gatewayStatus === null) {
            return [
                'gateway_status' => 'UNKNOWN',
                'status'         => RefundStatus::PROCESSING,
                'status_str'     => '打款中',
                'message'        => '暂未查询到微信退款状态，请检查支付渠道配置后重试，或到微信商户平台核实退款单',
            ];
        }
        if ($gatewayStatus === 'PROCESSING') {
            Db::name('refund')->where('id', intval($row['id']))->update(['update_time' => time()]);
            return [
                'gateway_status' => 'PROCESSING',
                'status'         => RefundStatus::PROCESSING,
                'status_str'     => '打款中',
                'message'        => '微信侧仍在处理中，尚未到账，请稍后再同步',
            ];
        }
        if (in_array($gatewayStatus, ['ABNORMAL', 'CLOSED'], true)) {
            try {
                (new Refund())->markClosed($refundNo, '渠道退款状态 ' . $gatewayStatus);
                self::writeTerminalGatewayFailure($refundNo, $gatewayStatus, '管理员同步');
            } catch (\Throwable $e) {
                Log::warning('[售后兜底] 渠道终态收敛失败，refund_no=' . $refundNo . '：' . $e->getMessage());
            }
            return [
                'gateway_status' => $gatewayStatus,
                'status'         => RefundStatus::CLOSED,
                'status_str'     => '已关闭',
                'message'        => '微信侧退款异常/关闭，售后单已关闭，可改走余额或线下退款',
            ];
        }
        if ($gatewayStatus === 'NOT_FOUND') {
            $queryNo = (string)($row['out_refund_no'] ?? '') ?: $refundNo;
            return [
                'gateway_status' => 'NOT_FOUND',
                'status'         => RefundStatus::PROCESSING,
                'status_str'     => '打款中',
                'out_refund_no'  => $queryNo,
                'message'        => '微信商户平台未查询到本系统退款单号 ' . $queryNo
                    . '。可能是商户平台手工退款或历史渠道退款；若商户平台已显示退款成功，请使用「手工确认到账」，不要重新发起；'
                    . '仅在商户平台确认没有任何退款记录时才重新发起',
            ];
        }
        if ($gatewayStatus !== 'SUCCESS') {
            return [
                'gateway_status' => $gatewayStatus,
                'status'         => RefundStatus::PROCESSING,
                'status_str'     => '打款中',
                'message'        => '微信退款状态为 ' . $gatewayStatus . '，暂未完成',
            ];
        }

        // 渠道已确认成功：只做本地落账，不再发起退款
        $error = null;
        $ok = self::syncGatewayRefund([
            'out_refund_no' => (string)($row['out_refund_no'] ?? $refundNo),
            'refund_status' => 'SUCCESS',
            'amount'        => ['refund' => intval($row['refund_fee'] ?? 0)],
        ], 'manual', $error);
        if (!$ok) {
            return [
                'gateway_status' => 'SUCCESS',
                'status'         => RefundStatus::PROCESSING,
                'status_str'     => '打款中',
                'message'        => '微信已退款成功，但本地落账失败：' . ($error ?: '未知原因'),
            ];
        }
        return [
            'gateway_status' => 'SUCCESS',
            'status'         => RefundStatus::COMPLETED,
            'status_str'     => '已完成',
            'message'        => '渠道已退款成功，售后单已同步为已完成',
        ];
    }

    /**
     * 管理员手工确认渠道已退款成功（最后一层兜底）
     *
     * 仅在微信原路退回且本地仍为「打款中」时可用；必须填写核实说明，退款日志全程留痕。
     * 落账仍走统一执行器（结算流水、订单退款状态、权益回滚），不允许直接改售后单状态。
     *
     * @param string $refundNo 售后单号
     * @param array  $operator 操作人
     * @param string $remark   核实说明（必填）
     * @return array{status:int,status_str:string,message:string}
     * @throws \Exception
     */
    public static function manuallyConfirmProcessing(string $refundNo, array $operator, string $remark): array
    {
        $remark = trim($remark);
        if ($remark === '') {
            throw new \Exception('请填写手工确认说明');
        }
        $row = Db::name('refund')->where('refund_no', $refundNo)->find();
        if (empty($row)) {
            throw new \Exception('售后单不存在');
        }
        if (intval($row['status']) !== RefundStatus::PROCESSING) {
            throw new \Exception('仅「打款中」的售后单支持手工确认到账');
        }
        if (intval($row['refund_to'] ?? 0) !== 1) {
            throw new \Exception('仅原路退回支持手工确认渠道到账');
        }
        $order = self::findOrderForRefund($row);
        if ((string)($order['pay_channel'] ?? '') !== 'weixin') {
            throw new \Exception('仅微信支付订单支持手工确认渠道到账');
        }
        if (intval($order['refund'] ?? 0) !== 1) {
            throw new \Exception('订单当前不在退款申请中，不能手工完成');
        }

        RefundLog::write(
            $refundNo,
            (string)($row['order_no'] ?? ''),
            RefundStatus::PROCESSING,
            RefundStatus::PROCESSING,
            '管理员手工确认渠道退款成功',
            $remark,
            2,
            self::operatorId($operator)
        );
        $error = null;
        // 手工确认以售后单号定位本地单据，不依赖可能已过期/不一致的渠道退款单号
        $ok = self::syncGatewayRefund([
            'out_refund_no' => $refundNo,
            'refund_status' => 'SUCCESS',
            'amount'        => ['refund' => intval($row['refund_fee'] ?? 0)],
        ], 'manual', $error);
        if (!$ok) {
            throw new \Exception('本地落账失败：' . ($error ?: '未知原因，请查看退款日志'));
        }
        return [
            'status'     => RefundStatus::COMPLETED,
            'status_str' => '已完成',
            'message'    => '已手工确认到账并完成退款',
        ];
    }

    /**
     * 管理员重新发起「打款中」的原路退款
     *
     * 仅用于渠道查单明确返回 NOT_FOUND、且管理员已在商户平台核实没有该笔退款记录的场景。
     * 复用原退款单号重试：微信退款接口对同一 out_refund_no 幂等，不会重复退款；
     * 不使用「手工确认到账」，避免把未真实退款的订单错误置为已完成。
     *
     * @param string $refundNo 售后单号
     * @param array  $operator 操作人
     * @param string $remark   重试说明
     * @return array{status:int,status_str:string,message:string}
     * @throws \Exception
     */
    public static function retryProcessingRefund(string $refundNo, array $operator = [], string $remark = ''): array
    {
        $remark = trim($remark);
        $row = Db::name('refund')->where('refund_no', $refundNo)->find();
        if (empty($row)) {
            throw new \Exception('售后单不存在');
        }
        if (intval($row['status']) !== RefundStatus::PROCESSING) {
            throw new \Exception('仅「打款中」的售后单支持重新发起退款');
        }
        // 渠道已确认退款成功（资金已退出）：重新发起会重复打款，必须拦死
        if (self::hasGatewaySuccess($row)) {
            throw new \Exception('渠道已确认退款成功，禁止重新发起，请等待本地落账完成或联系技术人员处理');
        }
        if (intval($row['refund_to'] ?? 0) !== 1) {
            throw new \Exception('仅原路退回支持重新发起退款');
        }
        $order = self::findOrderForRefund($row);
        if ((string)($order['pay_channel'] ?? '') !== 'weixin') {
            throw new \Exception('仅微信支付订单支持重新发起退款');
        }
        if (intval($order['refund'] ?? 0) !== 1) {
            throw new \Exception('订单当前不在退款申请中，不能重新发起');
        }

        RefundLog::write(
            $refundNo,
            (string)($row['order_no'] ?? ''),
            RefundStatus::PROCESSING,
            RefundStatus::PROCESSING,
            '管理员重新发起原路退款',
            $remark,
            2,
            self::operatorId($operator)
        );

        try {
            $result = (new RefundExecutor())->execute($order, [
                'app'                  => (string)($row['app'] ?? 'reservation'),
                'refund_to'            => 1,
                'refund_fee'           => intval($row['refund_fee'] ?? 0),
                'remark'               => $remark !== '' ? $remark : '管理员重新发起原路退款',
                'source'               => intval($row['source'] ?? 1) ?: 1,
                // 单据保持当前「打款中」，持锁重读后仍校验订单仍在退款申请中
                'require_doc_status'   => RefundStatus::PROCESSING,
                'require_order_refund' => 1,
            ]);
        } catch (RefundPendingException $e) {
            return [
                'status'     => RefundStatus::PROCESSING,
                'status_str' => '打款中',
                'message'    => '已重新向微信发起退款，渠道仍在处理中，请稍后同步状态',
            ];
        } catch (RefundResultUnknownException $e) {
            throw new \Exception('重新发起退款结果未知，请稍后同步渠道状态：' . $e->getMessage());
        } catch (\Throwable $e) {
            throw new \Exception('重新发起退款失败：' . $e->getMessage());
        }

        return [
            'status'     => RefundStatus::COMPLETED,
            'status_str' => '已完成',
            'message'    => '重新发起退款成功，售后单已完成',
            'result'     => $result,
        ];
    }

    /**
     * 按售后单找订单（优先 order_id，兼容历史单 order_no）
     *
     * @param array $row 售后单
     * @return array
     * @throws \Exception
     */
    private static function findOrderForRefund(array $row): array
    {
        $orderId = intval($row['order_id'] ?? 0);
        $order = $orderId > 0
            ? Db::name('orders')->where('id', $orderId)->find()
            : Db::name('orders')->where('order_no', (string)$row['order_no'])->find();
        if (empty($order)) {
            throw new \Exception('售后单关联订单不存在');
        }
        return $order;
    }
}
