<?php

namespace app\common\service\evaluate;

/**
 * 通用评价校验
 *
 * 订单状态统一语义：1 待付款 / 2 待发货 / 3 待收货 / 4 待评价 / 5 已完成。
 * 评价后订单会直接置为已完成，因此要求订单已支付、无在途售后且已到待评价状态，
 * 避免待付款、已取消、待服务等订单通过评价跳过结算或释放流程。
 */
class CommonGuard implements EvaluateGuardInterface
{
    public function validate(array $order): void
    {
        if (intval($order['paid'] ?? 0) !== 1) {
            throw new \Exception('订单未支付或已退款，暂不能评价');
        }
        if (in_array(intval($order['refund'] ?? 0), [1, 2, 3], true)) {
            throw new \Exception('订单售后处理中，暂不能评价');
        }
        if (!in_array(intval($order['status'] ?? 0), [4, 5], true)) {
            throw new \Exception('订单尚未完成服务，暂不能评价');
        }
    }

    public function validateSubmit(array $order, array $evaluate): void
    {
        // 通用模块沿用原逻辑：已隐藏的评价允许重新提交覆盖
    }

    public function orderUpdate(array $order): array
    {
        return [
            'status' => 5, // 已评价
            'evaluate' => 1,
        ];
    }

    /**
     * 默认允许自动补评价；需要「必须实际消费才能评价」的模块自行覆盖
     */
    public function autoEvaluable(array $order): bool
    {
        return true;
    }
}
