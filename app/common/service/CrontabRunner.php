<?php

namespace app\common\service;

use think\facade\Db;
use think\facade\Log;
use app\common\model\Crontab as CrontabModel;
use app\common\model\CrontabLog;
use app\common\model\CrontabRun;
use app\common\model\CrontabDependency;
use app\common\service\CrontabAlert;

/**
 * 计划任务统一执行入口
 *
 * 调度器、URL 密钥入口、管理端手动执行三路共用：
 * 状态复核 → 类/模块校验 → 周期去重 → 依赖门禁 → 锁 → 运行记录 → handler → 终态。
 */
class CrontabRunner
{
    protected const CORE_MODULE_DIRS = ['common', 'admin', 'api', 'ucenter', 'index'];

    protected const SENSITIVE_KEY_PATTERN = '/(password|passwd|pwd|secret|token|access_token|refresh_token|api_key|apikey|authorization|cookie|session|private_key|id_card|bank_card|card_no)/i';

    protected static $moduleSetupMap = null;
    protected static $moduleSetupCacheAt = 0;

    public static function run(int $taskId, array $context = []): array
    {
        // 调度进程常驻：先探测数据库连接，避免任务踩在 MySQL 已断开的连接上（错误码 2006）
        DbKeepAlive::ensure();

        $now = time();
        $runNo = (string)($context['run_no'] ?? '');
        try {
            $row = CrontabModel::where('id', $taskId)
                ->field('id,shopid,execute,cycle,day,hour,minute,status')
                ->find();
        } catch (\Throwable $e) {
            Log::warning('[cron runner] 读取任务失败：' . $e->getMessage());
            return self::result(false, CrontabRun::STATUS_FAILED, $runNo, '任务读取失败');
        }
        if (!$row) {
            self::closeQueued($runNo, CrontabRun::STATUS_SKIPPED, '任务不存在');
            return self::result(false, CrontabRun::STATUS_SKIPPED, $runNo, '任务不存在');
        }
        $task = $row->toArray();
        $shopid = intval($task['shopid'] ?? 0);
        $execute = (string)($task['execute'] ?? '');

        // 执行时复核状态：调度器启动时注册的 Timer 无法随后台禁用而撤销
        if (intval($task['status'] ?? 0) !== 1) {
            self::closeQueued($runNo, CrontabRun::STATUS_SKIPPED, '任务未启用，已跳过');
            return self::result(false, CrontabRun::STATUS_SKIPPED, $runNo, '任务未启用，已跳过');
        }

        if (!self::isValidTaskClass($execute)) {
            $message = '任务执行类不合法或不存在: ' . mb_substr($execute, 0, 120);
            self::safeLog(['shopid' => $shopid, 'cid' => $taskId, 'description' => $message, 'status' => 0]);
            self::closeQueued($runNo, CrontabRun::STATUS_FAILED, $message);
            return self::result(false, CrontabRun::STATUS_FAILED, $runNo, $message);
        }
        if (!self::isModuleInstalled($execute)) {
            self::closeQueued($runNo, CrontabRun::STATUS_SKIPPED, '任务所属模块未安装，已跳过');
            return self::result(false, CrontabRun::STATUS_SKIPPED, $runNo, '任务所属模块未安装，已跳过');
        }

        $triggerType = (string)($context['trigger_type'] ?? 'schedule');
        $scheduledAt = intval($context['scheduled_at'] ?? $now);
        $cycleKey = (string)($context['cycle_key'] ?? CrontabSchedule::cycleKey($task, $scheduledAt));
        $attempt = max(1, intval($context['attempt'] ?? 1));
        $params = $context['params'] ?? [];

        if ($runNo !== '') {
            $claimed = null;
            try {
                $claimed = CrontabRun::claim($runNo);
            } catch (\Throwable $e) {
                Log::warning('[cron runner] 认领运行记录失败：run_no=' . $runNo . ' ' . $e->getMessage());
            }
            if ($claimed !== true) {
                if ($claimed === false) {
                    $existing = [];
                    try {
                        $existing = CrontabRun::getByRunNo($runNo) ?? [];
                    } catch (\Throwable $e) {
                        Log::warning('[cron runner] 读取运行记录失败：run_no=' . $runNo . ' ' . $e->getMessage());
                    }
                    return self::result(false, (int)($existing['status'] ?? CrontabRun::STATUS_QUEUED), $runNo, '运行记录已被处理或状态不正确');
                }

                // 认领异常时记录仍为 queued，不能继续执行，否则会被下一次轮询重复认领
                return self::result(false, CrontabRun::STATUS_QUEUED, $runNo, '运行记录认领失败，本轮不执行');
            }

            // 兼容历史队列记录：认领后用脱敏值覆盖入库参数，handler 仍使用原始参数
            self::safeRunUpdate($runNo, [
                'params' => self::encode(self::sanitizeParams($params)),
            ]);
        } else {
            $dup = null;
            try {
                $dup = CrontabRun::findDuplicate($taskId, $cycleKey, $triggerType, $attempt);
            } catch (\Throwable $e) {
                Log::warning('[cron runner] 周期去重查询失败：' . $e->getMessage());
            }
            if ($dup) {
                return self::result(false, (int)$dup['status'], (string)$dup['run_no'], '同周期任务已在执行');
            }
            $runNo = CrontabRun::makeRunNo();
            try {
                CrontabRun::add([
                    'run_no'        => $runNo,
                    'shopid'        => $shopid,
                    'cid'           => $taskId,
                    'execute'       => $execute,
                    'trigger_type'  => $triggerType,
                    'cycle_key'     => $cycleKey,
                    'attempt'       => $attempt,
                    'parent_run_id' => intval($context['parent_run_id'] ?? 0),
                    'status'        => CrontabRun::STATUS_RUNNING,
                    'scheduled_at'  => $scheduledAt,
                    'started_at'    => $now,
                    'params'        => self::encode(self::sanitizeParams($params)),
                    'operator_id'   => intval($context['operator_id'] ?? 0),
                    'operator_name' => (string)($context['operator_name'] ?? ''),
                    'reason'        => (string)($context['reason'] ?? ''),
                ]);
            } catch (\Throwable $e) {
                // 运行记录写入失败不得阻断任务执行
                Log::warning('[cron runner] 运行记录写入失败：run_no=' . $runNo . ' ' . $e->getMessage());
            }
        }

        $lockName = 'cron_' . $taskId . '_' . $shopid;
        $lock = CrontabLock::acquire($lockName, 0);

        try {
            if ($lock === false) {
                self::safeRunUpdate($runNo, [
                    'status'      => CrontabRun::STATUS_SKIPPED,
                    'finished_at' => time(),
                    'error_msg'   => '任务锁被占用，本轮跳过',
                ]);
                return self::result(false, CrontabRun::STATUS_SKIPPED, $runNo, '任务锁被占用，本轮跳过');
            }
            if ($lock === null) {
                Log::warning('[cron runner] 任务锁不可用，降级无锁执行：run_no=' . $runNo);
            }

            try {
                $gate = CrontabDependency::checkGate($shopid, $taskId, $now, $scheduledAt, $triggerType);
            } catch (\Throwable $e) {
                // 依赖门禁查询异常时放行执行，避免依赖表/库异常阻断全部任务
                Log::warning('[cron runner] 依赖门禁查询失败，降级放行：' . $e->getMessage());
                $gate = ['ok' => true, 'reason' => '', 'timed_out' => false];
            }
            if (!$gate['ok']) {
                $status = $gate['timed_out'] ? CrontabRun::STATUS_TIMEOUT : CrontabRun::STATUS_BLOCKED;
                self::safeRunUpdate($runNo, [
                    'status'      => $status,
                    'finished_at' => time(),
                    'error_msg'   => mb_substr($gate['reason'], 0, 500),
                ]);
                self::safeLog([
                    'shopid' => $shopid,
                    'cid' => $taskId,
                    'run_no' => $runNo,
                    'description' => $gate['reason'],
                    'status' => 0,
                ]);
                CrontabAlert::onFinish($taskId, $shopid, $runNo, false, $gate['reason'], [
                    'status_text' => $gate['timed_out'] ? '依赖超时' : '依赖阻断',
                ]);
                return self::result(false, $status, $runNo, $gate['reason']);
            }

            $error = '';
            $result = null;
            $start = microtime(true);
            // handler 内部写入的文本日志没有 run_no，靠这个上下文自动挂到当前运行记录
            CrontabLog::pushRunNo($runNo);
            try {
                $handler = new $execute();
                if (method_exists($handler, 'handleWithContext')) {
                    $result = $handler->handleWithContext($shopid, $taskId, $params);
                } else {
                    $result = $handler->handle($shopid, $taskId);
                }
            } catch (\Throwable $e) {
                $error = self::sanitizeText($e->getMessage(), 500);
            } finally {
                CrontabLog::popRunNo();
            }
            $duration = (int)round((microtime(true) - $start) * 1000);

            // 与现有 handler 约定一致：false=失败；null/无返回=成功；异常=失败
            $success = $error === '' && $result !== false;
            $status = $success ? CrontabRun::STATUS_SUCCESS : CrontabRun::STATUS_FAILED;
            self::safeRunUpdate($runNo, [
                'status'         => $status,
                'finished_at'    => time(),
                'duration_ms'    => $duration,
                'error_msg'      => $error,
                'result_summary' => self::encode($result),
            ]);

            if (!$success) {
                self::safeLog([
                    'shopid' => $shopid,
                    'cid' => $taskId,
                    'run_no' => $runNo,
                    'description' => '任务执行失败(run_no=' . $runNo . ')：' . ($error !== '' ? $error : 'handle 返回 false'),
                    'status' => 0,
                ]);
            }
            CrontabAlert::onFinish(
                $taskId,
                $shopid,
                $runNo,
                $success,
                $error,
                ['status_text' => $success ? '执行成功' : '执行失败']
            );

            return self::result($success, $status, $runNo, $success ? 'success' : ($error !== '' ? $error : 'handler 返回 false'), [
                'duration_ms' => $duration,
            ]);
        } finally {
            if ($lock === true) {
                try {
                    CrontabLock::release($lockName);
                } catch (\Throwable $e) {
                    Log::warning('[cron runner] 任务锁释放失败：' . $e->getMessage());
                }
            }
        }
    }

