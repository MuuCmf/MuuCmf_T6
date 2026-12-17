<?php

namespace app\common\service;

use think\facade\Db;
use think\facade\Log;

/**
 * 数据库命名锁（MySQL GET_LOCK）
 *
 * 只负责「跨进程互斥」这一件事，不承载业务语义。定时任务继续用 CrontabLock 的
 * 降级语义，业务并发（下单、退款、消息批次、扫码归集等）直接用本类。
 *
 * 为什么不用 Redis：与 CrontabLock 一致——业务能跑的前提是数据库可用，锁跟着
 * 数据库走不引入新的单点；Redis 版 Lock 仍保留给允许丢锁的场景。
 *
 * 语义：
 *   true  = 拿到锁，调用方执行完必须 release()
 *   false = 锁被其它连接占用
 *   null  = 锁机制不可用（非 MySQL / 连接异常等），由调用方决定降级还是拒绝
 *
 * 锁名按 MySQL 限制做字符清洗并截断到 64 字符。本类不额外加前缀：调用方自带的
 * 业务前缀（如 appstore_order_、muucmf_msg_）保持原样，避免滚动发布期间同一把锁
 * 因改名而互斥失效。
 */
class DbLock
{
    /** MySQL 锁名上限 64 字符 */
    const MAX_NAME_LENGTH = 64;

    /**
     * 尝试获取锁
     *
     * @param string $name    锁名（调用方自带业务前缀）
     * @param int    $timeout 等待秒数；0 = 不等待
     * @return bool|null
     */
    public static function acquire(string $name, int $timeout = 0): ?bool
    {
        try {
            $result = Db::query(
                'SELECT GET_LOCK(?, ?) AS locked',
                [self::key($name), max(0, $timeout)]
            );

            return !empty($result[0]['locked']) ? true : false;
        } catch (\Throwable $e) {
            // 锁不可用不在此处决定业务怎么走，交给调用方按 null 处理
            Log::warning('[db lock] 获取锁失败：' . $e->getMessage() . ' name=' . $name);

            return null;
        }
    }

    /**
     * 释放锁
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
            // 连接断开时 MySQL 会自动释放命名锁，不阻断业务
            Log::warning('[db lock] 释放锁失败：' . $e->getMessage() . ' name=' . $name);
        }
    }

    /**
     * 规范化锁名：去非法字符 + 截断到 64 字符
     *
     * @param string $name
     * @return string
     */
    public static function key(string $name): string
    {
        $name = preg_replace('/[^a-zA-Z0-9_]/', '_', $name) ?: 'lock';

        return substr($name, 0, self::MAX_NAME_LENGTH);
    }
}
