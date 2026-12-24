<?php

namespace app\common\service\lbs;

use app\common\service\RateLimiter;
use app\common\service\RegionDict;
use app\common\service\http\Transport;
use think\facade\Cache;
use think\facade\Log;

/**
 * 位置服务（逆地理 / 正向地理编码）
 *
 * 原为 activity 模块私有能力，local 的同城与"附近门店"复用同一套外呼，
 * 故上提到 common 层；activity 的 `app\activity\service\Lbs` 改为薄壳继承，调用点无需改动。
 *
 * 配置统一经 {@see LbsConfig} 转换：调用方仍可传 `map.lbs` 数组，公共层内部只依赖
 * enabled/provider/serverKey/cacheHours 四个语义，不直接绑定模块的 JSON 键名。
 *
 * 坐标口径见 {@see GeoCoord}：point 恒 BD09，lat/lng 恒 GCJ02。
 *
 * 外呼三层保护（任何一层不满足都返回空数组，由调用方降级）：
 *   1) 网格缓存：0.01° 内的坐标共用一次结果，TTL 取后台 `lbs.cache_hours`；
 *   2) 按服务商 + 密钥限流：每分钟上限，超限直接降级（不缓存，下一分钟可再试）；
 *   3) 超时降级：连接 1.5s / 总 3s，不拖住列表接口。
 *
 * 多站点共用 Redis 时，缓存键和限流键都带密钥指纹：不同站点使用不同 key 时互不
 * 抢占额度，也不会互相覆盖缓存 TTL；同一个 key 的多个站点仍共享额度，符合服务商
 * 按 key 计费的实际情况。
 */
class Lbs
{
    /** 外呼：连接超时（毫秒） */
    const REVERSE_CONNECT_MS = 1500;

    /** 外呼：总超时（毫秒），超时按失败降级 */
    const REVERSE_TIMEOUT_MS = 3000;

    /** 逆地理：按服务商+密钥的每分钟上限（腾讯个人版约 5 QPS，留余量） */
    const REVERSE_LIMIT_MAX = 300;

    /** 逆地理：限流窗口（秒） */
    const REVERSE_LIMIT_TTL = 60;

    /** 正向地理编码：按服务商+密钥的每分钟上限（低频操作，额度更保守） */
    const GEOCODE_LIMIT_MAX = 120;

    /** 服务商明确返回错误（key 失效 / 配额耗尽）时的负缓存时长 */
    const REVERSE_ERROR_TTL = 600;

    /** 网格缓存精度：0.01° ≈ 1.1km，同商圈用户共用一次外呼 */
    const GRID_PRECISION = 2;

    /**
     * 最近一次正向地理编码的失败原因
     *
     * `geocode()` 出于降级设计只返回空数组，调用方分不清「Key 没权限」「配额用尽」
     * 「地址写不出地点」。后台的地址解析接口要把原因回显给运营，所以失败时在这里留一份
     * `['status' => int, 'message' => string]`；成功时清空。只存最近一次，不进缓存。
     */
    public static $lastGeoError = [];

    /**
     * 省级行政区划前缀（含港澳台 66/67/68）
     *
     * @deprecated 已迁到 {@see RegionDict::PROVINCE_PREFIXES}，保留常量仅为兼容旧引用。
     */
    const PROVINCE_PREFIXES = [
        '11', '12', '13', '14', '15',
        '21', '22', '23',
        '31', '32', '33', '34', '35', '36', '37',
        '41', '42', '43', '44', '45', '46',
        '50', '51', '52', '53', '54',
        '61', '62', '63', '64', '65',
        '66', '67', '68',
        '71', '81', '82',
    ];

    /**
     * 城市编码归一化（兼容 activity 既有调用点）
     *
     * 实现已迁到 {@see RegionDict::normalizeCode()}；本方法保留为委托，避免旧调用点
     * 一次性全改。新代码请直接调用 RegionDict。
     *
     * @deprecated
     * @param mixed $code 原始城市码
     * @return string 合法返回 4 位码，否则空串
     */
    public static function normalizeCityCode($code): string
    {
        return RegionDict::normalizeCode($code);
    }

