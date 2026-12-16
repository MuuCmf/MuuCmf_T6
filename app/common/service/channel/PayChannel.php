<?php

namespace app\common\service\channel;

/**
 * 来源渠道与支付方式的统一映射
 *
 * 订单的 channel 表示用户从哪个端下单，pay_channel 表示实际使用哪家支付能力。
 * 两者必须由服务端按固定关系推导，不能信任客户端传入的 pay_channel：
 *  - 抖音小程序支付在渠道侧记为 douyin，百度小程序记为 baidu；
 *  - 微信 H5 / 公众号 / 小程序 / PC / APP 均走微信支付；
 *  - 企业微信、支付宝小程序目前没有完整支付链路，明确返回不支持，避免把订单写成错误渠道。
 */
class PayChannel
{
    /** 渠道 => 支付方式 */
    public const MAP = [
        'h5'            => 'weixin',
        'weixin_h5'     => 'weixin',
        'weixin_mp'     => 'weixin',
        'weixin_work'   => 'weixin',
        'pc'            => 'weixin',
        'app_android'   => 'weixin',
        'app_ios'       => 'weixin',
        'app_harmony'   => 'weixin',
        'douyin_mp'     => 'douyin',
        'baidu_mp'      => 'baidu',
        'alipay_mp'     => 'alipay',
    ];

    /** 已接通真实支付能力的渠道 */
    public const PAYABLE_CHANNELS = [
        'h5',
        'weixin_h5',
        'weixin_mp',
        'pc',
        'app_android',
        'app_ios',
        'app_harmony',
        'douyin_mp',
        'baidu_mp',
    ];

    /** 已接通原路退款能力的支付方式（目前仅微信） */
    public const ORIGINAL_REFUND_PAY_CHANNELS = ['weixin'];

    /**
     * 按来源渠道推导支付方式
     */
    public static function resolve(string $channel): string
    {
        return self::MAP[$channel] ?? '';
    }

    /**
     * 渠道是否已接入支付
     */
    public static function supports(string $channel): bool
    {
        return in_array($channel, self::PAYABLE_CHANNELS, true);
    }

    /**
     * 校验渠道并返回支付方式；不支持时直接抛错，避免继续写订单
     */
    public static function requirePayable(string $channel): string
    {
        if ($channel === '') {
            throw new \Exception('订单来源渠道为空，无法发起支付');
        }
        if (!self::supports($channel)) {
            if ($channel === 'weixin_work') {
                throw new \Exception('企业微信内暂不支持直接支付，请在微信中打开后重试');
            }
            if ($channel === 'alipay_mp') {
                throw new \Exception('支付宝小程序暂未接入在线支付');
            }
            throw new \Exception('当前渠道暂不支持支付：' . $channel);
        }

        $payChannel = self::resolve($channel);
        if ($payChannel === '') {
            throw new \Exception('当前渠道缺少支付方式映射：' . $channel);
        }

        return $payChannel;
    }

    /**
     * 是否支持原路退款
     */
    public static function supportsOriginalRefund(string $payChannel): bool
    {
        return in_array($payChannel, self::ORIGINAL_REFUND_PAY_CHANNELS, true);
    }
}
