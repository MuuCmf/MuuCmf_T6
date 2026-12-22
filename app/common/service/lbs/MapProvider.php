<?php

namespace app\common\service\lbs;

/**
 * 地图服务商门面（activity / local / reservation 共用）
 *
 * 三个模块都强依赖地图选点，但历史上各写了一套读取逻辑，同一个概念出现三种写法：
 * - 配置键：activity 与 reservation 是 `map.cloud`，local 是 `map.type`；
 * - 高德密钥：reservation 在 `map.amap.key`，local 是平铺 `map.key`；
 * - 安全密钥：`security_code` 与 `securityJsCode` 两种命名并存；
 * - 服务商别名：`tencent/gaode/高德` 散落在各处各自 if。
 *
 * 后果是「改一处漏两处」：前台加一个服务商、换一个 SDK 版本，三个模块要改三遍，
 * 而且三处的回退顺序一旦不一致，同一份配置在活动页和门店页会显示不同的地图。
 * 所以读取口径统一收到这里，模块只决定「我用哪几家、缺密钥时回退给谁」。
 *
 * 本类**只读不写**，不归一配置存储结构（三模块的 CURD 表单各有历史包袱，改存储要迁移，
 * 收益不成比例）。写入侧仍然各写各的，但读取侧只有这一个入口。
 *
 * 与 {@see LbsConfig} 的分工：LbsConfig 管「服务端逆地理用哪家 + 服务端密钥」，
 * 本类管「浏览器端地图用哪家 + 前端密钥」。两者别名规则相同（见 normalizeProvider），
 * 但 cloud 口径不同：逆地理把高德/腾讯都按腾讯处理（服务端只有腾讯/百度适配器），
 * 前台地图则严格区分百度/腾讯/高德三套 SDK。
 */
final class MapProvider
{
    public const BAIDU = 'baidu';
    public const QQ    = 'qq';
    public const AMAP  = 'amap';

    /** 三家前台地图 SDK 都已适配时的完整枚举 */
    public const ALL = [self::BAIDU, self::QQ, self::AMAP];

    /** 别名 → 标准值：中文与历史英文都要认，否则后台换一个写法就掉回默认服务商 */
    private const ALIASES = [
        'tencent' => self::QQ,
        '腾讯'    => self::QQ,
        'gaode'   => self::AMAP,
        '高德'    => self::AMAP,
        '百度'    => self::BAIDU,
    ];

    /**
     * 服务商别名归一（不做白名单收敛，空值原样返回）
     *
     * @param string $provider 配置里的原始写法
     * @return string baidu / qq / amap / 其他原样（空串表示未配置）
     */
    public static function normalizeProvider(string $provider): string
    {
        $provider = strtolower(trim($provider));

        return self::ALIASES[$provider] ?? $provider;
    }

    /**
     * 服务商展示名（后台提示语用）
     *
     * 放在门面里而不是各模块自己写一份：日志、报错、配置提示都要说人话，
     * 三处各写一份必然有一处漏改（活动配置页就曾出现「腾讯」与「腾讯位置服务」混用）。
     *
     * @param string $provider 标准值或别名
     * @return string 中文名；不认识的写法原样返回
     */
    public static function label(string $provider): string
    {
        $provider = self::normalizeProvider($provider);

        return [
            self::BAIDU => '百度地图',
            self::QQ    => '腾讯位置服务',
            self::AMAP  => '高德地图',
        ][$provider] ?? $provider;
    }

    /**
     * 前台地图服务商归一：别名 + 白名单收敛
     *
     * 白名单是模块级的：activity 的后台只提供百度/腾讯（高德选点未接入，放行会存进配置
     * 但选点与逆地理都不可用），local 与 reservation 三家都支持。所以由调用方传
     * `$allowed`，避免本类替模块做业务决策。
     *
     * @param mixed    $cloud   原始值（cloud / type 均可）
     * @param string[] $allowed 该模块允许的服务商，顺序即缺密钥时的回退优先级
     * @param string   $fallback 不在白名单内时的兜底值
     */
    public static function normalize($cloud, array $allowed = self::ALL, string $fallback = self::BAIDU): string
    {
        // 配置可能被手工写坏成数组/对象（如 {"cloud":{"v":"qq"}}），非标量一律当未配置处理
        $provider = self::normalizeProvider(self::str($cloud));

        return in_array($provider, $allowed, true) ? $provider : $fallback;
    }

    /**
     * 配置里选中的服务商（不看密钥是否齐全）
     *
     * 同时认 `cloud`（activity/reservation）与 `type`（local）两种存储键，
     * 让调用方不必知道自己模块用的是哪个键名。
     */
    public static function selected(array $map): string
    {
        return self::normalizeProvider(self::str($map['cloud'] ?? $map['type'] ?? ''));
    }

