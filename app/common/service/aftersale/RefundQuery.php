<?php

namespace app\common\service\aftersale;

use think\facade\Db;
use app\common\service\aftersale\policy\PolicyRegistry;

/**
 * 售后单查询
 *
 * 统一各应用后台订单列表/详情对售后单的读取口径，避免每个模块各写一份 getRefundMap。
 * 同一订单存在多次申请（重新申请会重置同一条单据）时取最新一条。
 */
class RefundQuery
{
    /** 售后单状态文案 */
    public const STATUS_TEXT = [
        RefundStatus::WAIT_AUDIT  => '待审核',
        RefundStatus::AGREED      => '已同意',
        RefundStatus::REJECTED    => '已拒绝',
        RefundStatus::PROCESSING  => '打款中',
        RefundStatus::COMPLETED   => '已完成',
        RefundStatus::CLOSED      => '已关闭',
        RefundStatus::RETURNING   => '退货中',
    ];

    /** 退款去向文案 */
    public const TARGET_TEXT = [
        0 => '用户余额',
        1 => '原路退回',
        2 => '线下已退款（仅登记）',
        3 => '积分',
    ];

    /**
     * 售后单状态文案
     */
    public static function statusText(int $status): string
    {
        return self::STATUS_TEXT[$status] ?? '未知';
    }

    /**
     * 退款去向文案
     */
    public static function targetText(int $target): string
    {
        return self::TARGET_TEXT[$target] ?? '未知';
    }

    /**
     * 批量获取订单最新售后单（以订单号为键）
     *
     * @param array $orderNos 订单号列表
     * @return array [order_no => 售后单信息]
     */
    public static function mapByOrderNos(array $orderNos): array
    {
        $orderNos = array_values(array_filter(array_map('strval', $orderNos)));
        if (empty($orderNos)) {
            return [];
        }
        $rows = Db::name('refund')
            ->whereIn('order_no', $orderNos)
            ->order('id desc')
            ->select()
            ->toArray();
        $map = [];
        foreach ($rows as $row) {
            // 同一订单存在多次申请时仅保留最新售后单
            if (isset($map[$row['order_no']])) {
                continue;
            }
            $map[$row['order_no']] = self::format($row);
        }
        return $map;
    }

    /**
     * 获取指定订单最新售后单
     *
     * @param string $orderNo 订单号
     * @return array|null
     */
    public static function latestByOrderNo(string $orderNo): ?array
    {
        if ($orderNo === '') {
            return null;
        }
        $row = Db::name('refund')->where('order_no', $orderNo)->order('id desc')->find();
        return empty($row) ? null : self::format($row);
    }

    /**
     * 售后单展示增强
     *
     * 统一各端（后台列表/详情、用户端详情）的展示口径：
     * 积分订单的退款项为积分数量，需按积分展示；同时补充该订单可选的退款去向。
     *
     * @param array $info  售后单信息（latestByOrderNo / mapByOrderNos 输出）
     * @param array $order 订单数据（含 pay_channel / paid_fee / app）
     * @return array
     */
    public static function decorate(array $info, array $order): array
    {
        // 与退款策略、自动退款、去向判定及申请通知保持同一口径：channel 或 pay_channel 任一为 score 即积分单
        $isScore = (string)($order['pay_channel'] ?? '') === 'score'
            || (string)($order['channel'] ?? '') === 'score';
        $info['refund_fee_unit'] = $isScore ? '积分' : '元';
        if ($isScore) {
            $info['refund_fee'] = (string)intval($info['refund_fee_fen'] ?? 0);
        }

        $info['allowed_targets'] = self::allowedTargets($order);

        // 退货收货地址：仅在「退货中」需要买家寄回时下发；策略未声明该能力或店铺未配置时保持 null
        $info['return_address'] = null;
        if (intval($info['status'] ?? 0) === RefundStatus::RETURNING) {
            try {
                $policy = PolicyRegistry::resolve((string)($order['app'] ?? ''));
                if (method_exists($policy, 'returnAddress')) {
                    $address = $policy->returnAddress($order);
                    $info['return_address'] = !empty($address['address']) ? $address : null;
                }
            } catch (\Throwable $e) {
                $info['return_address'] = null;
            }
        }

        return $info;
    }

