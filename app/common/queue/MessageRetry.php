<?php

namespace app\common\queue;

use think\queue\Job;
use app\common\service\Lock;
use app\common\service\message\Dispatcher;

/**
 * 消息重试队列任务（按记录小批 fan-out）
 *
 * 投递方式：
 *   Queue::push('\app\common\queue\MessageRetry@handle', ['ids' => [1, 2], 'force' => 0])
 *
 * 由 crontab\MessageRetry 扫描到期/失败记录后按 RECORD_BATCH 条一组投递，
 * 实际发送（可能含外部渠道 HTTP 调用）在 worker 内执行，避免阻塞调度器事件循环。
 * 每条记录投递前由调度器抢记录锁，本任务处理完立即释放，防止同一记录被重复推送。
 *
 * @package app\common\queue
 */
class MessageRetry
{
    /** 单个 job 最多重试的记录数，避免单 job 执行过久触发 worker 超时重投 */
    const RECORD_BATCH = 50;
    /** 记录级重试锁前缀（调度器抢、本任务释放） */
    const RECORD_LOCK_PREFIX = 'muucmf_msg_retry_rec_';
    /** 记录级重试锁有效期（秒）：worker 停摆时到期后允许下一轮重新投递 */
    const RECORD_LOCK_TTL = 900;

    /**
     * 队列消费入口
     * @param Job $job
     * @param array $data ['ids' => int[], 'force' => int]
     * @return void
     */
    public function handle(Job $job, $data)
    {
        set_time_limit(0);

        $ids = array_values(array_filter(array_map('intval', (array)($data['ids'] ?? [])), function ($id) {
            return $id > 0;
        }));
        $force = !empty($data['force']);
        if (empty($ids)) {
            $job->delete();
            return;
        }

        $dispatcher = new Dispatcher();
        foreach ($ids as $id) {
            try {
                $dispatcher->retryRecord($id, $force);
            } catch (\Throwable $e) {
                // 单条异常不中断整批；记录仍为失败态，等下一轮定时任务重新投递
                trace('[message] retry record ' . $id . ' failed: ' . $e->getMessage(), 'error');
            } finally {
                Lock::release(self::RECORD_LOCK_PREFIX . $id);
            }
        }

        $job->delete();
    }

    /**
     * 任务最终失败处理：释放记录锁，避免后续轮次被跳过
     * @param array $data
     * @return void
     */
    public function failed($data)
    {
        try {
            $ids = (array)($data['ids'] ?? []);
            foreach ($ids as $id) {
                $id = intval($id);
                if ($id > 0) {
                    Lock::release(self::RECORD_LOCK_PREFIX . $id);
                }
            }
        } catch (\Throwable $e) {
            // 忽略
        }
    }
}
