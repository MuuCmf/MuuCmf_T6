<?php

namespace app\common\service;

/**
 * 地区字典（4 位行政区划码 ↔ 省名 / 城市名）—— 框架级通用数据
 *
 * 数据源：`php_server/data/city/city.php`，由
 * `admin_front_end/scripts/gen-region-city-dict.cjs` 从地区树
 * `admin_front_end/src/shared/data/region/{province,city}.ts` 生成，与前端同源，
 * 保证前后台编码口径一致（城市 value 即 4 位行政区划码）。
 *
 * 为什么放在系统级 `data/` 而不是某个模块目录：
 * 城市编码是跨模块的基础数据——activity 的同城活动、local 的门店服务范围、
 * reservation 的可预约城市都要用同一套码；放模块目录一旦整目录升级就会被带走，
 * 也容易各模块各存一份、口径慢慢跑偏。
 *
 * 本类只负责"数据加载 + 基础查询"。场景化逻辑（例如 IP 地域串解析）留在各模块
 * 自己的服务里，如 `app\common\service\lbs\IpRegion::resolve()`。
 */
class RegionDict
{
    /** 数据文件（相对项目根目录） */
    const RELATIVE = 'data/city/city.php';

    /** 老位置，仅在数据文件尚未迁移时作兼容回退 */
    const LEGACY_RELATIVE = 'app/activity/data/city.php';

    /**
     * 省级行政区划前缀（含港澳台 66/67/68）
     *
     * 仅作为城市字典不可用时的兜底弱校验；正常情况下 {@see normalizeCode()}
     * 直接按城市字典判断。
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

    /** @var array{cities: array, alias: array}|null 进程内缓存，避免同一请求重复读文件 */
    protected static $data = null;

    /** @var string|null 实际命中的文件路径（null 表示还没解析过） */
    protected static $file = null;

    /**
     * 数据文件绝对路径；两处都不存在时返回空串（调用方按空字典降级，不阻断业务）
     */
    public static function path(): string
    {
        if (self::$file === null) {
            $root = self::root();
            $hit  = '';
            foreach ([self::RELATIVE, self::LEGACY_RELATIVE] as $relative) {
                $file = $root . str_replace('/', DIRECTORY_SEPARATOR, $relative);
                if (@is_file($file)) {
                    $hit = $file;
                    break;
                }
            }
            self::$file = $hit;
        }

        return self::$file;
    }

    /**
     * 读取字典；文件缺失或结构异常时退化为空字典
     * @return array{cities: array, alias: array}
     */
    public static function load(): array
    {
        if (self::$data === null) {
            $file = self::path();
            $raw  = $file !== '' ? require $file : [];
            if (!is_array($raw)) {
                $raw = [];
            }
            self::$data = [
                'cities' => is_array($raw['cities'] ?? null) ? $raw['cities'] : [],
                'alias'  => is_array($raw['alias'] ?? null) ? $raw['alias'] : [],
            ];
        }

        return self::$data;
    }

    /**
     * 元信息（后台展示 / 排障用）：版本、城市数、别名数、文件路径
     * @return array{version: string, count: int, alias: int, path: string}
     */
    public static function meta(): array
    {
        $file = self::path();
        $raw  = $file !== '' ? (require $file) : [];
        $data = self::load();

        return [
            'version' => is_array($raw) ? (string) ($raw['version'] ?? '') : '',
            'count'   => count($data['cities']),
            'alias'   => count($data['alias']),
            'path'    => $file,
        ];
    }

    /**
     * 全量城市：4 位码 => ['province','city','name','group']
     */
    public static function all(): array
    {
        return self::load()['cities'];
    }

    /**
     * 取单个城市信息，未命中返回空数组
     */
    public static function get(string $code): array
    {
        $code = trim($code);

        return $code === '' ? [] : (self::load()['cities'][$code] ?? []);
    }

    /**
     * 城市编码归一化
     *
     * 4 位数字 → 查城市字典；字典里没有的一律丢弃（不允许存"查无此城"的码）。
     * 字典文件缺失时退回省份前缀弱校验，不阻断同城功能。
     *
     * @param mixed $code 原始城市码
     * @return string 合法返回 4 位码，否则空串
     */
    public static function normalizeCode($code): string
    {
        if (!is_scalar($code)) {
            return '';
        }
        $code = trim((string) $code);
        if (!preg_match('/^\d{4}$/', $code)) {
            return '';
        }
        if (self::has($code)) {
            return $code;
        }
        if ((int) (self::meta()['count'] ?? 0) > 0) {
            return '';
        }

        return in_array(substr($code, 0, 2), self::PROVINCE_PREFIXES, true) ? $code : '';
    }

