<?php

namespace app\common\service\lbs;

/**
 * 地理坐标纯函数
 *
 * 只做"坐标解析 / 坐标系换算 / 距离 / 边界框"这类无 IO 的运算，便于脱离数据库与外网单测。
 * 外呼（逆地理、地理编码）在 {@see Lbs}，缓存与限流也在那边。
 *
 * 全站坐标口径（activity / local / reservation 统一）：
 *   point   恒为 GCJ02（国测局/"火星坐标"），入库字符串形如 "119.600000,39.900000"；
 *   lat/lng 恒为 GCJ02 派生列，由 point 解析写入，用于距离计算、城市归属与手机导航。
 *
 * 为什么不再是 BD09：百度是唯一吃 BD09 的一家，腾讯/高德/微信小程序/微信 JSSDK
 * 全部吃 GCJ02。此前 point 存 BD09 等于让"多数派"每次都要换算一次，而换算点越多
 * 越容易只改一处（三份数据漂移的根源）。现在 BD09 只在「给百度底图渲染」时由服务端
 * 临时算一次（见 {@see self::bd09PointOf()}），入库数据里不存在 BD09。
 *
 * 换算公式与 admin_front_end/src/shared/utils/coordinate.ts 完全一致（近似公式，误差米级）。
 */
final class GeoCoord
{
    /** 百度坐标偏移常数，等价于 M_PI * 3000.0 / 180.0 */
    const X_PI = 52.35987755982988;

    /** 纬度 1 度对应米数（球面近似，用于边界框） */
    const METERS_PER_LAT = 111000.0;

    /** 地球半径（WGS84 长半轴，米）：PHP haversine 与 SQL ST_Distance_Sphere 必须同源 */
    const EARTH_RADIUS = 6378138;

    /**
     * 经纬度是否在合法范围
     */
    public static function isValidLngLat(float $lng, float $lat): bool
    {
        if (!is_finite($lng) || !is_finite($lat)) {
            return false;
        }

        return $lng >= -180 && $lng <= 180 && $lat >= -90 && $lat <= 90;
    }

    /**
     * 坐标是否为空值
     *
     * "0,0" 是地图选点组件未取值时的常见脏数据，与空等价。
     */
    public static function isBlank(float $lng, float $lat): bool
    {
        return abs($lng) < 0.000001 && abs($lat) < 0.000001;
    }

    /**
     * 百度坐标（BD09）转国测局坐标（GCJ02）
     *
     * @return array{lng: float, lat: float}
     */
    public static function bd09ToGcj02(float $lng, float $lat): array
    {
        $x = $lng - 0.0065;
        $y = $lat - 0.006;
        $z = sqrt($x * $x + $y * $y) - 0.00002 * sin($y * self::X_PI);
        $theta = atan2($y, $x) - 0.000003 * cos($x * self::X_PI);

        return [
            'lng' => $z * cos($theta),
            'lat' => $z * sin($theta),
        ];
    }

    /**
     * 国测局坐标（GCJ02）转百度坐标（BD09）
     *
     * @return array{lng: float, lat: float}
     */
    public static function gcj02ToBd09(float $lng, float $lat): array
    {
        $z = sqrt($lng * $lng + $lat * $lat) + 0.00002 * sin($lat * self::X_PI);
        $theta = atan2($lat, $lng) + 0.000003 * cos($lng * self::X_PI);

        return [
            'lng' => $z * cos($theta) + 0.0065,
            'lat' => $z * sin($theta) + 0.006,
        ];
    }

    /**
     * 解析 "经度,纬度" 字符串（不换算坐标系）
     *
     * @param mixed $point 形如 "119.600000,39.900000"
     * @return array{lng: float, lat: float}|null 空值/脏值/越界返回 null
     */
    public static function parsePoint($point): ?array
    {
        if (!is_string($point) || $point === '') {
            return null;
        }
        $parts = array_map('trim', explode(',', $point));
        if (count($parts) < 2 || !is_numeric($parts[0]) || !is_numeric($parts[1])) {
            return null;
        }
        $lng = (float) $parts[0];
        $lat = (float) $parts[1];
        // 任一维为 0 视为未取值：地图组件失败时常只回填一维 0，
        // 若按合法坐标处理会得到赤道/本初子午线上的假点。
        if (abs($lng) < 0.000001 || abs($lat) < 0.000001 || !self::isValidLngLat($lng, $lat)) {
            return null;
        }

        return ['lng' => $lng, 'lat' => $lat];
    }

    /**
     * 从 `point` 解析出 GCJ02 坐标
     *
     * 新口径下 `point` 本身就是 GCJ02，所以这里只做解析与 7 位取整，**不做任何换算**。
     * 需要给百度底图渲染时用 {@see self::bd09PointOf()}，不要在这里引入分支：
     * 一旦本方法带坐标系参数，调用点就会各自传默认值，等于把口径问题重新摊回各处。
     *
     * @param mixed $point "经度,纬度"（GCJ02）
     * @return array{lat: float|null, lng: float|null} 非法/空值返回双 null
     */
    public static function latLngOfPoint($point): array
    {
        $empty = ['lat' => null, 'lng' => null];
        $parsed = self::parsePoint($point);
        if ($parsed === null) {
            return $empty;
        }

        return [
            'lat' => round($parsed['lat'], 7),
            'lng' => round($parsed['lng'], 7),
        ];
    }

