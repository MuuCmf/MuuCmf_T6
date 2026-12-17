<?php

namespace app\common\service;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * 自然日 / 周 / 月 / 季度时间区间（半开区间）
 *
 * 统一口径：
 * - 本地时区（跟随 config/app.php 的 default_timezone）；
 * - 一律返回 [start, end)：start 含、end 不含，end 是下一周期的起点；
 * - 周一为一周起点；
 * - 当前周期取自然周期末（今日到次日 00:00，而不是 now）。
 *
 * 为什么半开：整数秒时间戳下与历史的 [00:00:00, 23:59:59] 完全等价，
 * 但对 datetime/带毫秒的列不会漏掉 23:59:59.500；查询统一写
 *   where($field, '>=', $start)->where($field, '<', $end)
 * 不再拼 ' 23:59:59'。
 *
 * 旧全局函数 dayTime()/weekTime()/monthTime() 保留为闭区间兼容壳，
 * 内部委托本类；新代码请直接用本类。
 */
final class TimeRange
{
    const UNIT_DAY = 'day';

    const UNIT_WEEK = 'week';

    const UNIT_MONTH = 'month';

    const UNIT_QUARTER = 'quarter';

    /**
     * 今日 [00:00, 次日 00:00)
     *
     * @param int|null $at 基准时间戳，默认当前
     * @return array{0:int,1:int}
     */
    public static function day(?int $at = null): array
    {
        $start = self::at($at)->setTime(0, 0, 0);

        return [$start->getTimestamp(), $start->modify('+1 day')->getTimestamp()];
    }

    /**
     * 本周 [周一 00:00, 下周一 00:00)
     *
     * @param int|null $at
     * @return array{0:int,1:int}
     */
    public static function week(?int $at = null): array
    {
        $start = self::at($at)->setTime(0, 0, 0);
        // N：1=周一 … 7=周日
        $offset = (int) $start->format('N') - 1;
        if ($offset > 0) {
            $start = $start->modify('-' . $offset . ' days');
        }

        return [$start->getTimestamp(), $start->modify('+7 days')->getTimestamp()];
    }

    /**
     * 本月 [1 日 00:00, 下月 1 日 00:00)
     *
     * @param int|null $at
     * @return array{0:int,1:int}
     */
    public static function month(?int $at = null): array
    {
        $base  = self::at($at);
        $start = $base->setDate((int) $base->format('Y'), (int) $base->format('n'), 1)->setTime(0, 0, 0);

        return [$start->getTimestamp(), $start->modify('+1 month')->getTimestamp()];
    }

    /**
     * 本季度 [季首日 00:00, 下季首日 00:00)
     *
     * @param int|null $at
     * @return array{0:int,1:int}
     */
    public static function quarter(?int $at = null): array
    {
        $base = self::at($at);
        $month = (int) $base->format('n');
        $quarterStart = intdiv($month - 1, 3) * 3 + 1;
        $start = $base->setDate((int) $base->format('Y'), $quarterStart, 1)->setTime(0, 0, 0);

        return [$start->getTimestamp(), $start->modify('+3 months')->getTimestamp()];
    }

    /**
     * 上一周期 [上一周期 start, 本周期 start)
     *
     * @param string   $unit day / week / month / quarter
     * @param int|null $at
     * @return array{0:int,1:int}
     */
    public static function previous(string $unit, ?int $at = null): array
    {
        $unit = strtolower(trim($unit));
        switch ($unit) {
            case self::UNIT_DAY:
                $current = self::day($at);
                $modify = '-1 day';
                break;
            case self::UNIT_WEEK:
                $current = self::week($at);
                $modify = '-7 days';
                break;
            case self::UNIT_MONTH:
                $current = self::month($at);
                $modify = '-1 month';
                break;
            case self::UNIT_QUARTER:
                $current = self::quarter($at);
                $modify = '-3 months';
                break;
            default:
                throw new InvalidArgumentException('不支持的时间单位：' . $unit);
        }

        $prevStart = self::at($current[0])->modify($modify)->getTimestamp();

        return [$prevStart, $current[0]];
    }

    /**
     * 把区间格式化成字符串边界（供 datetime/date 字符串列使用）
     *
     * @param array  $range
     * @param string $format
     * @return array{0:string,1:string}
     */
    public static function format(array $range, string $format = 'Y-m-d H:i:s'): array
    {
        return [date($format, (int) $range[0]), date($format, (int) $range[1])];
    }

    /**
     * 把半开区间应用到查询：field >= start AND field < end
     *
     * @param object $query 查询对象
     * @param string $field 时间字段
     * @param array  $range [start, end)
     * @return object 原查询对象，便于链式调用
     */
    public static function apply($query, string $field, array $range)
    {
        return $query->where($field, '>=', (int) $range[0])
            ->where($field, '<', (int) $range[1]);
    }

    /**
     * 基准时间戳 → 本地时区的不可变时间对象
     *
     * @param int|null $at
     * @return DateTimeImmutable
     */
    private static function at(?int $at = null): DateTimeImmutable
    {
        $timezone = new DateTimeZone(date_default_timezone_get());

        return (new DateTimeImmutable('@' . ($at === null ? time() : $at)))->setTimezone($timezone);
    }
}
