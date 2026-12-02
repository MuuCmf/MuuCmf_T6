<?php

namespace app\common\service;

use think\facade\Log;
use app\common\model\Crontab as CrontabModel;
use app\common\model\CrontabAlertRule;
use app\common\model\CrontabRun;
use app\common\service\message\MessageCenter;

/**
 * 定时任务告警
 *
 * 规则优先级：任务级 > 店铺级 > 全局；冷却与连续失败次数落在 alert_rule 表。
 * 告警全部 try/catch，失败只记日志，绝不影响任务执行。
 */
class CrontabAlert
{
    protected const CODE = 'system.crontab_alert';

    public static function onFinish(
        int $cid,
        int $shopid,
        string $runNo,
        bool $success,
        string $error,
        array $context = []
    ): void {
        try {
            $statusText = (string)($context['status_text'] ?? '执行失败');
            self::handleAlert(
                $cid,
                $shopid,
                $runNo,
                $success,
                $statusText,
                $success ? '定时任务恢复通知' : '定时任务失败告警',
                $error
            );
        } catch (\Throwable $e) {
            Log::warning('[cron alert] 执行结果告警异常：' . $e->getMessage());
        }
    }

    /**
     * 看门狗巡检告警入口
     *
     * 仅由可选的 CrontabWatchdog 调用；当前部署未启用看门狗，
     * 因此不会产生心跳超时、运行超时和漏跑这三类告警。
     */
    public static function onWatchdog(int $shopid, int $cid, string $title, string $error): void
    {
        try {
            self::handleAlert($cid, $shopid, '', false, '巡检异常', $title, $error);
        } catch (\Throwable $e) {
            Log::warning('[cron alert] 看门狗告警异常：' . $e->getMessage());
        }
    }

    protected static function handleAlert(
        int $cid,
        int $shopid,
        string $runNo,
        bool $success,
        string $statusText,
        string $title,
        string $error
    ): void {
        $rules = CrontabAlertRule::forTask($shopid, $cid);
        if (!$rules) {
            return;
        }
        $rule = self::pickRule($rules);
        $ruleId = (int)($rule['id'] ?? 0);
        if ($ruleId <= 0) {
            return;
        }

        $vars = [
            'title'      => $title,
            'task_title' => self::taskTitle($cid),
            'task_id'    => $cid,
            'run_no'     => $runNo !== '' ? $runNo : '-',
            'status_text'=> $statusText,
            'error_msg'  => mb_substr($error !== '' ? $error : $statusText, 0, 300),
            'time'       => date('Y-m-d H:i:s'),
        ];

        if ($success) {
            $lastAlert = (int)($rule['last_alert_at'] ?? 0);
            $lastRecover = (int)($rule['last_recover_at'] ?? 0);
            // 只有“上次告警后还没发过恢复通知”时才发一次，避免每次成功都重复通知
            if ($lastAlert > 0 && $lastRecover <= $lastAlert) {
                self::send($rule, $shopid, $cid, $runNo, 'recover', $vars);
            }
            CrontabAlertRule::markRecover($ruleId);
            return;
        }

        CrontabAlertRule::bumpFailure($ruleId);
        $consecutive = (int)($rule['consecutive_failures'] ?? 0) + 1;
        $threshold = max(1, intval($rule['threshold'] ?? 1));
        $windowMinutes = max(1, intval($rule['window_minutes'] ?? 30));

        if ($cid > 0) {
            // 任务级告警按窗口内失败次数判断，避免很久以前的失败一直累计触发
            try {
                $windowStart = time() - $windowMinutes * 60;
                $failures = (int)CrontabRun::where('cid', $cid)
                    ->where('shopid', $shopid)
                    ->whereIn('status', [CrontabRun::STATUS_FAILED, CrontabRun::STATUS_BLOCKED, CrontabRun::STATUS_TIMEOUT])
                    ->where('started_at', '>=', $windowStart)
                    ->count();
            } catch (\Throwable $e) {
                $failures = $consecutive;
            }
        } else {
            // 调度器级巡检没有任务运行记录，沿用连续失败计数
            $failures = $consecutive;
        }
        if ($failures < $threshold) {
            return;
        }
        $lastAlert = (int)($rule['last_alert_at'] ?? 0);
        $cooldown = max(1, intval($rule['cooldown_minutes'] ?? 30)) * 60;
        if ($lastAlert > 0 && time() - $lastAlert < $cooldown) {
            return;
        }

        self::send($rule, $shopid, $cid, $runNo, 'fail', $vars);
        CrontabAlertRule::markAlert($ruleId);
    }

    protected static function pickRule(array $rules): array
    {
        $priority = ['task' => 3, 'shop' => 2, 'global' => 1];
        usort($rules, function ($a, $b) use ($priority) {
            $pa = $priority[(string)($a['scope'] ?? 'global')] ?? 0;
            $pb = $priority[(string)($b['scope'] ?? 'global')] ?? 0;
            return $pb <=> $pa;
        });

        return $rules[0] ?? [];
    }

    protected static function taskTitle(int $cid): string
    {
        if ($cid <= 0) {
            return '定时任务调度器';
        }
        $row = CrontabModel::where('id', $cid)->field('title')->find();

        return $row ? (string)$row['title'] : ('任务 #' . $cid);
    }

    protected static function send(array $rule, int $shopid, int $cid, string $runNo, string $type, array $vars): void
    {
        $channels = self::channels($rule);
        $known = array_values(array_intersect($channels, ['inbox', 'sms', 'email', 'wechat']));
        if (empty($known)) {
            $known = ['inbox'];
        }
        $bizKey = mb_substr('cron_' . $cid . '_' . $type . '_' . ($runNo !== '' ? $runNo : time()) . '_' . time(), 0, 64);

        MessageCenter::send(self::CODE, self::targets($rule), $vars, [
            'shopid'  => $shopid,
            'channels'=> $known,
            'biz_key' => $bizKey,
            'remark'  => '定时任务告警',
        ]);
    }

    protected static function targets(array $rule): array
    {
        $raw = $rule['receivers'] ?? '';
        $decoded = is_array($raw) ? $raw : json_decode((string)$raw, true);
        if (is_array($decoded) && !empty($decoded['type']) && in_array($decoded['type'], ['uids', 'groups'], true)) {
            return $decoded;
        }

        // 交给模板默认接收人（系统模板默认 uid=1）
        return ['type' => 'template', 'value' => []];
    }

    protected static function channels(array $rule): array
    {
        $raw = $rule['channels'] ?? '';
        $decoded = is_array($raw) ? $raw : json_decode((string)$raw, true);
        if (!is_array($decoded)) {
            $decoded = array_filter(array_map('trim', explode(',', (string)$raw)));
        }
        $channels = array_values(array_filter(array_diff($decoded, ['webhook'])));

        return $channels ?: ['inbox'];
    }
}