    /**
     * GCJ02 坐标 → 入库 `point` 字符串
     *
     * @param float $lat 纬度
     * @param float $lng 经度
     */
    public static function pointOfGcj(float $lat, float $lng): string
    {
        return self::formatPoint($lng, $lat);
    }

    /**
     * GCJ02 的 `point` → 百度底图用的 BD09 `point` 字符串
     *
     * 只给 `MapProvider::view()` 这类"渲染前一步"用：BD09 是唯一的例外口径，
     * 且只存在于出参里，不落库。
     *
     * @param mixed $point "经度,纬度"（GCJ02）
     * @return string 空串表示坐标非法
     */
    public static function bd09PointOf($point): string
    {
        $parsed = self::parsePoint($point);
        if ($parsed === null) {
            return '';
        }
        $bd = self::gcj02ToBd09($parsed['lng'], $parsed['lat']);

        return self::formatPoint($bd['lng'], $bd['lat']);
    }

    /**
     * 把「其实是 BD09」的 `point` 纠成 GCJ02 `point`
     *
     * 只用于两类场景：迁移历史数据（`lbs:to-gcj02`）、`--legacy` 修"选点组件当年直存 BD09"的记录。
     * 调用方必须先有证据（偏差达 600~950m，或已知该批数据来自百度选点），
     * 猜错会把偏移放大一倍。
     *
     * @param mixed $point "经度,纬度"（实际是 BD09）
     * @return string 空串表示坐标非法
     */
    public static function gcjPointOfBd09($point): string
    {
        $parsed = self::parsePoint($point);
        if ($parsed === null) {
            return '';
        }
        $gcj = self::bd09ToGcj02($parsed['lng'], $parsed['lat']);

        return self::formatPoint($gcj['lng'], $gcj['lat']);
    }

    /**
     * 格式化入库字符串（6 位小数，与前端 formatPoint 一致）
     */
    public static function formatPoint(float $lng, float $lat): string
    {
        return sprintf('%.6F,%.6F', $lng, $lat);
    }

    /**
     * 入库前的坐标清洗：非法/半 0/越界一律收敛为空串，合法值统一成 6 位小数
     *
     * 前端、第三方对接、SQL 修数都可能把 "0,0"、"116.4,0"、乱码塞进 point。
     * 这些值一旦入库，C 端导航会落到几内亚湾，表现为"打开地图定位完全不对"；
     * 这里在写库前统一拦掉。
     *
     * @param mixed $point "经度,纬度"（GCJ02）
     * @return string 可用坐标返回规范化字符串，否则空串
     */
    public static function normalizePoint($point): string
    {
        $parsed = self::parsePoint(is_string($point) ? trim($point) : $point);
        if ($parsed === null) {
            return '';
        }

        return self::formatPoint($parsed['lng'], $parsed['lat']);
    }

    /**
     * 球面距离（米）
     *
     * 与 local controller/api/Store::distance() 同一套 haversine，保留两位小数，
     * 保证"列表算距离"和"详情算距离"结果一致。
     *
     * 地球半径取 {@see self::EARTH_RADIUS}（6378138，WGS84 长半轴）。注意 MySQL 的
     * ST_Distance_Sphere 默认半径是 6370986，同一对点会比这里小 0.11%（10km 差约 11m）。
     * 两处同时用于半径筛选时必须显式对齐（SQL 侧引用同一常量，见 local\service\Nearby）：
     *   ST_Distance_Sphere(POINT(lng,lat), POINT(lng2,lat2), 6378138)
     * 否则「SQL 粗筛在半径内、PHP 精算刚好超出」的门店会在边界上忽隐忽现。
     */
    public static function haversine(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earth = (float) self::EARTH_RADIUS;
        $radLat1 = deg2rad($lat1);
        $radLat2 = deg2rad($lat2);
        $a = $radLat1 - $radLat2;
        $b = deg2rad($lng1) - deg2rad($lng2);
        $s = 2 * asin(sqrt(pow(sin($a / 2), 2) + cos($radLat1) * cos($radLat2) * pow(sin($b / 2), 2)));

        return round($s * $earth, 2);
    }

    /**
     * 距离文案（与 C 端现有 distance_str 口径一致：<1km 取整米，否则 1 位小数公里）
     */
    public static function distanceText(float $meters): string
    {
        return $meters < 1000
            ? round($meters) . 'm'
            : sprintf('%.1fkm', $meters / 1000);
    }

    /**
     * 圆的外接矩形（用于 SQL 粗筛，避免全表算距离）
     *
     * 经度方向按当前纬度的余弦伸缩：越靠北，1 度经度对应的米数越少，否则边界框会漏店。
     *
     * @param float $radiusKm 半径（公里），<=0 返回 null（表示不粗筛）
     * @return array{min_lat: float, max_lat: float, min_lng: float, max_lng: float}|null
     */
    public static function boundingBox(float $lat, float $lng, float $radiusKm): ?array
    {
        if ($radiusKm <= 0 || !self::isValidLngLat($lng, $lat)) {
            return null;
        }
        $dLat = $radiusKm * 1000 / self::METERS_PER_LAT;
        $cos = max(cos(deg2rad($lat)), 0.01);
        $dLng = $radiusKm * 1000 / (self::METERS_PER_LAT * $cos);

        return [
            'min_lat' => round($lat - $dLat, 6),
            'max_lat' => round($lat + $dLat, 6),
            'min_lng' => round($lng - $dLng, 6),
            'max_lng' => round($lng + $dLng, 6),
        ];
    }
}
