<?php
namespace app\common\service\lbs;

use app\common\service\RegionDict;

/**
 * IP 地域串 → 4 位城市码（行政区划解析）
 *
 * 数据本身已提升为**框架级通用数据** `php_server/data/city/city.php`，
 * 由 `admin_front_end/scripts/gen-region-city-dict.cjs` 从地区树生成，
 * 加载与基础查询走 `app\common\service\RegionDict`（`all/get/has/name/isGroup/codeOf/normalizeName`），
 * 其它模块需要同一套城市码时直接继承或调用 `RegionDict` 即可，不必各自再存一份。
 *
 * 本类只保留 IP 库特有的解析逻辑：
 * 1. IP 判城地域串解析（方案 §4.8(3)(4-a)）：IP 库只给名称，需要落到 4 位码；
 * 2. 省名归一与省 → 分组节点码映射（解析 IP 库 5 段串时用）。
 */
class IpRegion extends RegionDict
{
    /**
     * 解析 IP 库地域串并落到 4 位城市码（方案 §4.8(4-a)）
     *
     * 实测（v4 免费库，2026-11 数据）：字段是 **5 段** `国家|省份|城市|ISP|国家码`，
     * 例如 `中国|河北省|秦皇岛市|电信|CN`，与文档里按 6 段（含"区域"）写的格式不同，
     * 所以这里**不按下标取字段**，改为"先认省、再认省后一位市"的顺序匹配——
     * 按固定下标取会把 ISP 当成城市（实测 `中国|浙江省|杭州市|阿里|CN` 会被错判成阿里地区 5425）。
     *
     * 步骤：adcode 截码 → 认省 → 省后一位市反查 → 省名即城市名（直辖市/单城市省）→ 精确名兜底。
     *
     * @param string $region ip2region 原始地域串
     * @return array{city_code:string, province:string, city:string} 未命中时 city_code 为空串
     */
    public static function resolve(string $region): array
    {
        $none   = ['city_code' => '', 'province' => '', 'city' => ''];
        $region = trim($region);
        if ($region === '' || strpos($region, '0') === 0) {
            return $none;
        }

        $parts = self::cleanParts($region);
        if (empty($parts)) {
            return $none;
        }

        // 1. 带 6 位 adcode 的商用版数据：截前 4 位，字典里存在才算数
        foreach ($parts as $part) {
            if (preg_match('/^\d{6}$/', $part) === 1) {
                $code = substr($part, 0, 4);
                if (self::has($code)) {
                    return self::hit($code);
                }
            }
        }

        // 2. 认省：省名（含自治区/直辖市短名）与字典里的省对齐
        $provinceIndex = -1;
        $provinceName  = '';
        foreach ($parts as $i => $part) {
            $canonical = self::provinceOf($part);
            if ($canonical !== '') {
                $provinceIndex = $i;
                $provinceName  = $canonical;
                break;
            }
        }

        // 3. 认省成功：只看紧随其后的那段作为城市名（ISP、国家码都在后面，不会被误当城市）
        if ($provinceIndex >= 0) {
            $next = $parts[$provinceIndex + 1] ?? '';
            if ($next !== '' && !self::isGroupName($next)) {
                $code = self::codeOf($next, $provinceName);
                if ($code !== '' && self::has($code)) {
                    return self::hit($code);
                }
            }

            // 省名即城市名（直辖市、单城市省）：绝不因"只到省"就去猜省会
            $code = self::codeOf($provinceName);
            if ($code !== '' && self::has($code)) {
                return self::hit($code);
            }

            // 省直辖县级市（仙桃/潜江/天门…）：地区树把它们并进"省直辖县级行政区划"分组节点，
            // 该节点本身就是这个省里这类城市的唯一 4 位码，映射过去不会串城
            $groupCode = self::provinceGroupCode($provinceName);
            if ($groupCode !== '') {
                return self::hit($groupCode);
            }

            return $none;
        }

        // 4. 没认出省：只在"完整城市名精确命中"时接受，短名/别名一律不猜（`阿里` ≠ `阿里地区`）
        foreach ($parts as $part) {
            $code = self::codeOf($part);
            if ($code !== '' && self::name($code) === self::normalizeName($part)) {
                return self::hit($code);
            }
        }

        return $none;
    }