    protected static function isValidTaskClass(string $execute): bool
    {
        if (!preg_match('/^app\\\\[a-zA-Z0-9_]+\\\\crontab\\\\[A-Za-z0-9_]+$/', $execute)) {
            return false;
        }

        return class_exists($execute);
    }

    protected static function isModuleInstalled(string $execute): bool
    {
        if (!preg_match('/^app\\\\([a-zA-Z0-9_]+)\\\\crontab\\\\/', $execute, $match)) {
            return false;
        }
        $name = $match[1];
        if (in_array($name, self::CORE_MODULE_DIRS, true)) {
            return true;
        }
        try {
            $map = self::moduleMap();
        } catch (\Throwable $e) {
            return true;
        }

        return isset($map[$name]) && $map[$name] === true;
    }

    protected static function moduleMap(): array
    {
        $now = time();
        if (self::$moduleSetupMap !== null && $now - self::$moduleSetupCacheAt < 60) {
            return self::$moduleSetupMap;
        }
        $map = [];
        $rows = Db::name('module')->field('name,is_setup')->select()->toArray();
        foreach ($rows as $row) {
            $map[(string)$row['name']] = intval($row['is_setup']) === 1;
        }
        self::$moduleSetupMap = $map;
        self::$moduleSetupCacheAt = $now;

        return $map;
    }

