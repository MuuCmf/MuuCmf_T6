<?php
namespace app\common\service\lbs;

use think\facade\Cache;
use think\facade\Log;

/**
 * IP → 城市（ip2region v4 离线库，方案 §4.8）
 *
 * 设计约束（每条都对应一条验证用例）：
 * 1. 私网/回环/非法 IP 在查库之前返回，不产生缓存键，也不做无意义 IO；
 * 2. 向量索引（512 KiB）每进程只加载一次；xdb 缺失/损坏后进程级熔断，只记一次日志；
 * 3. 只缓存命中、不缓存 miss：单次查询 10μs 级，miss 再查一次比维护短路缓存更简单；
 * 4. 任何异常都不向上抛——PC 列表必须能出页，城市条降级到默认城市或全国。
 *
 * 绑定说明：内置的是 ip2region 官方 `binding/php/xdb/Searcher.class.php`（Apache-2.0），
 * 命名空间 `ip2region\xdb`，静态方法为 `loadVectorIndexFromFile()` / `newWithVectorIndex()`，
 * 与 composer 生态的 `zoujingli/ip2region` 同名不同参数（需显式传 IPv4 版本对象）。
 */
class IpCity
{
    /** xdb 相对 data 目录的路径（data/ 为系统级数据目录，见方案 §4.8(4)） */
    public const XDB_RELATIVE = 'ip2region/ip2region_v4.xdb';

    /** 命中缓存 TTL：7 天（方案 §4.8(5)） */
    public const TTL = 604800;

    /** 缓存键前缀，便于按前缀清理（换库后清 `common_ipcity_*`） */
    public const CACHE_PREFIX = 'common_ipcity_';

    /** @var string|null 向量索引（512 KiB），进程内常驻 */
    private static $vIndex = null;

    /** @var bool 进程级熔断：xdb 不可用后不再反复打开文件 */
    private static $loadFailed = false;

    /** @var bool 绑定文件是否已 require */
    private static $bound = false;

    /**
     * IP → 城市
     *
     * @param string $ip 客户端 IP（调用方须用 client_ip() 取，禁止 request()->ip()）
     * @return array{city_code:string, province:string, city:string, source:string}
     *               source：none（未命中/不可用）| cache（缓存命中）| ip（本次查库命中）
     */
    public static function lookup(string $ip): array
    {
        $none = self::empty();
        $ip   = trim($ip);
        if (!self::isPublicIp($ip)) {
            return $none;
        }

        $key = self::cacheKey($ip);
        // 缓存异常（Redis 抖动/连接中断）必须降级为直接查库，不能让 PC 列表 500
        $hit = self::cacheGet($key);
        if (is_array($hit) && !empty($hit['city_code'])) {
            return [
                'city_code' => (string) $hit['city_code'],
                'province'  => (string) ($hit['province'] ?? ''),
                'city'      => (string) ($hit['city'] ?? ''),
                'source'    => 'cache',
            ];
        }

        $region = self::search($ip);
        if ($region === '') {
            return $none;
        }

        $city = IpRegion::resolve($region);
        if ($city['city_code'] === '') {
            // 只记地域串不记 IP（方案 §4.8(8) 合规）
            Log::record('[lbs.ipcity] unresolved region: ' . $region, 'warning');

            return $none;
        }

        self::cacheSet($key, $city, self::TTL);

        return $city + ['source' => 'ip'];
    }

    /**
     * 只查库、不走缓存（诊断与单测用）
     *
     * @return string 原始地域串，形如 `中国|0|河北省|秦皇岛市|电信`；失败返回空串
     */
    public static function region(string $ip): string
    {
        return self::isPublicIp(trim($ip)) ? self::search(trim($ip)) : '';
    }

    /**
     * xdb 是否可用（后台配置页可据此提示"IP 库未就绪"）
     */
    public static function available(): bool
    {
        if (self::$loadFailed) {
            return false;
        }

        return is_file(self::path());
    }

    /**
     * xdb 元信息：版本结构、创建时间、文件大小；不可用时返回空数组
     *
     * @return array{path:string, bytes:int, created_at:string, version:int}|array
     */
    public static function meta(): array
    {
        $path = self::path();
        if (!is_file($path) || !self::bind()) {
            return [];
        }
        try {
            $header = \ip2region\xdb\Util::loadHeaderFromFile($path);
        } catch (\Throwable $e) {
            return [];
        }
        if (!is_array($header)) {
            return [];
        }

        return [
            'path'       => $path,
            'bytes'      => (int) filesize($path),
            'created_at' => date('Y-m-d H:i:s', (int) ($header['createdAt'] ?? 0)),
            'version'    => (int) ($header['version'] ?? 0),
        ];
    }

