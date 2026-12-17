<?php

namespace app\common\service;

/**
 * 金额口径（分 ↔ 元）
 *
 * 全站约定：数据库与业务计算一律用「分」的整数，只有展示层才转成「元」。
 * 本类只做格式转换，不做汇率、折扣、取整策略等业务计算。
 *
 * 为什么不用 float 存金额：累加与相乘会引入二进制误差；转换时统一四舍五入到分，
 * 避免 0.29 * 100 = 28.999... 这类问题。
 */
final class Money
{
    /**
     * 分 → 元，固定两位小数（展示用）
     *
     * 例：1 → 0.01，100 → 1.00，1234 → 12.34
     *
     * @param mixed $fen 金额（分）
     * @return string
     */
    public static function fenToYuan($fen): string
    {
        return sprintf('%.2f', intval($fen) / 100);
    }

    /**
     * 分 → 元，去掉无意义的尾随 0（券面额等紧凑展示用）
     *
     * 例：1000 → 10，1050 → 10.5，1 → 0.01
     *
     * @param mixed $fen 金额（分）
     * @return string
     */
    public static function fenToYuanTrim($fen): string
    {
        return rtrim(rtrim(number_format(intval($fen) / 100, 2, '.', ''), '0'), '.');
    }

    /**
     * 分 → 元（float，保留两位小数，负数按 0 处理）
     *
     * 只给统计/JSON 这类必须用数值类型的场景；展示请优先用 fenToYuan()。
     *
     * @param mixed $fen 金额（分）
     * @return float
     */
    public static function fenToYuanFloat($fen): float
    {
        return round(max(0, intval($fen)) / 100, 2);
    }

    /**
     * 元 → 分（四舍五入到分，负数与非数字按 0 处理）
     *
     * @param mixed $yuan 金额（元），兼容历史字符串/浮点数据
     * @return int
     */
    public static function yuanToFen($yuan): int
    {
        if (!is_numeric($yuan)) {
            return 0;
        }

        return max(0, intval(round(floatval($yuan) * 100)));
    }
}