    /**
     * 按订单策略解析可用退款去向（供无售后单的后台直退也使用同一口径）
     *
     * @param array $order 订单数据
     * @return int[] 策略未接入或解析失败时返回空数组，避免前端自行猜测
     */
    public static function allowedTargets(array $order): array
    {
        try {
            $policy = PolicyRegistry::resolve((string)($order['app'] ?? ''));
            return array_values(array_map('intval', (array)$policy->allowedTargets($order)));
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * 在途售后单状态：存在这些状态的单据时，订单不应继续推进确认收货/发放佣金等生命周期动作
     */
    public const ACTIVE_STATUSES = [
        RefundStatus::WAIT_AUDIT,
        RefundStatus::AGREED,
        RefundStatus::PROCESSING,
        RefundStatus::RETURNING,
    ];

    /**
     * 订单是否存在在途售后单
     *
     * 以售后单为事实来源；同时兼容接入前 orders.refund=1/2/3 但尚无售后单的历史订单。
     *
     * @param string $orderNo 订单号
     * @param array  $order   订单数据（用于历史标记回退判断）
     */
    public static function hasActive(string $orderNo, array $order = []): bool
    {
        $latest = self::latestByOrderNo($orderNo);
        if ($latest && in_array(intval($latest['status']), self::ACTIVE_STATUSES, true)) {
            return true;
        }
        return in_array(intval($order['refund'] ?? 0), [1, 2, 3], true);
    }

    /**
     * 批量取在途售后单的订单号（供定时任务批量排除）
     *
     * @param int    $shopid 店铺ID，0 表示不限店铺
     * @param string $app    应用标识，空表示不限应用
     * @return string[]
     */
    public static function activeOrderNos(int $shopid = 0, string $app = ''): array
    {
        $query = Db::name('refund')->whereIn('status', self::ACTIVE_STATUSES);
        if ($shopid > 0) {
            $query->where('shopid', $shopid);
        }
        if ($app !== '') {
            $query->where('app', $app);
        }
        return array_values(array_unique(array_map('strval', $query->column('order_no'))));
    }

    /**
     * 售后单输出格式化
     */
    private static function format(array $row): array
    {
        $status = intval($row['status'] ?? 0);
        $target = intval($row['refund_to'] ?? 0);
        // 线下退款的实际退款金额落在 gateway_result（无该字段时为 null，不参与展示）
        $gateway = json_decode((string)($row['gateway_result'] ?? ''), true);
        $actualFee = is_array($gateway) && array_key_exists('actual_fee', $gateway)
            ? intval($gateway['actual_fee'])
            : null;
        return [
            'refund_no'       => (string)($row['refund_no'] ?? ''),
            'order_no'        => (string)($row['order_no'] ?? ''),
            'status'          => $status,
            'status_str'      => self::statusText($status),
            'refund_to'       => $target,
            'refund_to_str'   => self::targetText($target),
            'refund_fee'           => number_format(intval($row['refund_fee'] ?? 0) / 100, 2, '.', ''),
            'refund_fee_fen'       => intval($row['refund_fee'] ?? 0),
            'include_delivery_fee' => intval($row['include_delivery_fee'] ?? 0) === 1 ? 1 : 0,
            'actual_fee_yuan'      => $actualFee === null ? '' : number_format($actualFee / 100, 2, '.', ''),
            'reason'          => (string)($row['reason'] ?? ''),
            'source'          => intval($row['source'] ?? 2),
            'return_company'  => (string)($row['return_company'] ?? ''),
            'return_no'       => (string)($row['return_no'] ?? ''),
            'return_time'     => intval($row['return_time'] ?? 0),
            'return_time_str' => !empty($row['return_time']) ? date('Y-m-d H:i:s', intval($row['return_time'])) : '',
            // 退货收货确认与完成时间：后台售后进度条据此判断「收到退货」「退款成功」两步是否已完成
            'goods_received'    => intval($row['goods_received'] ?? 0),
            'complete_time'     => intval($row['complete_time'] ?? 0),
            'complete_time_str' => !empty($row['complete_time']) ? date('Y-m-d H:i:s', intval($row['complete_time'])) : '',
            'create_time_str' => !empty($row['create_time']) ? date('Y-m-d H:i:s', intval($row['create_time'])) : '',
            'update_time_str' => !empty($row['update_time']) ? date('Y-m-d H:i:s', intval($row['update_time'])) : '',
        ];
    }
}
