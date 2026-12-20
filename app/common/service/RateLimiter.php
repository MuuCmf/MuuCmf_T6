<?php

declare(strict_types=1);

namespace app\common\service;

use think\facade\Cache;

/**
 * 平台统一限流计数内核
 *
 * 固定窗口计数：窗口内累加，达到上限即拒绝（未超限才累加，避免超限后把窗口锁死）。
 * 缓存异常默认放行（fail-open），避免限流组件故障导致业务整体不可用。
 *
 * 约定：其它模块做限流一律走本类或 app\common\middleware\Throttle，
 * 不允许再各自实现一份计数逻辑。
 *
 * @package app\common\service
 */
class RateLimiter
{
    /**
     * 计数并判定
     *
     * @param string $key      计数键（用 key() 生成）
     * @param int    $max      窗口内最大次数
     * @param int    $ttl      窗口秒数
     * @param bool   $failOpen 缓存故障时是否放行
     * @return array{allowed:bool,count:int,retry_after:int}
     */
    public static function attempt(string $key, int $max, int $ttl, bool $failOpen = true): array
    {
        try {
            $store = self::store();

            // Redis 走原子自增，避免并发下的"读-改-写"把并发请求都放行
            if ($store instanceof \think\cache\driver\Redis) {
                return self::attemptAtomic($store, $key, $max, $ttl);
            }

            $count = (int) $store->get($key, 0);

            if ($count >= $max) {
                // 通用 cache 接口取不到剩余 TTL，按窗口长度提示（与既有实现口径一致）
                return ['allowed' => false, 'count' => $count, 'retry_after' => max(1, $ttl)];
            }

            $store->set($key, $count + 1, $ttl);

            return ['allowed' => true, 'count' => $count + 1, 'retry_after' => 0];
        } catch (\Throwable $e) {
            trace('rate_limiter fail-open: ' . $e->getMessage(), 'error');

            return ['allowed' => $failOpen, 'count' => 0, 'retry_after' => 0];
        }
    }

    /**
     * Redis 原子计数
     *
     * 先 INCR 再判断：并发请求各自拿到唯一序号，不会同时读到同一个旧值。
     * 计数首次创建时才设置过期时间，保证是固定窗口而不是滑动窗口。
     *
     * @param \think\cache\driver\Redis $store   缓存驱动
     * @param string                    $key     计数键
     * @param int                       $max     窗口内最大次数
     * @param int                       $ttl     窗口秒数
     * @return array{allowed:bool,count:int,retry_after:int}
     */
    protected static function attemptAtomic($store, string $key, int $max, int $ttl): array
    {
        $count = (int) $store->inc($key);

        if (1 === $count) {
            // 首次写入时补过期时间，防止进程中断导致键永不过期
            try {
                $store->handler()->expire($store->getCacheKey($key), $ttl);
            } catch (\Throwable $e) {
                $store->delete($key);
                trace('rate_limiter expire failed: ' . $e->getMessage(), 'error');

                return ['allowed' => true, 'count' => 0, 'retry_after' => 0];
            }
        }

        return [
            'allowed'     => $count <= $max,
            //count 钳到上限：与通用 cache 分支口径一致（那边"超限直接 return、不再累加"，count 停在上限），
            //否则 Redis 下拿到的是 3/2、4/2 这种读数。SliderCaptcha 用 count >= failMax 判断，钳制不影响它。
            'count'       => min($count, $max),
            'retry_after' => $count <= $max ? 0 : max(1, $ttl),
        ];
    }

    /**
     * 读取当前计数（不累加），用于排障与灰度比对
     */
    public static function current(string $key): int
    {
        try {
            return (int) self::store()->get($key, 0);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * 读取键的剩余有效期（秒），用于向前端回传"还需等待多久"
     * 通用缓存接口取不到 TTL 时返回 0，由调用方回退到窗口长度
     */
    public static function ttl(string $key): int
    {
        try {
            $store = self::store();
            if ($store instanceof \think\cache\driver\Redis) {
                $ttl = (int) $store->handler()->ttl($store->getCacheKey($key));
                return $ttl > 0 ? $ttl : 0;
            }

            return 0;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * 清除计数
     */
    public static function forget(string $key): void    {
        try {
            self::store()->delete($key);
        } catch (\Throwable $e) {
            // 清理失败不影响业务
        }
    }

    /**
     * 生成计数键
     */
    public static function key(string $scene, string $by, string $subject): string
    {
        return (string) config('throttle.prefix', 'rl:') . $scene . ':' . $by . ':' . $subject;
    }

    /**
     * 取计数缓存驱动
     */
    protected static function store()
    {
        $store = config('throttle.store');

        return $store ? Cache::store((string) $store) : Cache::store();
    }
}