    /**
     * 从 `point` 解析出 GCJ02 坐标（兼容 activity 既有调用点）
     *
     * 与 {@see GeoCoord::latLngOfPoint()} 等价：新口径下 `point` 就是 GCJ02，
     * 这里不做任何坐标系换算。方法名保留是为了减少调用点改动，**不要再传坐标系参数**。
     *
     * @param mixed $point 形如 "119.600000,39.900000"（GCJ02）
     * @return array{lat: float|null, lng: float|null}
     */
    public static function resolveCoordinate($point): array
    {
        return GeoCoord::latLngOfPoint($point);
    }

    /**
     * BD09 → GCJ02（兼容 activity 既有调用点）
     *
     * @return array{lng: float, lat: float}
     */
    public static function bd09ToGcj02(float $lng, float $lat): array
    {
        return GeoCoord::bd09ToGcj02($lng, $lat);
    }

    /**
     * 当前配置是否具备逆地理能力
     *
     * 服务端逆地理需要 WebService Key（腾讯/高德）或服务端 AK（百度），
     * 与浏览器端 JS Key 不是同一个，必须由 `lbs.server_key` 单独判断。
     *
     * @param array|LbsConfig $lbs
     */
    public static function canReverse($lbs, string $cloud = ''): bool
    {
        $config = self::config($lbs, $cloud);
        if (!$config->enabled()) {
            return false;
        }

        return self::canLocate($config);
    }

    /**
     * 是否具备服务端外呼能力（不看 enable）
     *
     * 入驻/回填这类"即使同城开关关着也要补坐标"的场景用它做门槛：
     * 只要求有 server_key 且服务商可解析。
     *
     * @param array|LbsConfig $lbs
     */
    public static function canLocate($lbs, string $cloud = ''): bool
    {
        $config = self::config($lbs, $cloud);
        if ($config->serverKey() === '') {
            return false;
        }

        return in_array(self::resolveProvider($config), ['qq', 'baidu', 'amap'], true);
    }

    /**
     * 解析实际使用的服务商
     *
     * 仅当配置里显式写了 `provider=amap` 才会走高德：前台地图是 `amap` 时
     * `cloud` 仍按腾讯处理（见 {@see LbsConfig::normalizeCloud()}），保持存量行为不变。
     *
     * @param array|LbsConfig $lbs   已归一化的 map.lbs 或配置对象
     * @param string          $cloud 前台地图服务商（lbs.provider 为空时跟随它）
     * @return string qq / baidu / amap / 空串
     */
    public static function resolveProvider($lbs, string $cloud = ''): string
    {
        $config   = self::config($lbs, $cloud);
        $provider = $config->provider();
        if ($provider === '') {
            $provider = $config->cloud();
        }

        return in_array($provider, ['qq', 'baidu', 'amap'], true) ? $provider : '';
    }

    /**
     * 统一把数组/对象转成 LbsConfig
     *
     * @param array|LbsConfig $lbs
     */
    protected static function config($lbs, string $cloud = ''): LbsConfig
    {
        return LbsConfig::fromArray($lbs, $cloud);
    }

