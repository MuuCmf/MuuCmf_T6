<?php

namespace app\common\service\lbs;

/**
 * 坐标一致性体检（纯函数，无 IO）
 *
 * 业务对象（活动、门店、预约门店）的坐标都有三份数据：`point`（GCJ02 原值）、
 * `lat`/`lng`（GCJ02 派生列）、`city_code`。三者的写入路径不同（后台选点、保存时派生、
 * 回填命令、SQL 修数），一旦某条路径只改了一份，就会出现「标注点在该在的地方、
 * 导航却到别处」这类难复现的错位。
 *
 * 这里只做能离线判定的部分：point 合法性 + point 与 lat/lng 的自洽性。
 * 判定边界（阈值均可由命令参数覆盖）：
 *   - 0 ~ threshold：自洽
 *   - threshold ~ 300m：`stale_geo`，多半是 point 改过、lat/lng 没跟上，可按 point 重算
 *   - > 300m：`coord_system`，BD09 与 GCJ02 的固有偏移是 600~950m，落在这个区间基本可判定
 *     `point` 还是老口径（BD09），**不能**"按 point 重算 lat/lng"（会把偏差固化成数据），
 *     正确修法是把 point 当 BD09 换成 GCJ02（{@see self::repairLegacyBd09()}）
 *
 * 注意：自洽只说明两份数据出自同一条路径，不能证明位置正确。位置本身的错误（地址填错、
 * 选点选到同名路）只能靠人工抽查，命令只能保证"同一行数据内部不打架"。
 *
 * 归属说明：原为 activity 模块私有能力，local 的门店坐标有同样的问题，
 * 故上提到 common 层；`app\activity\service\CoordAudit` 改为薄壳继承，调用点无需改动。
 */
class CoordAudit
{
    /** 同一份数据：point 与 lat/lng 偏差在阈值内 */
    const OK = 'ok';

    /** 没有 point（无法导航，只能人工补点或批量设城市） */
    const NO_POINT = 'no_point';

    /** point 非法（含 "0,0"、半 0、越界、乱码），C 端导航会落到几内亚湾 */
    const INVALID_POINT = 'invalid_point';

    /** point 合法但 lat/lng 为空（历史数据没跑过回填，进不了同城） */
    const MISSING_GEO = 'missing_geo';

    /** point 与 lat/lng 对不上，且偏差在坐标系偏移量级以内：按 point 重算即可 */
    const STALE_GEO = 'stale_geo';

    /** point 与 lat/lng 偏差达到坐标系偏移量级：point 疑似仍是老口径 BD09，需 `--legacy` 纠正 */
    const COORD_SYSTEM = 'coord_system';

    /** 默认自洽阈值（米）：6 位小数的精度误差 + 历史舍入都在米级 */
    const DEFAULT_THRESHOLD = 50.0;

    /** 坐标系不一致的判定下限（米）：BD09 与 GCJ02 在境内固定偏 600~950m */
    const COORD_SYSTEM_THRESHOLD = 300.0;

    /**
     * 状态 → 处置建议
     *
     * fixable：可按 point 重算 lat/lng（point 是权威值，只是派生列没跟上）
     * legacy ：point 本身可能是老口径 BD09，要按 `--legacy` 把 point 换成 GCJ02
     *
     * @return array<string, array{label: string, fixable: bool, legacy: bool, hint: string}>
     */
    public static function labels(): array
    {
        return [
            self::OK            => ['label' => '自洽', 'fixable' => false, 'legacy' => false, 'hint' => ''],
            self::NO_POINT      => ['label' => '无坐标', 'fixable' => false, 'legacy' => false, 'hint' => '后台重新选点，或用「批量设置城市」补归属'],
            self::INVALID_POINT => ['label' => '非法坐标', 'fixable' => false, 'legacy' => false, 'hint' => 'point 是脏值，C 端导航会落到 (0,0)，需后台重新选点'],
            self::MISSING_GEO   => ['label' => '未补经纬度', 'fixable' => true, 'legacy' => true, 'hint' => '按 point 解析 lat/lng 即可；若该批数据来自老百度选点，改用 --legacy'],
            self::STALE_GEO     => ['label' => '坐标过期', 'fixable' => true, 'legacy' => false, 'hint' => 'point 改过但 lat/lng 没重算，按 point 重算即可'],
            self::COORD_SYSTEM  => ['label' => '疑似仍是百度坐标', 'fixable' => false, 'legacy' => true, 'hint' => '偏差达 600~950m，point 大概还是 BD09，用 --legacy 换成 GCJ02（先小批抽查）'],
        ];
    }

