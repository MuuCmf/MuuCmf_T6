<?php

namespace app\common\command;

use think\console\Command;
use think\console\Input;
use think\console\Output;
use app\common\model\Crontab as CrontabModel;
use app\common\model\CrontabLog;
use app\common\model\CrontabRun;
use app\common\model\CrontabWorker;
use app\common\service\CrontabSchedule;
use app\common\service\CrontabAlert;

/**
 * 定时任务看门狗
 *
 * 由系统 crontab 每分钟调用一次；心跳只由 worker 写，判定放在独立进程，
 * 避免任务卡死导致同一 worker 内的检测逻辑一起停摆。
 */
class CrontabWatchdog extends Command
{
    protected const HEARTBEAT_TIMEOUT = 180;
    protected const RUN_TIMEOUT = 3600;

    protected function configure()
    {
        $this->setName('crontab:watchdog')
            ->setDescription('检查定时任务调度器心跳、超时运行记录与漏跑任务');
    }

    protected function execute(Input $input, Output $output)
    {
        $now = time();
        $stale = CrontabWorker::stale(self::HEARTBEAT_TIMEOUT);
        foreach ($stale as $worker) {
            CrontabWorker::markStale((int)($worker['id'] ?? 0));
            $detail = '调度器心跳超时：' . ($worker['worker_id'] ?? 'unknown')
                . '，最后心跳 ' . date('Y-m-d H:i:s', (int)($worker['last_heartbeat_at'] ?? 0));
            CrontabLog::addLog([
                'shopid' => 0,
                'cid' => 0,
                'description' => $detail,
                'status' => 0,
            ]);
            CrontabAlert::onWatchdog(0, 0, '调度器心跳超时', $detail);
        }

        $timeouts = CrontabRun::where('status', CrontabRun::STATUS_RUNNING)
            ->where('started_at', '<', $now - self::RUN_TIMEOUT)
            ->select();
        foreach ($timeouts as $run) {
            $started = (int)($run['started_at'] ?? $now);
            CrontabRun::updateByRunNo((string)($run['run_no'] ?? ''), [
                'status'      => CrontabRun::STATUS_TIMEOUT,
                'finished_at' => $now,
                'duration_ms' => ($now - $started) * 1000,
                'error_msg'   => '运行超时，已由看门狗标记',
            ]);
            CrontabAlert::onWatchdog(
                intval($run['shopid'] ?? 0),
                intval($run['cid'] ?? 0),
                '任务运行超时',
                '运行记录 ' . ($run['run_no'] ?? '') . ' 超过 ' . self::RUN_TIMEOUT . ' 秒仍未结束'
            );
        }

        $missed = 0;
        $tasks = CrontabModel::where('status', 1)
            ->field('id,shopid,execute,cycle,day,hour,minute')
            ->select();
        foreach ($tasks as $task) {
            $data = $task->toArray();
            $latest = CrontabRun::where('cid', (int)$data['id'])->order('id', 'desc')->find();
            if (!$latest || (int)($latest['status'] ?? 0) === CrontabRun::STATUS_RUNNING) {
                continue;
            }
            $lastAt = (int)($latest['started_at'] ?? $latest['create_time'] ?? 0);
            if ($lastAt <= 0) {
                continue;
            }
            $cycle = (string)($data['cycle'] ?? '');
            $interval = CrontabSchedule::intervalSeconds($data);

            // 间隔类按「上次运行 + 间隔」算应跑时间；cron 类取最近一个计划排期点，
            // 不能用 nextRunAt（它永远返回未来时间，会导致漏跑永远判不出来）。
            if (in_array($cycle, ['minute-n', 'hour-n', 'day-n'], true)) {
                $expected = $lastAt + $interval;
                $tolerance = max(300, min(3600, intdiv($interval, 10)));
            } else {
                $expected = CrontabSchedule::slotAt($data, $now);
                $tolerance = 300;
                if ($expected <= $lastAt) {
                    continue;
                }
            }

            if ($now <= $expected + $tolerance) {
                continue;
            }

            $cycleWindow = [
                'hour' => 3600,
                'day' => 86400,
                'week' => 604800,
                'month' => 2592000,
            ][$cycle] ?? $interval;
            $dedupe = max(3600, min(86400, (int)$cycleWindow));
            $recent = CrontabLog::where('cid', (int)$data['id'])
                ->where('description', 'like', '任务可能被漏跑%')
                ->where('create_time', '>', $now - $dedupe)
                ->find();
            if ($recent) {
                continue;
            }

            $detail = '任务可能被漏跑：应于 ' . date('Y-m-d H:i:s', $expected) . ' 执行'
                . '，最近一次运行 ' . date('Y-m-d H:i:s', $lastAt)
                . '，已超过宽限 ' . $tolerance . ' 秒';
            CrontabLog::addLog([
                'shopid' => (int)($data['shopid'] ?? 0),
                'cid' => (int)$data['id'],
                'description' => $detail,
                'status' => 0,
            ]);
            CrontabAlert::onWatchdog(
                intval($data['shopid'] ?? 0),
                intval($data['id']),
                '任务疑似漏跑',
                $detail
            );
            $missed++;
        }

        $output->writeln(sprintf(
            '[%s] 心跳超时 %d，运行超时 %d，疑似漏跑 %d',
            date('Y-m-d H:i:s', $now),
            count($stale),
            count($timeouts),
            $missed
        ));
    }
}