    /**
     * 逆地理：坐标（GCJ02）→ 省/市/6 位 adcode
     *
     * @param array|LbsConfig $lbs
     * @return array{province: string, city: string, adcode: string, provider: string}|array{}
     */
    public static function reverse(float $lat, float $lng, $lbs, string $cloud = ''): array
    {
        // 入口再校验一次：调用方可能来自 URL 参数或第三方对接，不能假设都已校验；
        // 任一维为 0 都按"未取到坐标"处理（地图组件失败时常只回填一维 0），
        // 否则会拿赤道/本初子午线上的假点去外呼。
        if (!GeoCoord::isValidLngLat($lng, $lat)
            || abs($lat) < 0.000001 || abs($lng) < 0.000001) {
            return [];
        }

        $config = self::config($lbs, $cloud);
        if (!self::canReverse($config)) {
            return [];
        }
        $provider = self::resolveProvider($config);
        $key      = $config->serverKey();
        $scope    = self::credentialKey($provider, $key);
        $ttlHours = $config->cacheHours();
        $cacheKey = 'lbs_rev_' . $provider . '_' . $scope . '_' . $ttlHours . '_' . self::gridKey($lat, $lng);

        $cached = self::cacheGet($cacheKey);
        if (is_array($cached)) {
            return !empty($cached['ok']) && is_array($cached['data'] ?? null) ? $cached['data'] : [];
        }

        $limit = RateLimiter::attempt(
            RateLimiter::key('lbs_reverse', $provider, $scope . ':minute'),
            self::REVERSE_LIMIT_MAX,
            self::REVERSE_LIMIT_TTL
        );
        if (empty($limit['allowed'])) {
            Log::record('[lbs] 逆地理触发限流，降级 fallback（provider=' . $provider . '）', 'warning');

            return [];
        }

        $result = self::reverseByProvider($provider, $lat, $lng, $key);

        // null = 网络/解析失败，不缓存；[] = 服务商明确报错，短时负缓存
        if ($result === null) {
            return [];
        }
        if ($result === []) {
            self::cacheSet($cacheKey, ['ok' => 0], self::REVERSE_ERROR_TTL);

            return [];
        }

        self::cacheSet($cacheKey, ['ok' => 1, 'data' => $result], $ttlHours * 3600);

        return $result;
    }

    /**
     * 正向地理编码：地址文本 → 坐标（GCJ02）+ 省市区/ adcode
     *
     * 用于"只填了地址、没有地图选点"的入驻与存量回填。与逆地理共用 server_key 与超时策略，
     * 但**不看 `lbs.enable`**：同城展示关着也要能补坐标（否则存量门店永远无法进"附近"）。
     *
     * 服务商差异：
     *   - 腾讯直接返回 `address_components` 与 `ad_info.adcode`，一次外呼拿全；
     *   - 百度只返回坐标，省市区需再走一次逆地理，因此这里只保证坐标，adcode 交给调用方用字典兜底。
     *
     * @param string          $address 完整地址（省+市+详细地址；不要传区县，字典无区县数据）
     * @param array|LbsConfig $lbs     已归一化的 map.lbs 或配置对象
     * @param string          $cloud   前台地图服务商
     * @param string          $city    城市名（百度路径作为 city 限定，提升命中率）
     * @return array{lng: float, lat: float, province: string, city: string, district: string, adcode: string, provider: string}|array{}
     */
    public static function geocode(string $address, $lbs, string $cloud = '', string $city = ''): array
    {
        $address = trim($address);
        // 失败原因只留最近一次，成功时清空（供后台地址解析接口回显，不进缓存）
        self::$lastGeoError = [];
        $config  = self::config($lbs, $cloud);
        if ($address === '') {
            self::$lastGeoError = ['status' => -1, 'message' => '解析地址为空'];

            return [];
        }
        if (!self::canLocate($config)) {
            self::$lastGeoError = ['status' => -1, 'message' => '未配置服务端地图密钥，或当前服务商不支持正向地理编码'];

            return [];
        }
        $provider = self::resolveProvider($config);
        $key      = $config->serverKey();
        $scope    = self::credentialKey($provider, $key);
        $ttlHours = $config->cacheHours();
        $cacheKey = 'lbs_geo_' . $provider . '_' . $scope . '_' . $ttlHours . '_' . md5($address . '|' . $city);

        $cached = self::cacheGet($cacheKey);
        if (is_array($cached)) {
            if (!empty($cached['ok']) && is_array($cached['data'] ?? null)) {
                return $cached['data'];
            }
            // 负缓存里只有"上次没解析出来"，原因不在缓存里，给一句可执行的兜底
            self::$lastGeoError = ['status' => -1, 'message' => '该地址未解析到具体地点（服务商未返回坐标）'];

            return [];
        }

        $limit = RateLimiter::attempt(
            RateLimiter::key('lbs_geocode', $provider, $scope . ':minute'),
            self::GEOCODE_LIMIT_MAX,
            self::REVERSE_LIMIT_TTL
        );
        if (empty($limit['allowed'])) {
            Log::record('[lbs] 地理编码触发限流（provider=' . $provider . '）', 'warning');
            self::$lastGeoError = ['status' => -1, 'message' => '地址解析触发本地限流，请稍后再试'];

            return [];
        }

        $result = self::geocodeByProvider($provider, $address, $city, $key);

        if ($result === null) {
            if (self::$lastGeoError === []) {
                self::$lastGeoError = ['status' => -1, 'message' => '地图服务网络异常或请求超时'];
            }

            return [];
        }
        if ($result === []) {
            if (self::$lastGeoError === []) {
                self::$lastGeoError = ['status' => -1, 'message' => '该地址未解析到具体地点（服务商未返回坐标）'];
            }
            self::cacheSet($cacheKey, ['ok' => 0], self::REVERSE_ERROR_TTL);

            return [];
        }

        self::$lastGeoError = [];
        self::cacheSet($cacheKey, ['ok' => 1, 'data' => $result], $ttlHours * 3600);

        return $result;
    }

