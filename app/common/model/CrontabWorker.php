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

    /**
     * 读取标记为活跃的 worker
     *
     * 未部署看门狗时，失联 worker 不会被 markStale，status 仍为 1；
     * 管理端通过心跳时间判断 worker_alive，因此不影响页面存活状态判断。
     */
    public static function active(): array
    {
        $rows = (new self())->where('status', 1)->select();

        return $rows ? $rows->toArray() : [];
    }

    /**
     * 查询心跳超时的 worker
     *
     * 仅供可选的 CrontabWatchdog 调用；当前未部署看门狗时不会执行到这里。
     */
    public static function stale(int $seconds): array
    {
        $seconds = max(60, $seconds);
        $rows = (new self())->where('status', 1)
            ->where('last_heartbeat_at', '<', time() - $seconds)
            ->select();

        return $rows ? $rows->toArray() : [];
    }

    /**
     * 标记 worker 失联
     *
     * 仅供可选的 CrontabWatchdog 调用；未部署时旧 worker 的 status 会保持为 1。
     */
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
