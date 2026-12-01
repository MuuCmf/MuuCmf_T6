<?php

namespace app\common\service;

use think\facade\Db;
use think\facade\Log;

/**
 * 计划任务级互斥锁（MySQL GET_LOCK）
 *
 * 为什么不用 Redis：定时任务进程可能跑在没有 Redis 的机器上（或 Redis 短时不可用），
 * 而任务能跑的前提本来就是数据库可用，所以锁跟着数据库走，不引入新的单点。
 *
 * 为什么不用 Cache::add：框架的 file/redis 缓存驱动都没实现 add()，直接用会静默失效。
 *
 * 语义（与 app\common\crontab\Orders 里的实现一致，此处收敛为单一实现）：
 *   true  = 拿到锁，本轮执行，执行完必须 release
 *   false = 锁被其它节点/进程占用，本轮直接跳过（下一次调度会再来）
 *   null  = 锁机制不可用（非 MySQL、连接异常等）→ 降级为无锁执行
 *
 * 降级放行的前提是任务本身幂等或有 CAS/状态兜底；新任务若两者都没有，
 * 必须把自己做成幂等后才能用这个锁。
 */
class CrontabLock
{
    /** 锁名统一前缀，避免与业务里其它 GET_LOCK 撞名 */
    protected const PREFIX = 'muucmf_cron_';

    /** MySQL 锁名上限 64 字符 */
    protected const MAX_NAME_LENGTH = 64;

    /**
     * 尝试获取任务锁
     *
     * @param string $name    任务标识（建议「任务名_shopid」，如 refund_0）
     * @param int    $timeout 等待秒数；0 = 不等待，拿到就拿、拿不到就跳过
     * @return bool|null
     */
    public static function acquire(string $name, int $timeout = 0): ?bool
    {
        try {
            $result = Db::query(
                'SELECT GET_LOCK(?, ' . max(0, $timeout) . ') AS locked',
                [self::key($name)]
            );

            return !empty($result[0]['locked']) ? true : false;
        } catch (\Throwable $e) {
            // 锁不可用不阻断任务：由任务自身的幂等/CAS 兜底
            Log::warning('[cron lock] 获取任务锁失败，降级为无锁执行：' . $e->getMessage() . ' name=' . $name);

            return null;
        }
    }

    /**
     * 释放任务锁
     *
     * 只应在 acquire() 返回 true 时调用：释放别人的锁会把互斥打开。
     *
     * @param string $name
     * @return void
     */
    public static function release(string $name): void
    {
        try {
            Db::query('SELECT RELEASE_LOCK(?)', [self::key($name)]);
        } catch (\Throwable $e) {
            Log::warning('[cron lock] 释放任务锁失败：' . $e->getMessage() . ' name=' . $name);
        }
    }

    /**
     * 规范化锁名：去非法字符 + 截断到 64 字符
     *
     * @param string $name
     * @return string
     */
    protected static function key(string $name): string
    {
        $name = preg_replace('/[^a-zA-Z0-9_]/', '_', $name) ?: 'task';

        return substr(self::PREFIX . $name, 0, self::MAX_NAME_LENGTH);
    }
}
