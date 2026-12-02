<?php

namespace app\common\model;

use think\facade\Db;

/**
 * 计划任务依赖关系
 */
class CrontabDependency extends Base
{
    protected $autoWriteTimestamp = true;

    public static function edges(int $shopid, int $cid): array
    {
        $rows = (new self())
            ->where('shopid', $shopid)
            ->where('cid', $cid)
            ->where('enabled', 1)
            ->select();

        return $rows ? $rows->toArray() : [];
    }

    public static function allEdges(int $shopid, int $cid): array
    {
        $rows = (new self())
            ->where('shopid', $shopid)
            ->where('cid', $cid)
            ->order('id', 'asc')
            ->select();

        return $rows ? $rows->toArray() : [];
    }

    public static function wouldCycle(int $shopid, int $cid, int $upstream): bool
    {
        if ($cid <= 0 || $upstream <= 0) {
            return false;
        }
        if ($cid === $upstream) {
            return true;
        }

        // 沿上游所有分支做 DFS，不能只看第一条边，否则多上游时环检测会漏
        $visited = [];
        $stack = [$upstream];
        while ($stack) {
            $current = (int)array_pop($stack);
            if ($current <= 0 || isset($visited[$current])) {
                continue;
            }
            if ($current === $cid) {
                return true;
            }
            $visited[$current] = true;
            if (count($visited) > 500) {
                // 防御异常大的依赖图，避免无限遍历
                return true;
            }
            foreach (self::edges($shopid, $current) as $edge) {
                $next = intval($edge['depends_on_cid']);
                if ($next === $cid) {
                    return true;
                }
                if ($next > 0 && !isset($visited[$next])) {
                    $stack[] = $next;
                }
            }
        }

        return false;
    }

    public static function saveEdges(int $shopid, int $cid, array $edges): bool
    {
        // 同一任务的多个上游共用一种满足条件，避免混合模式语义不清
        $mode = 'all_success';
        foreach ($edges as $edge) {
            if (in_array($edge['mode'] ?? '', ['all_success', 'any_success', 'always'], true)) {
                $mode = $edge['mode'];
                break;
            }
        }

        Db::transaction(function () use ($shopid, $cid, $edges, $mode) {
            (new self())->where('shopid', $shopid)->where('cid', $cid)->delete();
            foreach ($edges as $edge) {
                $upstream = intval($edge['depends_on_cid'] ?? 0);
                if ($upstream <= 0) {
                    continue;
                }
                $data = [
                    'shopid'          => $shopid,
                    'cid'             => $cid,
                    'depends_on_cid'  => $upstream,
                    'mode'            => $mode,
                    'max_wait_minutes'=> max(1, intval($edge['max_wait_minutes'] ?? 60)),
                    'enabled'         => intval($edge['enabled'] ?? 1) === 1 ? 1 : 0,
                    'create_time'     => time(),
                    'update_time'     => time(),
                ];
                if (!(new self())->edit($data)) {
                    throw new \RuntimeException('写入依赖记录失败：上游任务 #' . $upstream);
                }
            }
        });

        return true;
    }

    public static function checkGate(int $shopid, int $cid, int $at, int $scheduledAt = 0, string $triggerType = 'schedule'): array
    {
        $edges = self::edges($shopid, $cid);
        if (!$edges) {
            return ['ok' => true, 'reason' => '', 'timed_out' => false];
        }

        $maxWait = 60;
        foreach ($edges as $edge) {
            $maxWait = max($maxWait, max(1, intval($edge['max_wait_minutes'])) * 60);
        }

        $waitingSince = $scheduledAt > 0 ? $scheduledAt : $at;
        // 定时触发没有“排队等待”过程：用最近一个仍在等待窗口内的 blocked 记录作为等待起点，
        // 这样连续多轮被阻断时才能正确升级为 timeout，而不是每轮都只记 blocked。
        if ($triggerType === 'schedule') {
            try {
                $earliest = CrontabRun::where('cid', $cid)
                    ->where('status', CrontabRun::STATUS_BLOCKED)
                    ->where('create_time', '>=', $at - $maxWait)
                    ->order('id', 'asc')
                    ->value('create_time');
                if ($earliest) {
                    $waitingSince = (int)$earliest;
                }
            } catch (\Throwable $e) {
                // 查询失败按当前排期时间计算，不影响门禁结果
            }
        }

        $found = 0;
        $total = count($edges);
        $reasons = [];
        $timedOut = false;
        foreach ($edges as $edge) {
            $upstream = intval($edge['depends_on_cid']);
            $wait = max(1, intval($edge['max_wait_minutes'])) * 60;
            $run = CrontabRun::latestSuccess($upstream, $shopid, $at - $wait);
            if ($run) {
                $found++;
                continue;
            }
            $reasons[] = '上游任务 ' . $upstream . ' 在 ' . intval($edge['max_wait_minutes']) . ' 分钟内无成功记录';
            if ($at - $waitingSince >= $wait) {
                $timedOut = true;
            }
        }

        $mode = (string)$edges[0]['mode'];
        $ok = $mode === 'always' || ($mode === 'any_success' ? $found > 0 : $found === $total);

        return [
            'ok' => $ok,
            'reason' => $ok ? '' : implode('；', $reasons),
            'timed_out' => !$ok && $timedOut,
        ];
    }
}
