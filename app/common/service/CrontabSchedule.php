<?php

namespace app\common\service;

/**
 * 计划任务周期计算
 *
 * 调度器使用 Timer 时，间隔从 worker 启动时刻开始累计，不对齐墙钟；
 * nextRunAt 对间隔类按「上次运行时间 + 间隔」计算，避免展示时间与真实触发不一致。
 */
class CrontabSchedule
{
    protected const MIN_INTERVAL = 60;

    public static function toRule(array $task): ?string
    {
        $p = self::parts($task);
        switch ((string)($task['cycle'] ?? '')) {
            case 'month':
                $d = max(1, min(31, $p['d']));
                return "{$p['i']} {$p['h']} {$d} * *";
            case 'week':
                $d = max(1, min(7, $p['d']));
                $d = $d === 7 ? 0 : $d;
                return "{$p['i']} {$p['h']} * * {$d}";
            case 'day':
                return "{$p['i']} {$p['h']} * * *";
            case 'hour':
                return "{$p['i']} * * * *";
            default:
                return null;
        }
    }

    public static function intervalSeconds(array $task): int
    {
        $p = self::parts($task);
        switch ((string)($task['cycle'] ?? '')) {
            case 'minute-n':
                $interval = $p['i'] * 60;
                break;
            case 'hour-n':
                $interval = ($p['h'] * 3600) + ($p['i'] * 60);
                break;
            case 'day-n':
                $interval = ($p['d'] * 86400) + ($p['h'] * 3600) + ($p['i'] * 60);
                break;
            default:
                $interval = self::MIN_INTERVAL;
        }

        return max(self::MIN_INTERVAL, $interval);
    }

    public static function nextRunAt(array $task, int $lastRunAt = 0): int
    {
        $now = time();
        $base = $lastRunAt > 0 ? $lastRunAt : $now;
        $rule = self::toRule($task);
        if ($rule === null) {
            return max($now, $base + self::intervalSeconds($task));
        }

        $p = self::parts($task);
        $cycle = (string)($task['cycle'] ?? '');
        $month = (int)date('n', $base);
        $year = (int)date('Y', $base);

        if ($cycle === 'hour') {
            // 从当前周期开始查找，避免 lastRunAt=0（今天尚未运行）时跳过本小时的排期
            for ($k = 0; $k <= 48; $k++) {
                $ts = mktime((int)date('G', $base) + $k, $p['i'], 0, $month, (int)date('j', $base), $year);
                if ($ts > $now) {
                    return $ts;
                }
            }
        }

        if ($cycle === 'week') {
            $target = max(1, min(7, $p['d']));
            for ($k = 0; $k <= 14; $k++) {
                $ts = mktime($p['h'], $p['i'], 0, $month, (int)date('j', $base) + $k, $year);
                if ($ts > $now && (int)date('N', $ts) === $target) {
                    return $ts;
                }
            }
            return $now + 604800;
        }

        for ($k = 0; $k <= 32; $k++) {
            $day = $cycle === 'month' ? max(1, min(31, $p['d'])) : (int)date('j', $base) + $k;
            $targetMonth = $cycle === 'month' ? $month + $k : $month;
            $ts = mktime($p['h'], $p['i'], 0, $targetMonth, $day, $year);
            if ($ts <= $now) {
                continue;
            }
            if ($cycle === 'month' && (int)date('j', $ts) !== max(1, min(31, $p['d']))) {
                continue;
            }
            return $ts;
        }

        return $now + self::intervalSeconds($task);
    }

    /**
     * 计算 at 时刻之前最近一个计划排期点（用于运行记录的计划执行时间）
     * 间隔类无法从配置推导墙钟排期，直接返回 at。
     */
    public static function slotAt(array $task, int $at): int
    {
        if (self::toRule($task) === null) {
            return $at;
        }

        $p = self::parts($task);
        $cycle = (string)($task['cycle'] ?? '');
        $month = (int)date('n', $at);
        $year = (int)date('Y', $at);
        $day = (int)date('j', $at);

        if ($cycle === 'hour') {
            $ts = mktime((int)date('G', $at), $p['i'], 0, $month, $day, $year);

            return $ts > $at ? $ts - 3600 : $ts;
        }

        if ($cycle === 'day') {
            $ts = mktime($p['h'], $p['i'], 0, $month, $day, $year);

            return $ts > $at ? mktime($p['h'], $p['i'], 0, $month, $day - 1, $year) : $ts;
        }

        if ($cycle === 'week') {
            $target = max(1, min(7, $p['d']));
            for ($k = 0; $k <= 7; $k++) {
                $ts = mktime($p['h'], $p['i'], 0, $month, $day - $k, $year);
                if ($ts <= $at && (int)date('N', $ts) === $target) {
                    return $ts;
                }
            }

            return $at;
        }

        if ($cycle === 'month') {
            $targetDay = max(1, min(31, $p['d']));
            for ($k = 0; $k <= 12; $k++) {
                $ts = mktime($p['h'], $p['i'], 0, $month - $k, $targetDay, $year);
                if ($ts <= $at && (int)date('j', $ts) === $targetDay) {
                    return $ts;
                }
            }

            return $at;
        }

        return $at;
    }

    public static function cycleKey(array $task, int $at): string
    {
        $cycle = (string)($task['cycle'] ?? '');
        if (in_array($cycle, ['minute-n', 'hour-n', 'day-n'], true)) {
            return $cycle . ':' . (int)floor($at / self::intervalSeconds($task));
        }
        switch ($cycle) {
            case 'month':
                return 'month:' . date('Y-m', $at);
            case 'week':
                return 'week:' . date('o-W', $at);
            case 'day':
                return 'day:' . date('Y-m-d', $at);
            case 'hour':
                return 'hour:' . date('Y-m-d-H', $at);
            default:
                return $cycle . ':' . $at;
        }
    }

    public static function configHash(array $tasks): string
    {
        $parts = [];
        foreach ($tasks as $task) {
            $parts[] = implode('|', [
                $task['id'] ?? 0,
                $task['shopid'] ?? 0,
                $task['execute'] ?? '',
                $task['cycle'] ?? '',
                $task['day'] ?? 0,
                $task['hour'] ?? 0,
                $task['minute'] ?? 0,
                $task['status'] ?? 0,
            ]);
        }
        sort($parts);

        return md5(implode("\n", $parts));
    }

    protected static function parts(array $task): array
    {
        return [
            'd' => max(0, intval($task['day'] ?? 0)),
            'h' => max(0, min(23, intval($task['hour'] ?? 0))),
            'i' => max(0, min(59, intval($task['minute'] ?? 0))),
        ];
    }
}