    /**
     * 密钥指纹：服务商 + server_key
     *
     * 不能只用 provider：不同站点可能配置不同的服务商 key，共享 Redis 时如果键里没有
     * key 维度，会互相占用限流额度、互相覆盖缓存 TTL。这里只取 hash，不把 key 写进
     * 缓存键或日志，避免密钥泄漏。
     */
    protected static function credentialKey(string $provider, string $key): string
    {
        return substr(md5($provider . '|' . $key), 0, 12);
    }

    /**
     * 网格缓存键：把坐标按精度取整，相邻用户落在同一格
     */
    protected static function gridKey(float $lat, float $lng): string
    {
        return number_format($lat, self::GRID_PRECISION, '.', '')
            . '_' . number_format($lng, self::GRID_PRECISION, '.', '');
    }

    /**
     * 按服务商分派逆地理
     *
     * @return array|null null = 网络层失败（不缓存），[] = 服务商报错
     */
    protected static function reverseByProvider(string $provider, float $lat, float $lng, string $key): ?array
    {
        if ($provider === 'baidu') {
            return self::reverseBaidu($lat, $lng, $key);
        }
        if ($provider === 'amap') {
            return self::reverseAmap($lat, $lng, $key);
        }

        return self::reverseTencent($lat, $lng, $key);
    }

    /**
     * 腾讯逆地理
     *
     * 入参坐标按 GCJ02 解析（腾讯 `coord_type` 默认 5 = GCJ02）。
     *
     * @return array|null null = 网络层失败（不缓存），[] = 服务商报错
     */
    protected static function reverseTencent(float $lat, float $lng, string $key): ?array
    {
        $json = self::fetch('https://apis.map.qq.com/ws/geocoder/v1/', [
            'location' => $lat . ',' . $lng,
            'key'      => $key,
            'get_poi'  => 0,
        ]);

        return $json === null ? null : self::parseTencent($json);
    }

    /**
     * 解析腾讯逆地理报文（公开给单测直接喂报文）
     *
     * @return array{province: string, city: string, adcode: string, provider: string}|array{}
     */
    public static function parseTencent(array $json): array
    {
        if ((int) ($json['status'] ?? -1) !== 0) {
            // 只记状态码与 message，绝不写 key
            Log::record(
                '[lbs] 腾讯逆地理失败 status=' . ($json['status'] ?? '') . ' msg=' . ($json['message'] ?? ''),
                'warning'
            );

            return [];
        }

        $ad     = (array) ($json['result']['ad_info'] ?? []);
        $adcode = preg_replace('/\D/', '', (string) ($ad['adcode'] ?? ''));
        if ($adcode === '') {
            return [];
        }

        return [
            'province' => (string) ($ad['province'] ?? ''),
            'city'     => (string) ($ad['city'] ?? ''),
            'adcode'   => $adcode,
            'provider' => 'qq',
        ];
    }