    /**
     * 体检单条记录
     *
     * @param array<string, mixed> $row       含 point / lat / lng / id 的行
     * @param float                $threshold 自洽阈值（米）
     * @return array{
     *     status: string,
     *     point: string,
     *     lat: float|null,
     *     lng: float|null,
     *     expect: array{lat: float|null, lng: float|null},
     *     distance: float|null
     * }
     */
    public static function inspect(array $row, float $threshold = self::DEFAULT_THRESHOLD): array
    {
        $raw   = isset($row['point']) && is_string($row['point']) ? trim($row['point']) : '';
        $point = GeoCoord::normalizePoint($raw);
        $lat   = self::number($row['lat'] ?? null);
        $lng   = self::number($row['lng'] ?? null);

        $result = [
            'status'   => self::OK,
            'point'    => $point,
            'lat'      => $lat,
            'lng'      => $lng,
            'expect'   => ['lat' => null, 'lng' => null],
            'distance' => null,
        ];

        if ($raw === '') {
            $result['status'] = self::NO_POINT;

            return $result;
        }
        if ($point === '') {
            $result['status'] = self::INVALID_POINT;

            return $result;
        }

        // 新口径：point 就是 GCJ02 权威值，派生列必须与它一致（不再有 BD09 换算）
        $expect = GeoCoord::latLngOfPoint($point);
        $result['expect'] = $expect;

        if ($lat === null || $lng === null || abs($lat) < 0.000001 || abs($lng) < 0.000001) {
            // 半 0 / 全 0 与"未写入"等价：按缺失处理，--fix 会按 point 补齐
            $result['status'] = self::MISSING_GEO;

            return $result;
        }

        // expect 一定非 null：point 已通过 parsePoint
        $distance = GeoCoord::haversine($lat, $lng, (float) $expect['lat'], (float) $expect['lng']);
        $result['distance'] = $distance;

        if ($distance > self::COORD_SYSTEM_THRESHOLD) {
            $result['status'] = self::COORD_SYSTEM;

            return $result;
        }
        if ($distance > max(0.0, $threshold)) {
            $result['status'] = self::STALE_GEO;
        }

        return $result;
    }

    /**
     * 该状态是否可以用「按 point 重算 lat/lng」的方式自动修正
     */
    public static function fixable(string $status): bool
    {
        $labels = self::labels();

        return !empty($labels[$status]['fixable']);
    }

    /**
     * 「point 还是老口径 BD09」的纠正变换（纯函数，不写库）
     *
     * 迁移历史数据（`lbs:to-gcj02`）与 `--legacy` 共用：把库里被当作 BD09 使用的 point 换成 GCJ02，
     * 并用换算结果重写 lat/lng，让三份数据重新同源。
     *
     * 与 {@see self::repairFromPoint()} 的方向正好相反：那条是"point 可信、派生列重算"，
     * 这条是"point 的口径错了、要改 point 本身"。选错方向会把偏差放大成两倍。
     *
     * @param mixed $point 库里的 point（被当作 BD09）
     * @return array{point: string, lat: float, lng: float}|null 非法 point 返回 null
     */
    public static function repairLegacyBd09($point): ?array
    {
        $gcjPoint = GeoCoord::gcjPointOfBd09($point);
        if ($gcjPoint === '') {
            return null;
        }
        $parsed = GeoCoord::parsePoint($gcjPoint);

        return [
            'point' => $gcjPoint,
            'lat'   => round($parsed['lat'], 7),
            'lng'   => round($parsed['lng'], 7),
        ];
    }

    /**
     * 按 point 重算派生列（纯函数，不写库）
     *
     * 适用于「point 是新的、lat/lng 没跟上」：point 不做任何换算，直接解析成 lat/lng。
     *
     * @param mixed $point 库里的 point（GCJ02）
     * @return array{point: string, lat: float, lng: float}|null 非法 point 返回 null
     */
    public static function repairFromPoint($point): ?array
    {
        $point = GeoCoord::normalizePoint($point);
        if ($point === '') {
            return null;
        }
        $parsed = GeoCoord::parsePoint($point);

        return [
            'point' => $point,
            'lat'   => round($parsed['lat'], 7),
            'lng'   => round($parsed['lng'], 7),
        ];
    }

    /**
     * 该状态是否可以用 `--legacy`（把 point 当 BD09 换成 GCJ02）修正
     *
     * 只有「疑似仍是百度坐标」可直接判定；「未补经纬度」也可以，但那属于"假设这批数据
     * 来自老百度选点"，所以命令里要求显式 `--legacy` 才动，默认只按 point 解析补列。
     * 无坐标、非法坐标没有可信位置，任何自动修法都是猜。
     */
    public static function coordSystemFixable(string $status): bool
    {
        $labels = self::labels();

        return !empty($labels[$status]['legacy']);
    }

    /**
     * 状态中文名
     */
    public static function label(string $status): string
    {
        $labels = self::labels();

        return $labels[$status]['label'] ?? $status;
    }

    /**
     * 把数据库里的 DECIMAL 字符串/DECIMAL 值转成 float|null
     *
     * @param mixed $value
     */
    private static function number($value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_numeric($value)) {
            return null;
        }

        $number = (float) $value;

        return is_finite($number) ? $number : null;
    }
}