    /**
     * 供管理端在 queued 记录入库前调用，避免凭证在队列阶段明文落库
     */
    public static function sanitizeForStorage($value)
    {
        return self::sanitizeParams($value);
    }

    /**
     * 参数入库前脱敏：凭证类键值统一替换为 ***，并限制嵌套深度与字符串长度
     */
    protected static function sanitizeParams($value, int $depth = 0)
    {
        if ($depth > 5) {
            return '***';
        }
        if (is_object($value)) {
            $value = (array)$value;
        }
        if (is_array($value)) {
            $result = [];
            foreach ($value as $key => $item) {
                if (is_string($key) && preg_match(self::SENSITIVE_KEY_PATTERN, $key)) {
                    $result[$key] = '***';
                    continue;
                }
                $result[$key] = self::sanitizeParams($item, $depth + 1);
            }

            return $result;
        }
        if (is_string($value)) {
            return self::sanitizeText($value, 2000);
        }

        return $value;
    }

    /**
     * 文本脱敏：覆盖 key=value、JSON、Bearer Token 等常见凭证写法
     */
    protected static function sanitizeText(string $text, int $max = 500): string
    {
        $text = preg_replace(
            '/((?:"?)(?:password|passwd|pwd|secret|token|access_token|refresh_token|api_key|apikey|authorization|cookie|session)(?:"?)\s*[=:]\s*)(?:Bearer\s+)?("[^"]*"|\'[^\']*\'|[^\s,;}&]+)/i',
            '$1***',
            $text
        );
        $text = preg_replace('/(Bearer\s+)[A-Za-z0-9._\-]+/i', '$1***', (string)$text);

        return mb_substr((string)$text, 0, $max);
    }

