<?php

namespace app\common\service\logistics\Support;

/**
 * 快递公司编码与名称的唯一定义，供发货校验和物流结果展示共用。
 */
final class ShipperCatalog
{
    public const MAP = [
        'SF'   => '顺丰快递',
        'HTKY' => '百世快递',
        'ZTO'  => '中通快递',
        'STO'  => '申通快递',
        'YTO'  => '圆通速递',
        'YD'   => '韵达速递',
        'YZPY' => '邮政快递包裹',
        'EMS'  => 'EMS',
        'HHTT' => '天天快递',
        'JD'   => '京东快递',
        'UC'   => '优速快递',
        'DBL'  => '德邦快递',
        'JTSD' => '极兔速递',
        'ZYE'  => '众邮快递',
        'ZJS'  => '宅急送',
        'TNT'  => 'TNT国际快递',
        'UPS'  => 'UPS',
        'DHL'  => 'DHL-中国件',
        'FEDEX' => 'FEDEX联邦（国内）',
    ];

    public static function name(string $shipperCode): string
    {
        return self::MAP[$shipperCode] ?? '';
    }

    /**
     * 编码格式是否可提交查询：仅拦截中文、空格、符号等明显非法编码，
     * 目录外的合法编码（如 ERP 回传的跨越速运 QFKD）交由服务商判定，避免误拦截。
     */
    public static function isWellFormed(string $shipperCode): bool
    {
        return preg_match('/^[A-Z0-9]{2,10}$/', $shipperCode) === 1;
    }
}