    /**
     * 取标量字符串（配置被手工写坏成数组/对象时不报错，按空值处理）
     */
    private static function str($value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    /**
     * 该服务商对应的坐标系
     *
     * 百度是 BD09，腾讯与高德都是 GCJ02。详情页渲染、选点回写都要靠它决定换算方向。
     *
     * @return string bd09 / gcj02
     */
    public static function coordinate(string $provider): string
    {
        return $provider === self::BAIDU ? 'bd09' : 'gcj02';
    }

    /**
     * 浏览器端密钥
     *
     * 兼容三模块的历史存储形态：`baidu.ak`、`qq.key`、`amap.key`，
     * 以及 local 的平铺 `key`（仅在选中高德时代表高德 Key，否则可能是别的用途）。
     */
    public static function key(array $map, string $provider): string
    {
        switch ($provider) {
            case self::BAIDU:
                return self::str($map['baidu']['ak'] ?? '');

            case self::QQ:
                return self::str($map['qq']['key'] ?? '');

            case self::AMAP:
                $key = self::str($map['amap']['key'] ?? '');
                if ($key === '' && self::selected($map) === self::AMAP) {
                    $key = self::str($map['key'] ?? '');
                }

                return $key;
        }

        return '';
    }

    /**
     * 高德安全密钥（2021 年后新建应用必须配套，缺失时浏览器端地图直接报错）
     *
     * 兼容 `security_code` 与 `securityJsCode` 两种命名、嵌套与平铺两种位置。
     */
    public static function securityCode(array $map): string
    {
        $amap = is_array($map['amap'] ?? null) ? $map['amap'] : [];
        $code = $amap['securityJsCode'] ?? $amap['security_code']
            ?? $map['securityJsCode'] ?? $map['security_code'] ?? '';

        return self::str($code);
    }

    /**
     * 地理编码优先城市（高德特有，local/reservation 都用它做地址反查的 city 提示）
     */
    public static function city(array $map): string
    {
        $amap = is_array($map['amap'] ?? null) ? $map['amap'] : [];

        return self::str($amap['city'] ?? $map['city'] ?? '');
    }

    /**
     * 实际生效的服务商：优先跟配置，缺密钥时按 `$allowed` 顺序回退
     *
     * 回退的意义是别给 C 端一个空白地图框：三家坐标系都能换算，换一家渲染不会产生偏移。
     * 返回空串表示该模块没有任何可用密钥，调用方应回落成「暂无定位信息」而不是硬渲染。
     *
     * @param string[] $allowed 允许的服务商，顺序即回退优先级
     */
    public static function pick(array $map, array $allowed = self::ALL): string
    {
        $selected = self::selected($map);
        if ($selected !== '' && in_array($selected, $allowed, true) && self::key($map, $selected) !== '') {
            return $selected;
        }

        foreach ($allowed as $provider) {
            if (self::key($map, $provider) !== '') {
                return $provider;
            }
        }

        return '';
    }

    /**
     * 浏览器端 SDK 地址
     *
     * 高德返回的是 v2.0 JS API 地址，调用方还需要在加载前注入
     * `window._AMapSecurityConfig = { securityJsCode }`（见 {@see self::securityCode()}），
     * 这一步无法放进 URL，所以由模板按 `security` 字段单独输出。
     */
    public static function sdkUrl(string $provider, string $key): string
    {
        switch ($provider) {
            case self::BAIDU:
                return 'https://api.map.baidu.com/api?v=3.0&ak=' . $key;

            case self::QQ:
                return 'https://map.qq.com/api/gljs?v=1.exp&key=' . $key;

            case self::AMAP:
                return 'https://webapi.amap.com/maps?v=2.0&key=' . $key;
        }

        return '';
    }

    /**
     * 详情页地图参数（模板一次渲染，前端不再做换算）
     *
     * 输出的是「服务商 + 密钥 + SDK 地址 + 两套坐标」，前端只负责按 provider 建图：
     * 百度吃 BD09（point 原值），腾讯/高德吃 GCJ02（由 point 反算）。
     * 换算只发生在服务端一处，PC、小程序、后台选点才能对着同一个物理点。
     *
     * @param mixed    $point      入库坐标 "经度,纬度"（原样回显给前端，不改变口径）
     * @param array    $map        模块配置里的 map 节点
     * @param string[] $allowed    允许的服务商，顺序即回退优先级
     * @param string   $pointCoord $point 的坐标系：bd09（默认，activity/local 口径）
     *                             或 gcj02（reservation 有 point_coord 列，point 存服务商原生坐标，
     *                             此时 lat/lng 直接用 point，不再做一次 BD09→GCJ02 换算）
     * @return array{ready: bool, provider: string, key: string, sdk: string, security: string,
     *               coordinate: string, point: string, lat: string, lng: string}
     */
    public static function view($point, array $map, array $allowed = self::ALL, string $pointCoord = 'bd09'): array
    {
        $view = [
            'ready'      => false,
            'provider'   => '',
            'key'        => '',
            'sdk'        => '',
            'security'   => '',
            'coordinate' => '',
            'point'      => '',
            'lat'        => '',
            'lng'        => '',
        ];

        $parsed = GeoCoord::parsePoint(is_string($point) ? trim($point) : $point);
        // 坐标为空或脏（"0,0" / 单维 0 / 越界）：不加载地图，模板回落「暂无定位信息」
        if ($parsed === null) {
            return $view;
        }

        $provider = self::pick($map, $allowed);
        if ($provider === '') {
            return $view;
        }

        $gcj = GeoCoord::resolveCoordinate($point, strtolower($pointCoord) !== 'gcj02');

        $view['ready']      = true;
        $view['provider']   = $provider;
        $view['key']        = self::key($map, $provider);
        $view['sdk']        = self::sdkUrl($provider, $view['key']);
        $view['security']   = $provider === self::AMAP ? self::securityCode($map) : '';
        $view['coordinate'] = self::coordinate($provider);
        $view['point']      = GeoCoord::formatPoint($parsed['lng'], $parsed['lat']);
        $view['lat']        = (string) $gcj['lat'];
        $view['lng']        = (string) $gcj['lng'];

        return $view;
    }
}