    /**
     * 城市是否存在
     */
    public static function has(string $code): bool
    {
        return self::get($code) !== [];
    }

    /**
     * 展示名：分组节点（市辖区/县/省直辖县级行政区划）已换成省名
     */
    public static function name(string $code): string
    {
        return (string) (self::get($code)['name'] ?? '');
    }

    /**
     * 是否为分组节点（展示名即省名，不代表真实城市）
     */
    public static function isGroup(string $code): bool
    {
        return (int) (self::get($code)['group'] ?? 0) === 1;
    }

    /**
     * 名称反查城市码
     *
     * @param string $name     城市名（可能带"市/地区/自治州"后缀，也可能是短名）
     * @param string $province 省名；给了就先拼"省+市"查，避免同名城市误判
     * @return string 4 位码，未命中返回空串
     */
    public static function codeOf(string $name, string $province = ''): string
    {
        $alias = self::load()['alias'];
        $name  = self::normalizeName($name);
        if ($name === '') {
            return '';
        }

        $province = self::normalizeName($province);
        if ($province !== '') {
            $full = $province . $name;
            if (!empty($alias[$full])) {
                return (string) $alias[$full];
            }
        }

        if (!empty($alias[$name])) {
            return (string) $alias[$name];
        }

        // 兼容逆地理/地址库返回的带行政后缀全称：如「台湾省 + 台北市」按「台湾台北」命中
        $shortName     = self::provinceKey($name);
        $provinceShort = $province !== '' ? self::provinceKey($province) : '';
        if ($provinceShort !== '' && $shortName !== '') {
            $shortFull = $provinceShort . $shortName;
            if (!empty($alias[$shortFull])) {
                return (string) $alias[$shortFull];
            }
        }
        if ($shortName !== '' && !empty($alias[$shortName])) {
            return (string) $alias[$shortName];
        }

        // 港澳台 adcode 与地区树不同源且字典拆分到片区，按省级归属兜底到首个片区
        $provinceFallback = [
            '香港' => '6701',
            '澳门' => '6801',
            '台湾' => '6601',
        ];
        $target = $provinceShort !== '' ? $provinceShort : $shortName;
        if (isset($provinceFallback[$target])
            && ($provinceShort === '' || $shortName === '' || $shortName === $provinceShort)) {
            return $provinceFallback[$target];
        }

        return '';
    }

    /**
     * 名称归一：去空白、去"中国"前缀，与生成脚本保持同一口径
     */
    public static function normalizeName(string $name): string
    {
        $name = str_replace([' ', '　', "\t"], '', trim($name));

        return preg_replace('/^中国/', '', $name) ?: '';
    }

    /**
     * 省份名归一：去空白/全角空格、去行政后缀，统一为短名
     *
     * 用于跨模块按省名比对（如运费模板配送地区与收货地址省份）：
     * 「台湾省 / 台湾」「香港特别行政区 / 香港」「内蒙古自治区 / 内蒙古」
     * 都归一到同一值，避免两侧省名口径不同导致匹配失败。
     *
     * @param string $name 省份名称（全称、简称或带空白的脏值）
     * @return string 归一后的短名；空输入返回空串
     */
    public static function provinceKey(string $name): string
    {
        $name = self::normalizeName($name);
        if ($name === '') {
            return '';
        }

        // 带民族名的自治区无法只靠去后缀归一，先走显式映射
        $map = [
            '内蒙古自治区' => '内蒙古',
            '广西壮族自治区' => '广西',
            '西藏自治区' => '西藏',
            '宁夏回族自治区' => '宁夏',
            '新疆维吾尔自治区' => '新疆',
            '香港特别行政区' => '香港',
            '澳门特别行政区' => '澳门',
            '台湾省' => '台湾',
        ];
        if (isset($map[$name])) {
            return $map[$name];
        }

        // 普通省份/直辖市：去掉行政后缀即可
        return (string) preg_replace('/(省|市|自治区|特别行政区)$/u', '', $name);
    }

    /**
     * 清空进程内缓存（数据文件被替换后，长驻进程需要主动失效）
     */
    public static function forget(): void
    {
        self::$data = null;
        self::$file = null;
    }

    /**
     * 项目根目录（web 与 CLI 都可用，结尾带分隔符）
     */
    protected static function root(): string
    {
        $root = function_exists('root_path') ? root_path() : dirname(__DIR__, 3) . DIRECTORY_SEPARATOR;

        return rtrim(str_replace('\\', '/', $root), '/') . '/';
    }
}