    /**
     * 清掉某个 IP 的命中缓存
     *
     * 换库后的全量清理按缓存驱动做：Redis 下按 `common_ipcity_*` 前缀批量删除，
     * 非 Redis 驱动可等待 TTL（7 天）自然过期——本项目缓存驱动为 Redis（事实 #16）。
     */
    public static function forget(string $ip): void
    {
        if ($ip !== '') {
            try {
                Cache::delete(self::cacheKey($ip));
            } catch (\Throwable $e) {
                Log::record('[lbs.ipcity] cache forget failed: ' . $e->getMessage(), 'warning');
            }
        }
    }

    /**
     * 读缓存：任何缓存异常都返回 null，交由调用方查库
     */
    protected static function cacheGet(string $key)
    {
        try {
            return Cache::get($key);
        } catch (\Throwable $e) {
            Log::record('[lbs.ipcity] cache get failed: ' . $e->getMessage(), 'warning');

            return null;
        }
    }

    /**
     * 写缓存：写失败只影响下次是否命中，不影响本次结果
     */
    protected static function cacheSet(string $key, array $value, int $ttl): void
    {
        try {
            Cache::set($key, $value, $ttl);
        } catch (\Throwable $e) {
            Log::record('[lbs.ipcity] cache set failed: ' . $e->getMessage(), 'warning');
        }
    }

    /**
     * xdb 绝对路径
     */
    public static function path(): string
    {
        // getRootPath() 在 Windows 下返回 "E:/xxx/php_server/\"，必须统一成 / 再拼接，否则路径里会出现 "\data"
        $root = rtrim(str_replace('\\', '/', app()->getRootPath()), '/');

        return $root . '/data/' . self::XDB_RELATIVE;
    }

    protected static function empty(): array
    {
        return ['city_code' => '', 'province' => '', 'city' => '', 'source' => 'none'];
    }

    protected static function cacheKey(string $ip): string
    {
        return self::CACHE_PREFIX . md5($ip);
    }

    /**
     * 只接受公网 IP：私网、回环、保留地址一律不查库（含 IPv6，本期无 v6 库）
     */
    protected static function isPublicIp(string $ip): bool
    {
        if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return false;
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /**
     * 查库：向量索引策略（file 每次读文件头，content 整库进内存，这里取中间档）
     */
    protected static function search(string $ip): string
    {
        if (self::$loadFailed || !self::bind()) {
            return '';
        }

        $path = self::path();
        if (self::$vIndex === null) {
            try {
                $v = \ip2region\xdb\Util::loadVectorIndexFromFile($path);
            } catch (\Throwable $e) {
                $v = null;
            }
            if (!is_string($v) || $v === '') {
                self::fail('xdb unavailable: ' . $path);

                return '';
            }
            self::$vIndex = $v;
        }

        $searcher = null;
        try {
            $searcher = \ip2region\xdb\Searcher::newWithVectorIndex(
                \ip2region\xdb\IPv4::default(),
                $path,
                self::$vIndex
            );

            return (string) $searcher->search($ip);
        } catch (\Throwable $e) {
            // 单次查询失败（IP 格式/文件被替换）不算熔断，但库缺失要熔断
            if (!is_file($path)) {
                self::fail('xdb missing: ' . $path);
            } else {
                Log::record('[lbs.ipcity] search failed: ' . $e->getMessage(), 'error');
            }

            return '';
        } finally {
            if ($searcher instanceof \ip2region\xdb\Searcher) {
                try {
                    $searcher->close();
                } catch (\Throwable $e) {
                    // 关闭失败无需处理
                }
            }
        }
    }

    /**
     * 进程级熔断 + 只记一次日志
     */
    protected static function fail(string $message): void
    {
        if (self::$loadFailed) {
            return;
        }
        self::$loadFailed = true;
        self::$vIndex     = null;
        Log::record('[lbs.ipcity] ' . $message, 'error');
    }

    /**
     * 载入官方绑定（单文件、无 composer 依赖）
     */
    protected static function bind(): bool
    {
        if (self::$bound) {
            return true;
        }
        $file = __DIR__ . '/ip2region/Searcher.class.php';
        if (!is_file($file)) {
            self::fail('binding missing: ' . $file);

            return false;
        }
        require_once $file;
        self::$bound = true;

        return true;
    }
}