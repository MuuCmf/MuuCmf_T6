<?php

namespace app\common\service\pay;

/**
 * 支付网关确定性拒绝
 *
 * 与「结果未知」区分：网关已明确返回业务错误（参数错误、余额不足、单号不存在等），
 * 后续资金动作一定未发生，调用方可以安全改走其他退款方式或提示人工处理，
 * 不能像网络超时/5xx 那样保留「结果未知」等待对账。
 */
class PayRejectedException extends \Exception
{
}
