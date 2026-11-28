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
    ];

    public static function name(string $shipperCode): string
    {
        return self::MAP[$shipperCode] ?? '';
    }

    public static function isValid(string $shipperCode): bool
    {
        return $shipperCode !== '' && array_key_exists($shipperCode, self::MAP);
    }
}
