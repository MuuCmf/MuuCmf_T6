<?php

namespace app\common\model;

/**
 * 计划任务运行记录
 */
class CrontabRun extends Base
{
    public const STATUS_QUEUED = 0;
    public const STATUS_RUNNING = 1;
    public const STATUS_SUCCESS = 2;
    public const STATUS_FAILED = 3;
    public const STATUS_BLOCKED = 4;
    public const STATUS_SKIPPED = 5;
    public const STATUS_TIMEOUT = 6;

    protected $autoWriteTimestamp = true;

    public static function makeRunNo(): string
    {
        return sprintf(
            '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
            mt_rand(0, 0xffff), mt_rand(0, 0xffff),
            mt_rand(0, 0xffff), mt_rand(0, 0x0fff) | 0x4000,
            mt_rand(0, 0x3fff) | 0x8000, mt_rand(0, 0xffff),
            mt_rand(0, 0xffff), mt_rand(0, 0xffff)
        );
    }

    public static function add(array $data): int
    {
        $data = self::normalize($data);
        if (empty($data['run_no'])) {
            $data['run_no'] = self::makeRunNo();
        }
        $id = (new self())->edit($data);

        return $id ? (int)$id : 0;
    }

    public static function findDuplicate(int $cid, string $cycleKey, string $triggerType, int $attempt): ?array
    {
        $row = (new self())
            ->where('cid', $cid)
            ->where('cycle_key', $cycleKey)
            ->where('trigger_type', $triggerType)
            ->where('attempt', $attempt)
            ->where('status', 'in', [self::STATUS_QUEUED, self::STATUS_RUNNING])
            ->order('id', 'desc')
            ->find();

        return $row ? $row->toArray() : null;
    }

    public static function claim(string $runNo): bool
    {
        if ($runNo === '') {
            return false;
        }
        $row = (new self())->where('run_no', $runNo)->find();
        if (!$row || (int)$row['status'] !== self::STATUS_QUEUED) {
            return false;
        }

        $affected = (new self())->where('id', $row['id'])
            ->where('status', self::STATUS_QUEUED)
            ->update([
                'status'     => self::STATUS_RUNNING,
                'started_at' => time(),
                'update_time'=> time(),
            ]);

        // 只有真正把 queued 改成 running 才算认领成功，避免 0 行受影响时并发重复执行
        return (int)$affected === 1;
    }

    public static function updateByRunNo(string $runNo, array $data, ?array $onlyStatuses = null): bool
    {
        if ($runNo === '') {
            return false;
        }
        $data = self::normalize($data);
        unset($data['run_no']);
        $data['update_time'] = time();

        $query = (new self())->where('run_no', $runNo);
        if ($onlyStatuses !== null) {
            $query->whereIn('status', $onlyStatuses);
        }

        return false !== $query->update($data);
    }

    public static function getByRunNo(string $runNo): ?array
    {
        if ($runNo === '') {
            return null;
        }
        $row = (new self())->where('run_no', $runNo)->find();

        return $row ? $row->toArray() : null;
    }

    public static function latestSuccess(int $cid, int $shopid, int $since = 0): ?array
    {
        $query = (new self())->where('cid', $cid)->where('status', self::STATUS_SUCCESS);
        if ($shopid > 0) {
            $query = $query->where('shopid', $shopid);
        }
        if ($since > 0) {
            $query = $query->where('finished_at', '>=', $since);
        }
        $row = $query->order('id', 'desc')->find();

        return $row ? $row->toArray() : null;
    }

    public static function rotateLogs($days = 180): int
    {
        $days = max(1, (int)$days);

        return (new self())->where('create_time', '<', time() - ($days * 86400))->delete();
    }

    protected static function normalize(array $data): array
    {
        $fields = [
            'run_no', 'shopid', 'cid', 'execute', 'trigger_type', 'cycle_key', 'attempt',
            'parent_run_id', 'status', 'scheduled_at', 'started_at', 'finished_at', 'duration_ms',
            'error_msg', 'result_summary', 'params', 'operator_id', 'operator_name', 'reason',
        ];
        $result = [];
        foreach ($fields as $field) {
            if (!array_key_exists($field, $data)) {
                continue;
            }
            $value = $data[$field];
            if (in_array($field, ['error_msg', 'result_summary', 'params'], true)) {
                $value = $value === null ? '' : mb_substr((string)$value, 0, 2000);
            } elseif (is_string($value)) {
                $value = mb_substr($value, 0, 255);
            }
            $result[$field] = $value;
        }

        return $result;
    }
}