    /**
     * 高德逆地理
     *
     * 高德原生 GCJ02，`location` 是「经度,纬度」（与腾讯的「纬度,经度」相反），不能照抄。
     *
     * @return array|null null = 网络层失败（不缓存），[] = 服务商报错
     */
    protected static function reverseAmap(float $lat, float $lng, string $key): ?array
    {
        $json = self::fetch('https://restapi.amap.com/v3/geocode/regeo', [
            'key'      => $key,
            'location' => $lng . ',' . $lat,
        ]);

        return $json === null ? null : self::parseAmapReverse($json);
    }

    /**
     * 解析高德逆地理报文
     *
     * 高德的 `status` 是字符串 "1"/"0"；直辖市（北京/上海等）的 `city` 可能是空数组，
     * 直接 `(string)` 转换会触发 "Array to string conversion"，统一走 amapText()。
     *
     * @return array{province: string, city: string, adcode: string, provider: string}|array{}
     */
    public static function parseAmapReverse(array $json): array
    {
        if ((string) ($json['status'] ?? '') !== '1') {
            Log::record(
                '[lbs] 高德逆地理失败 status=' . ($json['status'] ?? '') . ' info=' . ($json['info'] ?? ''),
                'warning'
            );

            return [];
        }

        $regeo = is_array($json['regeocode'] ?? null) ? $json['regeocode'] : [];
        $comp  = is_array($regeo['addressComponent'] ?? null) ? $regeo['addressComponent'] : [];
        $adcode = preg_replace('/\D/', '', self::amapText($comp['adcode'] ?? ''));
        if ($adcode === '') {
            return [];
        }

        return [
            'province' => self::amapText($comp['province'] ?? ''),
            'city'     => self::amapText($comp['city'] ?? ''),
            'adcode'   => $adcode,
            'provider' => 'amap',
        ];
    }

    /**
     * 百度逆地理
     *
     * 必须显式 `coordtype=gcj02ll`：百度默认按 BD09 解析，直接喂 GCJ02 会整体偏几百米到一两公里。
     *
     * @return array|null null = 网络层失败（不缓存），[] = 服务商报错
     */
    protected static function reverseBaidu(float $lat, float $lng, string $key): ?array
    {
        $json = self::fetch('https://api.map.baidu.com/reverse_geocoding/v3/', [
            'output'    => 'json',
            'coordtype' => 'gcj02ll',
            'location'  => $lat . ',' . $lng,
            'ak'        => $key,
        ]);

        return $json === null ? null : self::parseBaidu($json);
    }

    /**
     * 解析百度逆地理报文
     *
     * @return array{province: string, city: string, adcode: string, provider: string}|array{}
     */
    public static function parseBaidu(array $json): array
    {
        if ((int) ($json['status'] ?? -1) !== 0) {
            Log::record(
                '[lbs] 百度逆地理失败 status=' . ($json['status'] ?? '') . ' msg=' . ($json['message'] ?? ''),
                'warning'
            );

            return [];
        }

        $comp   = (array) ($json['result']['addressComponent'] ?? []);
        $adcode = preg_replace('/\D/', '', (string) ($comp['adcode'] ?? ''));
        if ($adcode === '') {
            return [];
        }

        return [
            'province' => (string) ($comp['province'] ?? ''),
            'city'     => (string) ($comp['city'] ?? ''),
            'adcode'   => $adcode,
            'provider' => 'baidu',
        ];
    }

    /**
     * 按服务商分派正向地理编码
     *
     * @return array|null null = 网络层失败（不缓存），[] = 服务商报错
     */
    protected static function geocodeByProvider(string $provider, string $address, string $city, string $key): ?array
    {
        if ($provider === 'baidu') {
            return self::geocodeBaidu($address, $city, $key);
        }
        if ($provider === 'amap') {
            return self::geocodeAmap($address, $city, $key);
        }

        return self::geocodeTencent($address, $city, $key);
    }

