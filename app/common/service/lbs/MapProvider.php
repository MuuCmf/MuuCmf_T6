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
 * 读取侧只有这一个入口（{@see self::selected()} / {@see self::resolve()}）；
 * 写入侧只提供一个「把 cloud 与 type 对齐」的小工具（{@see self::stampCloud()}），
 * 不做整包配置结构的搬迁——三模块的 CURD 表单各有历史包袱，迁移要有数据兜底才划算。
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

    /**
     * 缺密钥时的默认优先级（与白名单取交集后取第一个）
     *
     * 高德排在最前：高德 URI 不带 Key 也能出图，百度 marker 页缺 ak 会直接报错。
     * 所以「什么都没配」时优先给高德，至少能看见点；activity 的白名单里没有高德，
     * 交集后自然落到百度。
     */
    private const DEFAULT_PRIORITY = [self::AMAP, self::BAIDU, self::QQ];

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
     * 该模块「什么都没配」时应该落到的服务商
     *
     * 一个模块只允许有一个默认值：reservation 曾出现「配置为空 → qq / 配置有行但没选 → baidu」
     * 两套默认，同一个函数返回两种结果，后台表单与前台落地页因此对不上。
     * 现在默认值由白名单推导（{@see self::DEFAULT_PRIORITY} 与 `$allowed` 求交取首个），
     * 模块配置只引用本方法，不再各自写死服务商名。
     *
     * @param string[] $allowed 该模块允许的服务商（与 {@see self::normalize()} 同一份白名单）
     * @return string 白名单为空时退回 baidu（不应发生，兜底避免返回空串）
     */
    public static function defaultFor(array $allowed): string
    {
        foreach (self::DEFAULT_PRIORITY as $provider) {
            if (in_array($provider, $allowed, true)) {
                return $provider;
            }
        }

        return self::BAIDU;
    }

    /**
     * 配置里「当前生效」的服务商（模块读取配置的唯一写法）
     *
     * = 选定值（cloud/type 都认）→ 别名归一 → 白名单收敛 → 未配置落模块默认值。
     * 模块调用方只需给出自己的白名单，不要自己写 `$map['cloud'] ?? 'baidu'`：
     * 那种写法会把「配了 amap 但模块不支持高德」当成高德用，也会漏掉别名与脏值。
     *
     * @param array    $map      模块配置里的 map 节点
     * @param string[] $allowed  该模块允许的服务商（与 {@see self::normalize()} 同一份白名单）
     * @param string   $fallback 模块自己的默认服务商；空串表示按 {@see self::defaultFor()} 推导。
     *                           classroom 需要显式指定百度：它历史上只接过百度选点，存量配置里
     *                          通常只有 baidu.ak，若按 DEFAULT_PRIORITY 落到高德，后台选点会因
     *                           「选了高德但没填高德 Key」而整个不可用（见 ClassroomConfig::DEFAULT_PROVIDER）。
     */
    public static function resolve(array $map, array $allowed = self::ALL, string $fallback = ''): string
    {
        return self::normalize(
            self::selected($map),
            $allowed,
            $fallback !== '' ? $fallback : self::defaultFor($allowed)
        );
    }

    /**
     * 写入配置时把 `cloud` 与 `type` 对齐（`cloud` 是真值，`type` 是历史镜像）
     *
     * 存在的理由：local 的存量数据与老表单只有 `type`，而活动、预约只认 `cloud`。
     * 保存时同时写两份，老后台（仍读 type）与新代码（只读 cloud）看到的是同一家；
     * 下一轮读配置时 {@see self::resolve()} 只信 cloud，type 不再参与判定。
     *
     * @param array    $map      待落库的 map 节点
     * @param string[] $allowed  该模块允许的服务商（决定脏值/空值的兜底）
     * @param string   $fallback 模块自己的默认服务商，语义同 {@see self::resolve()}
     * @return array 已写入 cloud 与 type 的 map 节点，其余键原样保留
     */
    public static function stampCloud(array $map, array $allowed = self::ALL, string $fallback = ''): array
    {
        // 老表单只提交 type：先提升成 cloud，否则同一行里残留的旧 cloud 会盖掉本次选择
        $map = self::promoteType($map);
        $cloud = self::resolve($map, $allowed, $fallback);
        $map['cloud'] = $cloud;
        $map['type']  = $cloud;

        return $map;
    }

    /**
     * 把只有 `type` 的历史配置提升成 `cloud`（`cloud` 已存在时不动）
     *
     * 必须在「合并默认值」之前调用：默认结构里 cloud 有值，先合并再提升的话，
     * 存量行（只有 type=qq）会被默认 cloud 顶掉，后台一开配置页就把服务商改成默认那家。
     *
     * @param array $map 原始/待提交的 map 节点
     */
    public static function promoteType(array $map): array
    {
        if (self::str($map['cloud'] ?? '') === '' && self::str($map['type'] ?? '') !== '') {
            $map['cloud'] = $map['type'];
        }

        return $map;
    }

    /**
     * 取标量字符串（配置被手工写坏成数组/对象时不报错，按空值处理）
     */
    private static function str($value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    /**
     * 该服务商对应的坐标系（**SDK 消费侧**的坐标系，不是入库口径）
     *
     * 百度是 BD09，腾讯与高德都是 GCJ02。入库 `point` 恒 GCJ02，
     * 所以这里只用于决定「渲染前要不要额外给百度算一份 BD09」，
     * 不再参与写库换算（见 {@see self::view()}）。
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
     * 入参 `point` 恒为 GCJ02（全站统一口径），出参给出「服务商 + 密钥 + SDK 地址 + 两种表示」：
     *   - `lat` / `lng`：GCJ02，腾讯/高德 SDK 用；
     *   - `bd09`：由 `point` 临时换算的 BD09，**只给百度 SDK 用**，不落库。
     * 换算只发生在服务端这一处，PC、小程序、后台选点才能对着同一个物理点。
     *
     * @param mixed    $point   入库坐标 "经度,纬度"（GCJ02）
     * @param array    $map     模块配置里的 map 节点
     * @param string[] $allowed 允许的服务商，顺序即回退优先级
     * @return array{ready: bool, provider: string, key: string, sdk: string, security: string,
     *               coordinate: string, point: string, lat: string, lng: string, bd09: string}
     */
    public static function view($point, array $map, array $allowed = self::ALL): array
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
            'bd09'       => '',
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

        $view['ready']      = true;
        $view['provider']   = $provider;
        $view['key']        = self::key($map, $provider);
        $view['sdk']        = self::sdkUrl($provider, $view['key']);
        $view['security']   = $provider === self::AMAP ? self::securityCode($map) : '';
        $view['coordinate'] = self::coordinate($provider);
        $view['point']      = GeoCoord::formatPoint($parsed['lng'], $parsed['lat']);
        $view['lat']        = (string) round($parsed['lat'], 7);
        $view['lng']        = (string) round($parsed['lng'], 7);
        // 百度是唯一吃 BD09 的一家：出参里额外给一份，模板/JS 直接取，前端不做换算
        $view['bd09']       = GeoCoord::bd09PointOf($view['point']);

        return $view;
    }
}
