<?php

namespace app\common\service;

use think\facade\Db;
use app\common\model\CrontabRun;

/**
 * 计划任务历史数据清理
 *
 * 执行日志默认保留 30 天，运行记录默认保留 180 天。
 * 运行记录只清理终态，queued/running 不会被删除，避免清理正在执行或等待执行的任务。
 */
class CrontabRetention
{
    public const DEFAULT_LOG_DAYS = 30;
    public const DEFAULT_RUN_DAYS = 180;
    public const MIN_DAYS = 7;
    public const BATCH_SIZE = 5000;
    public const MAX_BATCHES = 20;

    /**
     * 预统计待清理数量，不执行删除
     *
     * @param bool $allShops true=全局清理；false=只清理指定 shopid（0 表示平台店铺本身）
     */
    public static function preview(int $logDays = 0, int $runDays = 0, int $shopid = 0, bool $allShops = false): array
    {
        [$logDays, $runDays] = self::normalizeDays($logDays, $runDays);
        $shopid = max(0, $shopid);
        $now = time();
        $logCutoff = $now - $logDays * 86400;
        $runCutoff = $now - $runDays * 86400;

        return [
            'log_days' => $logDays,
            'run_days' => $runDays,
            'shopid' => $shopid,
            'all_shops' => $allShops,
            'log_cutoff' => $logCutoff,
            'run_cutoff' => $runCutoff,
            'log_cutoff_str' => date('Y-m-d H:i:s', $logCutoff),
            'run_cutoff_str' => date('Y-m-d H:i:s', $runCutoff),
            'logs' => self::countLogs($logCutoff, $shopid, $allShops),
            'runs' => self::countRuns($runCutoff, $shopid, $allShops),
        ];
    }

    /**
     * 分批清理历史日志与终态运行记录
     *
     * @return array 清理结果；locked=true 表示已有清理任务在执行
     */
    public static function purge(int $logDays = 0, int $runDays = 0, int $shopid = 0, bool $allShops = false): array
    {
        $preview = self::preview($logDays, $runDays, $shopid, $allShops);
        // 所有清理共用一把锁：全局清理与单店清理并发时，避免互相删同一批数据
        $lockName = 'retention_global';
        $lock = CrontabLock::acquire($lockName, 0);
        if ($lock === false) {
            return array_merge($preview, [
                'locked' => true,
                'deleted_logs' => 0,
                'deleted_runs' => 0,
                'batches_logs' => 0,
                'batches_runs' => 0,
                'truncated' => false,
                'duration_ms' => 0,
            ]);
        }

        $start = microtime(true);
        try {
            $logResult = self::deleteBatches('crontab_log', $preview['log_cutoff'], $preview['shopid'], $allShops, false);
            $runResult = self::deleteBatches('crontab_run', $preview['run_cutoff'], $preview['shopid'], $allShops, true);
        } finally {
            if ($lock === true) {
                CrontabLock::release($lockName);
            }
        }

        return array_merge($preview, [
            'locked' => false,
            'deleted_logs' => $logResult['deleted'],
            'deleted_runs' => $runResult['deleted'],
            'batches_logs' => $logResult['batches'],
            'batches_runs' => $runResult['batches'],
            'truncated' => $logResult['truncated'] || $runResult['truncated'],
            'duration_ms' => (int)round((microtime(true) - $start) * 1000),
        ]);
    }

    protected static function normalizeDays(int $logDays, int $runDays): array
    {
        $logDays = $logDays > 0 ? max(self::MIN_DAYS, $logDays) : self::DEFAULT_LOG_DAYS;
        $runDays = $runDays > 0 ? max(self::MIN_DAYS, $runDays) : self::DEFAULT_RUN_DAYS;

        return [$logDays, $runDays];
    }

    protected static function countLogs(int $cutoff, int $shopid, bool $allShops): int
    {
        $query = Db::name('crontab_log')->where('create_time', '<', $cutoff);
        if (!$allShops) {
            $query->where('shopid', $shopid);
        }

        return (int)$query->count();
    }

    protected static function countRuns(int $cutoff, int $shopid, bool $allShops): int
    {
        $query = Db::name('crontab_run')
            ->where('create_time', '<', $cutoff)
            ->whereNotIn('status', [CrontabRun::STATUS_QUEUED, CrontabRun::STATUS_RUNNING]);
        if (!$allShops) {
            $query->where('shopid', $shopid);
        }

        return (int)$query->count();
    }

    /**
     * 按时间条件分批删除；每批最多 BATCH_SIZE 行，最多执行 MAX_BATCHES 批。
     */
    protected static function deleteBatches(
        string $tableName,
        int $cutoff,
        int $shopid,
        bool $allShops,
        bool $guardRunStatus
    ): array {
        $table = Db::name($tableName)->getTable();
        $deleted = 0;
        $batches = 0;
        $truncated = false;

        while ($batches < self::MAX_BATCHES) {
            $conditions = ['`create_time` < ?'];
            $params = [$cutoff];
            if (!$allShops) {
                $conditions[] = '`shopid` = ?';
                $params[] = $shopid;
            }
            if ($guardRunStatus) {
                $conditions[] = '`status` NOT IN (?, ?)';
                $params[] = CrontabRun::STATUS_QUEUED;
                $params[] = CrontabRun::STATUS_RUNNING;
            }

            $sql = 'DELETE FROM `' . $table . '` WHERE ' . implode(' AND ', $conditions)
                . ' LIMIT ' . self::BATCH_SIZE;
            $affected = (int)Db::execute($sql, $params);
            if ($affected <= 0) {
                break;
            }

            $deleted += $affected;
            $batches++;
            if ($affected < self::BATCH_SIZE) {
                break;
            }
            if ($batches >= self::MAX_BATCHES) {
                $truncated = true;
            }
        }

        return [
            'deleted' => $deleted,
            'batches' => $batches,
            'truncated' => $truncated,
        ];
    }
}