    /**
     * 腾讯正向地理编码
     *
     * 必须带城市限定：腾讯按地址文本全国范围匹配，"人民路 1 号"这类地址在多个城市都存在，
     * 不限城市时可能解析到几百公里外的同名路（坐标本身合法，但与门店实际位置不符，
     * 比缺失更难发现）。`region` 传城市名、`region_fix=1` 表示只在指定城市内取结果。
     *
     * @return array|null null = 网络层失败（不缓存），[] = 服务商报错
     */
    protected static function geocodeTencent(string $address, string $city, string $key): ?array
    {
        $query = [
            'address' => $address,
            'key'     => $key,
        ];
        // 城市未知时不能传 region_fix：会把结果硬限制在一个空城市里，永远取不到坐标
        if ($city !== '') {
            $query['region']     = $city;
            $query['region_fix'] = 1;
        }
        $json = self::fetch('https://apis.map.qq.com/ws/geocoder/v1/', $query);

        return $json === null ? null : self::parseGeocodeTencent($json);
    }

    /**
     * 解析腾讯地理编码报文
     *
     * @return array{lng: float, lat: float, province: string, city: string, district: string, adcode: string, provider: string}|array{}
     */
    public static function parseGeocodeTencent(array $json): array
    {
        if ((int) ($json['status'] ?? -1) !== 0) {
            // 只记状态码与 message，绝不写 key
            Log::record(
                '[lbs] 腾讯地理编码失败 status=' . ($json['status'] ?? '') . ' msg=' . ($json['message'] ?? ''),
                'warning'
            );
            self::$lastGeoError = [
                'status'  => (int) ($json['status'] ?? -1),
                'message' => (string) ($json['message'] ?? ''),
            ];

            return [];
        }
        $result = (array) ($json['result'] ?? []);
        $loc    = (array) ($result['location'] ?? []);
        if (!isset($loc['lng'], $loc['lat'])) {
            return [];
        }

        $comp = (array) ($result['address_components'] ?? []);
        $ad   = (array) ($result['ad_info'] ?? []);

        return [
            'lng'      => round((float) $loc['lng'], 7),
            'lat'      => round((float) $loc['lat'], 7),
            'province' => (string) ($comp['province'] ?? ''),
            'city'     => (string) ($comp['city'] ?? ''),
            'district' => (string) ($comp['district'] ?? ''),
            'adcode'   => preg_replace('/\D/', '', (string) ($ad['adcode'] ?? '')),
            'provider' => 'qq',
        ];
    }

    /**
     * 高德正向地理编码
     *
     * `geocodes[0].location` 同样是「经度,纬度」，原生 GCJ02；省市区/ adcode 一次返回。
     *
     * @return array|null null = 网络层失败（不缓存），[] = 服务商报错
     */
    protected static function geocodeAmap(string $address, string $city, string $key): ?array
    {
        $query = [
            'key'     => $key,
            'address' => $address,
        ];
        if ($city !== '') {
            $query['city'] = $city;
        }
        $json = self::fetch('https://restapi.amap.com/v3/geocode/geo', $query);

        return $json === null ? null : self::parseGeocodeAmap($json);
    }

    /**
     * 解析高德地理编码报文
     *
     * @return array{lng: float, lat: float, province: string, city: string, district: string, adcode: string, provider: string}|array{}
     */
    public static function parseGeocodeAmap(array $json): array
    {
        if ((string) ($json['status'] ?? '') !== '1') {
            Log::record(
                '[lbs] 高德地理编码失败 status=' . ($json['status'] ?? '') . ' info=' . ($json['info'] ?? ''),
                'warning'
            );
            self::$lastGeoError = [
                'status'  => (int) ($json['status'] ?? -1),
                'message' => (string) ($json['info'] ?? ''),
            ];

            return [];
        }
        $geocodes = is_array($json['geocodes'] ?? null) ? $json['geocodes'] : [];
        $first    = is_array($geocodes[0] ?? null) ? $geocodes[0] : [];
        $loc      = self::amapText($first['location'] ?? '');
        if ($loc === '') {
            return [];
        }
        $parts = explode(',', $loc);
        if (count($parts) !== 2) {
            return [];
        }
        $lng = (float) trim($parts[0]);
        $lat = (float) trim($parts[1]);
        if (!GeoCoord::isValidLngLat($lng, $lat)) {
            return [];
        }

        return [
            'lng'      => round($lng, 7),
            'lat'      => round($lat, 7),
            'province' => self::amapText($first['province'] ?? ''),
            'city'     => self::amapText($first['city'] ?? ''),
            'district' => self::amapText($first['district'] ?? ''),
            'adcode'   => preg_replace('/\D/', '', self::amapText($first['adcode'] ?? '')),
            'provider' => 'amap',
        ];
    }

