<?php

declare(strict_types=1);

namespace app\common\service;

use think\facade\Db;
use think\facade\Log;

/**
 * 长驻进程数据库连接保活
 *
 * queue:work / crontab / GatewayWorker 等常驻进程会复用同一个 PDO 连接。
 * MySQL 的 wait_timeout、云数据库代理空闲回收都会在长时间无查询后断开连接，
 * 下一次查询就会报「SQLSTATE[HY000]: General error: 2006 MySQL server has gone away」
 * （框架异常码 10501）。think-orm 的 break_reconnect 只能处理普通查询的自动重连，
 * 事务中或重连次数耗尽时仍会把异常抛出来，长驻进程会因此连续失败。
 *
 * 本类在任务开始前做一次轻量探测：探测失败直接重建连接实例，
 * 保证 MySQL 恢复后进程能继续执行，而不是一直踩在失效连接上。
 */
class DbKeepAlive
{
    /** 上次探测时间戳 */
    private static $lastCheckAt = 0;

    /** 上次记录日志时间戳，避免数据库长时间不可用时刷屏 */
    private static $lastLogAt = 0;

    /** 常态探测间隔（秒）：长驻进程任务间隔较密时不必每个任务都打一次 SELECT 1 */
    private const CHECK_INTERVAL = 30;

    /**
     * 确保当前进程的数据库连接可用
     *
     * @param bool $force 忽略探测间隔，立即探测
     * @return bool 探测结果，false 表示原连接不可用（已重建连接实例）
     */
    public static function ensure(bool $force = false): bool
    {
        $now = time();
        if (!$force && $now - self::$lastCheckAt < self::CHECK_INTERVAL) {
            return true;
        }
        self::$lastCheckAt = $now;

        try {
            Db::connect()->query('SELECT 1');
            return true;
        } catch (\Throwable $e) {
            self::reconnect();

            return false;
        }
    }

    /**
     * 强制重建默认数据库连接实例
     *
     * think-orm 的连接实例在重连次数耗尽后会持续失败（计数只在查询成功时归零），
     * 直接替换实例比等待它自愈更可靠；旧实例释放时对应的 PDO 连接随之关闭。
     * 模型每次查询都会重新从 DbManager 取连接，重建后即可继续使用。
     *
     * @return void
     */
    public static function reconnect(): void
    {
        try {
            Db::connect('', true);

            $now = time();
            if ($now - self::$lastLogAt >= 60) {
                self::$lastLogAt = $now;
                Log::warning('[db keepalive] 数据库连接不可用，已重建连接实例');
            }
        } catch (\Throwable $e) {
            Log::error('[db keepalive] 重建数据库连接失败：' . $e->getMessage());
        }
    }
}