    protected static function encode($value): string
    {
        if ($value === null || $value === '' || $value === []) {
            return '';
        }
        if (is_scalar($value)) {
            return mb_substr((string)$value, 0, 2000);
        }
        $json = json_encode($value, JSON_UNESCAPED_UNICODE);

        return $json === false ? '' : mb_substr($json, 0, 2000);
    }

    /**
     * 运行记录写入失败只记 warning，不得阻断任务执行
     */
    protected static function safeRunUpdate(string $runNo, array $data): void
    {
        if ($runNo === '') {
            return;
        }
        if (isset($data['error_msg'])) {
            $data['error_msg'] = self::sanitizeText((string)$data['error_msg'], 500);
        }
        if (isset($data['result_summary'])) {
            $data['result_summary'] = self::sanitizeText((string)$data['result_summary'], 2000);
        }
        try {
            CrontabRun::updateByRunNo($runNo, $data, [CrontabRun::STATUS_QUEUED, CrontabRun::STATUS_RUNNING]);
        } catch (\Throwable $e) {
            Log::warning('[cron runner] 运行记录更新失败：run_no=' . $runNo . ' ' . $e->getMessage());
        }
    }

    protected static function safeLog(array $data): void
    {
        if (isset($data['description'])) {
            $data['description'] = self::sanitizeText((string)$data['description'], 1000);
        }
        try {
            CrontabLog::addLog($data);
        } catch (\Throwable $e) {
            Log::warning('[cron runner] 运行日志写入失败：' . $e->getMessage());
        }
    }

    /**
     * 已排队的运行记录在进入执行前被判不可执行时，必须落终态，避免永远停在 queued
     */
    protected static function closeQueued(string $runNo, int $status, string $message): void
    {
        if ($runNo === '') {
            return;
        }
        try {
            if (!CrontabRun::claim($runNo)) {
                return;
            }
            CrontabRun::updateByRunNo($runNo, [
                'status'      => $status,
                'finished_at' => time(),
                'error_msg'   => mb_substr($message, 0, 500),
            ], [CrontabRun::STATUS_RUNNING]);
        } catch (\Throwable $e) {
            Log::warning('[cron runner] 排队记录收口失败：run_no=' . $runNo . ' ' . $e->getMessage());
        }
    }

    protected static function result(bool $success, int $status, string $runNo, string $message, array $extra = []): array
    {
        return array_merge([
            'success' => $success,
            'status'  => $status,
            'run_no'  => $runNo,
            'message' => $message,
        ], $extra);
    }
}