    /**
     * 高德行政区字段安全转字符串
     *
     * 直辖市返回的 `city` 可能是空数组，`(string)` 直接转会告警，这里统一收敛为空串，
     * 由调用方按「市级为空则用省名兜底」的既有规则处理。
     *
     * @param mixed $value
     */
    protected static function amapText($value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_scalar($value)) {
            return (string) $value;
        }

        return '';
    }

    /**
     * 百度正向地理编码
     *
     * `ret_coordtype=gcj02ll` 让百度直接返回 GCJ02，省一次换算。
     *
     * @return array|null null = 网络层失败（不缓存），[] = 服务商报错
     */
    protected static function geocodeBaidu(string $address, string $city, string $key): ?array
    {
        $query = [
            'address'        => $address,
            'output'         => 'json',
            'ret_coordtype'  => 'gcj02ll',
            'ak'             => $key,
        ];
        if ($city !== '') {
            $query['city'] = $city;
        }
        $json = self::fetch('https://api.map.baidu.com/geocoding/v3/', $query);

        return $json === null ? null : self::parseGeocodeBaidu($json);
    }

    /**
     * 解析百度地理编码报文（只保证坐标，省市区留空由调用方用字典兜底）
     *
     * @return array{lng: float, lat: float, province: string, city: string, district: string, adcode: string, provider: string}|array{}
     */
    public static function parseGeocodeBaidu(array $json): array
    {
        if ((int) ($json['status'] ?? -1) !== 0) {
            Log::record(
                '[lbs] 百度地理编码失败 status=' . ($json['status'] ?? '') . ' msg=' . ($json['message'] ?? ''),
                'warning'
            );
            self::$lastGeoError = [
                'status'  => (int) ($json['status'] ?? -1),
                'message' => (string) ($json['message'] ?? ''),
            ];

            return [];
        }
        $loc = (array) ($json['result']['location'] ?? []);
        if (!isset($loc['lng'], $loc['lat'])) {
            return [];
        }

        return [
            'lng'      => round((float) $loc['lng'], 7),
            'lat'      => round((float) $loc['lat'], 7),
            'province' => '',
            'city'     => '',
            'district' => '',
            'adcode'   => '',
            'provider' => 'baidu',
        ];
    }

    /**
     * 发起 GET 请求并解析 JSON
     *
     * @return array|null 解析成功返回数组；网络错误、超时、非 JSON 一律 null（不缓存）
     */
    protected static function fetch(string $base, array $query): ?array
    {
        $url = $base . '?' . http_build_query($query);
        if (!function_exists('curl_init')) {
            Log::record('[lbs] 未安装 curl 扩展，位置服务不可用', 'warning');

            return null;
        }

        $http = Transport::send([
            'url' => $url,
            'method' => 'GET',
            'connect_timeout_ms' => self::REVERSE_CONNECT_MS,
            'timeout_ms' => self::REVERSE_TIMEOUT_MS,
            'verify_ssl' => true,
            'user_agent' => 'MuuCmf-lbs/1.0',
        ]);

        if ($http->errno !== 0 || $http->body === '') {
            Log::record('[lbs] 位置服务请求失败 errno=' . $http->errno . ' err=' . $http->error, 'warning');

            return null;
        }

        $json = json_decode($http->body, true);

        return is_array($json) ? $json : null;
    }

    /**
     * 读缓存（缓存不可用时按未命中处理）
     */
    protected static function cacheGet(string $key)
    {
        try {
            return Cache::get($key);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * 写缓存（失败静默：缓存只是省额度的手段，不是正确性依赖）
     */
    protected static function cacheSet(string $key, array $value, int $ttl): void
    {
        try {
            Cache::set($key, $value, $ttl);
        } catch (\Throwable $e) {
            // 忽略
        }
    }
}
