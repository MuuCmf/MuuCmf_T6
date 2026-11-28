<?php

namespace app\common\service;

use think\facade\Log;

/**
 * 跨进程短期互斥锁
 *
 * 基于 Redis 的 SET NX EX（框架的 file/redis 缓存驱动均未实现 add()，不能直接用 Cache::add）。
 * 锁只用于减少重复投递/并发执行，Redis 不可用时降级为「放行」，
 * 避免锁组件故障中断业务链路（调用方均有数据库状态或幂等键兜底）。
 *
 * 注意：worker 是常驻进程，不能依赖 Cache::store('redis') 缓存的连接
 * （服务端回收空闲连接后会持续报 errno=10054），这里每次使用前探活、失败重连一次。
 */
class Lock
{
    /** @var \Redis|null 复用连接（同进程内） */
    private static $handler = null;

    /**
     * 获取锁
     * @param string $key 锁键（调用方自行加业务前缀）
     * @param int    $ttl 有效期（秒）
     * @return bool true 获取成功 / Redis 不可用降级放行；false 已被占用
     */
    public static function acquire(string $key, int $ttl): bool
    {
        try {
            $ok = self::withRedis(function (\Redis $redis) use ($key, $ttl) {
                return $redis->set($key, 1, ['nx', 'ex' => $ttl]);
            });
            return $ok === true || $ok === 'OK';
        } catch (\Throwable $e) {
            Log::warning('[lock] acquire failed, allow: ' . $e->getMessage());
            return true;
        }
    }

    /**
     * 续期（锁不存在时不创建，避免把已释放的锁重新置为占用）
     * @param string $key
     * @param int    $ttl
     * @return void
     */
    public static function refresh(string $key, int $ttl): void
    {
        try {
            self::withRedis(function (\Redis $redis) use ($key, $ttl) {
                if ($redis->exists($key)) {
                    $redis->expire($key, $ttl);
                }
            });
        } catch (\Throwable $e) {
            // 忽略：续期失败时锁到期自然释放，调用方有数据库状态兜底
        }
    }

    /**
     * 释放锁
     * @param string $key
     * @return void
     */
    public static function release(string $key): void
    {
        try {
            self::withRedis(function (\Redis $redis) use ($key) {
                $redis->del($key);
            });
        } catch (\Throwable $e) {
            Log::warning('[lock] release failed: ' . $e->getMessage());
        }
    }

    /**
     * 执行 Redis 操作；连接失效（被服务端回收/重启）时重连并重试一次
     * @param callable $fn
     * @return mixed
     */
    private static function withRedis(callable $fn)
    {
        try {
            return $fn(self::connection());
        } catch (\Throwable $e) {
            self::reset();
            return $fn(self::connection());
        }
    }

    /**
     * 获取（并探活）Redis 连接
     * @return \Redis
     */
    private static function connection(): \Redis
    {
        if (self::$handler instanceof \Redis) {
            try {
                if (self::$handler->ping()) {
                    return self::$handler;
                }
            } catch (\Throwable $e) {
                // 连接已失效，重建
            }
            self::reset();
        }

        $config = (array)config('cache.stores.redis');
        $redis = new \Redis();
        $redis->connect(
            (string)($config['host'] ?? '127.0.0.1'),
            (int)($config['port'] ?? 6379),
            (float)($config['timeout'] ?? 1.0)
        );
        if (!empty($config['password'])) {
            $redis->auth((string)$config['password']);
        }
        if (!empty($config['select'])) {
            $redis->select((int)$config['select']);
        }
        self::$handler = $redis;
        return $redis;
    }

    /**
     * 关闭并清空连接
     * @return void
     */
    private static function reset(): void
    {
        if (self::$handler instanceof \Redis) {
            try {
                self::$handler->close();
            } catch (\Throwable $e) {
                // 忽略
            }
        }
        self::$handler = null;
    }
}
