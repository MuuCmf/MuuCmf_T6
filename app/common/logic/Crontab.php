<?php

namespace app\common\logic;

use think\facade\Db;
use app\common\service\CrontabSchedule;

class Crontab extends Base
{
    protected $cycle = [
        'hour' => '每小时',
        'day' => '每天',
        'week' => '每星期',
        'month' => '每月',
        'minute-n' => 'N分钟',
        'hour-n' => 'N小时',
        'day-n' => 'N天',
    ];

    function formatData($data)
    {
        $data = $this->setTimeAttr($data);
        $data = $this->setCycleAttr($data);
        $data = $this->setStatusAttr($data);
        return $data;
    }

    function setCycleAttr($data)
    {
        switch ($data['cycle']) {
            case 'minute-n':
                $data['cycle_str'] = "每{$data['minute']}分钟";
                break;
            case 'hour':
                $data['cycle_str'] = "每小时{$data['minute']}分钟";
                break;
            case 'day':
                $data['cycle_str'] = "每天{$data['hour']}时{$data['minute']}分";
                break;
            case 'week':
                $week = intval($data['day']) === 7 ? '日' : (string)intval($data['day']);
                $data['cycle_str'] = "每周{$week}{$data['hour']}时{$data['minute']}分";
                break;
            case 'hour-n':
                $data['cycle_str'] = "每{$data['hour']}小时{$data['minute']}分";
                break;
            case 'month':
                $data['cycle_str'] = "每月{$data['day']}日{$data['hour']}时{$data['minute']}分";
                break;
            case 'day-n':
                $data['cycle_str'] = "每{$data['day']}天{$data['hour']}时{$data['minute']}分";
                break;
        }
        return $data;
    }

    /**
     * 批量附加任务运行摘要（最近执行、耗时、今日成功率、下次执行）
     */
    public function attachRunStats(array $list): array
    {
        if (!$list) {
            return $list;
        }
        $ids = array_values(array_filter(array_map('intval', array_column($list, 'id'))));
        if (!$ids) {
            return $list;
        }

        $since = (int)strtotime(date('Y-m-d 00:00:00'));
        // 今日统计：成功率只使用当天样本，避免历史运行混入
        $todayRows = Db::name('crontab_run')
            ->whereIn('cid', $ids)
            ->where('create_time', '>=', $since)
            ->field('cid,status')
            ->select()
            ->toArray();

        $stat = [];
        foreach ($todayRows as $row) {
            $cid = (int)($row['cid'] ?? 0);
            if (!isset($stat[$cid])) {
                $stat[$cid] = ['total' => 0, 'success' => 0, 'failed' => 0];
            }
            $stat[$cid]['total']++;
            $status = intval($row['status'] ?? -1);
            if ($status === 2) {
                $stat[$cid]['success']++;
            } elseif ($status === 3 || $status === 6) {
                $stat[$cid]['failed']++;
            }
        }

        // 最近一条运行记录：不限当天，保证凌晨后“最近执行”仍然可见
        $latestIds = [];
        $latestGroups = Db::name('crontab_run')
            ->whereIn('cid', $ids)
            ->field('cid, MAX(id) AS max_id')
            ->group('cid')
            ->select()
            ->toArray();
        foreach ($latestGroups as $group) {
            $latestIds[(int)($group['cid'] ?? 0)] = (int)($group['max_id'] ?? 0);
        }
        $latestMap = [];
        if ($latestIds) {
            $latestRows = Db::name('crontab_run')
                ->whereIn('id', array_values($latestIds))
                ->field('id,cid,status,started_at,create_time,duration_ms')
                ->select()
                ->toArray();
            foreach ($latestRows as $row) {
                $latestMap[(int)($row['cid'] ?? 0)] = $row;
            }
        }

        foreach ($list as &$item) {
            $cid = (int)($item['id'] ?? 0);
            $s = $stat[$cid] ?? ['total' => 0, 'success' => 0, 'failed' => 0];
            $last = $latestMap[$cid] ?? null;
            $lastAt = 0;
            if ($last) {
                $startedAt = (int)($last['started_at'] ?? 0);
                $lastAt = $startedAt > 0 ? $startedAt : (int)($last['create_time'] ?? 0);
            }
            $item['last_run_status'] = $last ? intval($last['status']) : -1;
            $item['last_run_at'] = $lastAt;
            $item['last_run_at_str'] = $lastAt > 0 ? date('Y-m-d H:i:s', $lastAt) : '';
            $item['last_duration_ms'] = $last ? intval($last['duration_ms'] ?? 0) : 0;
            // 与概览口径一致，分母只取已成功的终态样本，排队/运行中不计入
            $terminal = $s['success'] + $s['failed'];
            $item['success_rate_24h'] = $terminal > 0
                ? (int)round($s['success'] * 100 / $terminal)
                : null;
            $item['next_run_at'] = CrontabSchedule::nextRunAt($item, $lastAt);
            $item['next_run_at_str'] = date('Y-m-d H:i:s', $item['next_run_at']);
        }
        unset($item);

        return $list;
    }
}