    /**
     * 省名归一：`内蒙古自治区`/`内蒙古` → `内蒙古`，用于和地区树的省名对齐
     */
    public static function provinceKey(string $name): string
    {
        $name = self::normalizeName($name);
        if ($name === '') {
            return '';
        }

        return str_replace(
            ['维吾尔自治区', '壮族自治区', '回族自治区', '自治区', '特别行政区', '省', '市'],
            '',
            $name
        );
    }

    /**
     * 省名 → 字典里的规范省名（`内蒙古` → `内蒙古自治区`），不是省返回空串
     */
    public static function provinceOf(string $name): string
    {
        $key = self::provinceKey($name);
        if ($key === '') {
            return '';
        }
        $map = self::provinceMap();

        return (string) ($map[$key] ?? '');
    }

    /**
     * 省名索引（懒加载一次）：归一省名 => 字典规范省名
     * @return array<string, string>
     */
    protected static function provinceMap(): array
    {
        static $map = null;
        if ($map !== null) {
            return $map;
        }
        $map = [];
        foreach (self::all() as $entry) {
            $province = (string) ($entry['province'] ?? '');
            $key      = self::provinceKey($province);
            if ($key !== '' && !isset($map[$key])) {
                $map[$key] = $province;
            }
        }

        return $map;
    }

    /**
     * 省名下唯一的分组节点码（"省直辖县级行政区划"），没有则返回空串
     */
    public static function provinceGroupCode(string $province): string
    {
        $province = trim($province);
        if ($province === '') {
            return '';
        }
        $map = self::groupMap();

        return (string) ($map[$province] ?? '');
    }

    /**
     * 分组节点索引（懒加载一次）：省名 => 分组节点 4 位码
     * @return array<string, string>
     */
    protected static function groupMap(): array
    {
        static $map = null;
        if ($map !== null) {
            return $map;
        }
        $map = [];
        foreach (self::all() as $code => $entry) {
            if ((int) ($entry['group'] ?? 0) !== 1) {
                continue;
            }
            $province = (string) ($entry['province'] ?? '');
            // 一个省只认"省直辖县级行政区划"这一种分组节点；直辖市的下级是"市辖区"，由省名反查已覆盖
            if ($province !== '' && (string) ($entry['city'] ?? '') === '省直辖县级行政区划') {
                $map[$province] = (string) $code;
            }
        }

        return $map;
    }

    /**
     * 地域串切分：去空、去 `0`/`-` 占位、去国家码与"中国"
     * @return string[]
     */
    protected static function cleanParts(string $region): array
    {
        $parts = [];
        foreach (explode('|', $region) as $part) {
            $part = self::cleanPart($part);
            if ($part === '' || in_array($part, ['中国', 'CN', 'cn'], true)) {
                continue;
            }
            $parts[] = $part;
        }

        return $parts;
    }

    /**
     * 命中结果（展示名优先用字典的 name：分组节点已换成省名）
     * @return array{city_code:string, province:string, city:string}
     */
    protected static function hit(string $code): array
    {
        $entry = self::get($code);

        return [
            'city_code' => $code,
            'province'  => (string) ($entry['province'] ?? ''),
            'city'      => self::name($code),
        ];
    }

    /**
     * 地域串里的占位值归一：`0`、`-`、空 → 空串
     */
    protected static function cleanPart(string $part): string
    {
        $part = trim($part);

        return in_array($part, ['', '0', '-', 'NULL', 'null'], true) ? '' : $part;
    }

    /**
     * 是否为地区树里的分组节点名（无城市区分度）
     */
    protected static function isGroupName(string $name): bool
    {
        return in_array(trim($name), ['市辖区', '县', '省直辖县级行政区划', '自治区直辖县级行政区划'], true);
    }
}
