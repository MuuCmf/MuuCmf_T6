<?php

namespace app\common\model;

/**
 * 计划任务调度器心跳
 */
class CrontabWorker extends Base
{
    protected $autoWriteTimestamp = true;

    public static function heartbeat(string $workerId, int $pid, string $host, int $loadedTasks, string $configVersion): void
    {
        $now = time();
        $data = [
            'worker_id'         => mb_substr($workerId, 0, 100),
            'pid'               => $pid,
            'host'              => mb_substr($host, 0, 100),
            'last_heartbeat_at' => $now,
            'loaded_tasks'      => $loadedTasks,
            'config_version'    => mb_substr($configVersion, 0, 64),
            'status'            => 1,
            'update_time'       => $now,
        ];
        $model = new self();
        $row = $model->where('worker_id', $data['worker_id'])->find();
        if ($row) {
            $model->where('id', $row['id'])->update($data);
            return;
        }
        $model->save($data);
    }

    public static function active(): array
    {
        $rows = (new self())->where('status', 1)->select();

        return $rows ? $rows->toArray() : [];
    }

    public static function stale(int $seconds): array
    {
        $seconds = max(60, $seconds);
        $rows = (new self())->where('status', 1)
            ->where('last_heartbeat_at', '<', time() - $seconds)
            ->select();

        return $rows ? $rows->toArray() : [];
    }

    public static function markStale(int $id): void
    {
        if ($id <= 0) {
            return;
        }
        (new self())->where('id', $id)->update([
            'status'      => 0,
            'update_time' => time(),
        ]);
    }
}
