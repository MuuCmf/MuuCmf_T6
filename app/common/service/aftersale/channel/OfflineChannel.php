<?php

namespace app\common\service\aftersale\channel;

/**
 * 线下人工退款渠道
 * 不产生资金动作，仅登记退款结果与备注，便于后续对账
 */
class OfflineChannel implements RefundChannelInterface
{
    public function transfer(array $order, array $refund, int $amount): array
    {
        return [];
    }

    public function settle(array $order, array $refund, int $amount, array $transferResult): array
    {
        // 实退金额默认等于应退金额；商家实际线下退款不同时可按录入值留痕，便于账实核对
        $actualFee = array_key_exists('actual_fee', $refund) ? intval($refund['actual_fee']) : $amount;
        return [
            'channel'    => 'manual',
            'remark'     => (string)($refund['remark'] ?? ''),
            'actual_fee' => $actualFee,
        ];
    }
}
