<?php

namespace app\common\crontab;

use app\common\model\CrontabLog;
use app\common\service\CrontabRetention;

/**
 * @title 计划任务历史数据清理
 * @description 按保留期清理执行日志和终态运行记录，避免任务频繁执行导致数据积压。
 *              日志默认保留 30 天，运行记录默认保留 180 天；queued/running 不会被删除。
 *
 * @package app\common\crontab
 */
class Retention
{
    /**
     * 业务处理
     *
     * @param int $shopid 任务行店铺 ID；0 表示平台级任务，清理全部店铺
     * @param int $task_id 计划任务 ID
     * @return bool
     */
    public function handle(int $shopid, int $task_id)
    {
        try {
            $result = CrontabRetention::purge(
                CrontabRetention::DEFAULT_LOG_DAYS,
                CrontabRetention::DEFAULT_RUN_DAYS,
                max(0, $shopid),
                $shopid === 0
            );
        } catch (\Throwable $e) {
            CrontabLog::addLog([
                'shopid' => max(0, $shopid),
                'cid' => $task_id,
                'description' => '历史数据清理失败：' . mb_substr($e->getMessage(), 0, 200),
                'status' => 0,
            ]);

            return false;
        }

        // 已有清理任务在执行时直接跳过，不视为失败
        if (!empty($result['locked'])) {
            return true;
        }

        $deleted = intval($result['deleted_logs']) + intval($result['deleted_runs']);
        if ($deleted <= 0) {
            return true;
        }

        $description = sprintf(
            '清理完成：日志 %d 条，运行记录 %d 条%s',
            intval($result['deleted_logs']),
            intval($result['deleted_runs']),
            !empty($result['truncated']) ? '（达到单次批次上限，剩余数据下次继续）' : ''
        );
        CrontabLog::addLog([
            'shopid' => max(0, $shopid),
            'cid' => $task_id,
            'description' => $description,
            'status' => 1,
        ]);

        return true;
    }
}
