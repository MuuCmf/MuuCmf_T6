<?php

namespace app\common\service\aftersale\executor;

/**
 * 渠道已受理、退款尚未到账
 *
 * 微信等渠道的退款是异步的，申请接口返回 PROCESSING 只代表受理成功，
 * 不能据此把订单置为「已退款」。此异常用于中止执行器后续落账，
 * 退款单保持「打款中」，等待渠道退款通知或对账再次收敛。
 */
class RefundPendingException extends \Exception
{
}
