<?php

namespace app\common\service\lbs;

/**
 * LBS 配置值对象
 *
 * common 层不应该知道 activity/local 的 `map.lbs` JSON 结构；调用方可以继续传数组，
 * 由本类在边界处转换一次。这样 Lbs 内部只依赖 `enabled/provider/serverKey/cacheHours`
 * 四个语义，不直接读配置数组的键名。
 *
 * 数组输入保持与后台 `map.lbs` 一致：
 * - enable      0/1
 * - provider    qq / baidu / amap / 空（空表示跟随前台地图服务商）
 * - server_key  服务端逆地理密钥
 * - cache_hours 逆地理缓存小时数
 *
 * 兼容旧配置：后端历史值 `tencent` 等价于 `qq`、`gaode` 等价于 `amap`；
 * 前台地图 `amap/gaode/tencent` 仍统一按腾讯逆地理处理（cloud 不直接决定服务商）。
 * 高德只有显式配置 `provider=amap` 时才会走高德适配器：存量站点把前台地图设成
 * 高德、provider 留空的组合仍走腾讯，避免升级后突然换服务商导致密钥失效。
 */
final class LbsConfig
{
    /** @var bool 同城/LBS 开关 */
    private $enabled;

    /** @var string 配置的服务商；空表示跟随前台地图服务商 */
    private $provider;

    /** @var string 服务端密钥 */
    private $serverKey;

    /** @var int 缓存小时数 */
    private $cacheHours;

    /** @var string 前台地图服务商，provider 为空时使用 */
    private $cloud;

    public function __construct(
        bool $enabled,
        string $provider,
        string $serverKey,
        int $cacheHours = 168,
        string $cloud = ''
    ) {
        $this->enabled    = $enabled;
        $this->provider   = self::normalizeProvider($provider);
        $this->serverKey  = trim($serverKey);
        // 与 local/activity 后台表单保持一致：最少 1 小时，最多 1 年（8760 小时）
        $this->cacheHours  = max(1, min(8760, $cacheHours));
        $this->cloud      = self::normalizeCloud($cloud);
    }

    /**
     * 服务商归一化：历史值 tencent → qq、gaode → amap
     *
     * 别名表只有一份，放在 {@see MapProvider::normalizeProvider()}：服务端逆地理与前台地图
     * 认的是同一批历史写法，分开维护必然漂移（曾出现 Lbs 认 tencent、选点不认的情况）。
     */
    public static function normalizeProvider(string $provider): string
    {
        return MapProvider::normalizeProvider($provider);
    }

    /**
     * 前台地图服务商归一化（**逆地理口径**，与前台地图口径不同）
     *
     * 高德/腾讯都是 GCJ02，但服务端只有腾讯/百度逆地理适配器：
     * amap/gaode/tencent 都按腾讯处理，百度保持百度。
     *
     * 注意别和 {@see MapProvider::normalize()} 混用：那边是「浏览器端要加载哪家 SDK」，
     * 高德必须保留为 amap（否则前台会去加载腾讯 SDK）；这里是「服务端调哪家逆地理接口」，
     * 没有高德适配器，所以落回腾讯。
     */
    public static function normalizeCloud(string $cloud): string
    {
        $cloud = self::normalizeProvider($cloud);

        return in_array($cloud, ['amap', 'gaode', 'tencent'], true) ? 'qq' : $cloud;
    }

    /**
     * 从 `map.lbs` 数组（或已有对象）构造
     *
     * @param mixed  $lbs
     * @param string $cloud 前台地图服务商
     */
    public static function fromArray($lbs, string $cloud = ''): self
    {
        if ($lbs instanceof self) {
            return $cloud === '' ? $lbs : $lbs->withCloud($cloud);
        }

        $lbs = is_array($lbs) ? $lbs : [];

        return new self(
            intval($lbs['enable'] ?? 0) === 1,
            (string) ($lbs['provider'] ?? ''),
            (string) ($lbs['server_key'] ?? ''),
            (int) ($lbs['cache_hours'] ?? 168),
            $cloud
        );
    }

    /**
     * 覆盖前台地图服务商，返回新对象
     */
    public function withCloud(string $cloud): self
    {
        $clone        = clone $this;
        $clone->cloud = self::normalizeCloud($cloud);

        return $clone;
    }

    public function enabled(): bool
    {
        return $this->enabled;
    }

    /**
     * 配置里显式指定的服务商；空表示跟随 cloud
     */
    public function provider(): string
    {
        return $this->provider;
    }

    /**
     * 前台地图服务商
     */
    public function cloud(): string
    {
        return $this->cloud;
    }

    public function serverKey(): string
    {
        return $this->serverKey;
    }

    public function cacheHours(): int
    {
        return $this->cacheHours;
    }
}
