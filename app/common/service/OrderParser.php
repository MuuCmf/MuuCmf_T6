<?php

namespace app\common\service;

use think\db\Raw;
use think\facade\Db;

/**
 * 列表排序解析（跨模块共用）
 *
 * 各模块原来各写一份 `$allow_fields` + `in_array($order_type, ['asc','desc'])`，
 * 结果三处同样的坑反复出现：
 *
 * 1. 白名单漏字段就静默降级：前端传 `f_view`（浏览量页签）不在名单里，
 *    悄悄变成按 id 排，用户点了没反应，日志里也看不到；
 * 2. 方向大小写敏感：前端 DIY 组件、小程序页签传的是 `ASC` / `DESC`，
 *    严格匹配小写时一律落到 `desc`，选了升序实际还是降序；
 * 3. 展示口径与排序口径不一致：列表展示 `view + f_view`，排序却按裸 `view`，
 *    数字大的反而排在后面，看起来就是"排序坏了"。
 *
 * 所以统一走这里：字段和方向都先归一，表达式由调用方用 map 提供（可以是
 * `(`view` + `f_view`)` 这种复合表达式），默认值兜底，绝不把前端原值拼进 SQL。
 *
 * 表达式里带括号或加号时不能直接交给 `order()`——TP 会按第一个空格切分，
 * 把 `(view` 当字段名并抛 `order express error`，因此这里统一返回 {@see Raw}。
 */
class OrderParser
{
    /**
     * 解析列表排序
     *
     * @param mixed  $field   前端传入的排序字段（未知值回落到 $default）
     * @param mixed  $type    前端传入的排序方向（asc/desc，大小写不敏感，其他值按 desc）
     * @param array  $map     字段 => SQL 表达式，如 ['view' => '(`view` + `f_view`)']；
     *                        表达式里的标识符要自带反引号或表别名前缀
     * @param string $default 默认字段，必须存在于 $map
     * @param string $prepend 仅在落到默认字段时前置的排序片段（用于"运营置顶"这类默认排序），
     *                        如 '`sort` DESC'；用户主动选了其他字段时不前置
     * @return Raw
     */
    public static function build($field, $type, array $map, string $default = 'id', string $prepend = ''): Raw
    {
        $field = self::normalizeField($field, $map, $default);
        $type  = self::normalizeType($type);

        $sql = $map[$field] . ' ' . $type;
        // 置顶只属于默认排序：用户主动选了浏览量/价格，就该以他的选择为准
        if ($prepend !== '' && $field === $default) {
            $sql = $prepend . ',' . $sql;
        }

        return new Raw($sql);
    }

    /**
     * 按数据表自动生成白名单后再解析排序
     *
     * 老代码里大量出现 `$order = $order_field . ' ' . $order_type;`：字段名和方向都直接拼进
     * SQL。字段不存在时 TP 会抛 `1054 Unknown column`（页面白屏），方向不校验时会被
     * `order()` 解析器拒掉抛 `order express error`。这类列表没必要逐个维护字段名单，
     * 直接用表结构当白名单即可——库里有的列就能排，没有的一律回落默认值。
     *
     * @param string $table       表名（不含前缀，如 'docs_library'）
     * @param mixed  $field       前端传入字段
     * @param mixed  $type        前端传入方向
     * @param array  $expressions 需要特殊口径的列，如 ['view' => '(`view` + `f_view`)']，
     *                            会覆盖同名列的默认表达式
     * @param string $default     默认字段（表里不存在时取第一列）
     * @param string $prepend     仅在默认排序时前置的片段
     * @param string $prefix      表别名前缀，如 'c.'（联表查询必须带，否则列名歧义）
     * @return Raw
     */
    public static function buildByTable(string $table, $field, $type, array $expressions = [], string $default = 'id', string $prepend = '', string $prefix = ''): Raw
    {
        $map = self::fieldMap($table, $prefix);
        foreach ($expressions as $key => $expr) {
            $map[strtolower($key)] = $expr;
        }

        if (empty($map)) {
            // 拿不到表结构（表不存在/连接异常）时退回最保守的排序，绝不拼前端原值
            return new Raw(($prepend !== '' ? $prepend . ',' : '') . $prefix . '`id` ' . self::normalizeType($type));
        }

        return self::build($field, $type, $map, $default, self::sanitizePrepend($prepend, $map));
    }

    /**
     * 校验置顶片段引用的列是否存在
     *
     * `$prepend` 是原样拼进 SQL 的片段，模块之间复制粘贴时很容易带上别的表的列名
     * （例如把 `sort` DESC 抄到没有 sort 列的 live_history 上），一调就是 1054 白屏。
     * 这里只校验「单列 + 方向」这种最常见形态，复杂表达式（带括号/函数/多段）原样放行，
     * 由调用方自己负责。
     *
     * @param string               $prepend 形如 '`sort` DESC'、'c.`role` ASC'
     * @param array<string,string> $map     表可排序字段表，空数组表示表结构不可用
     */
    private static function sanitizePrepend(string $prepend, array $map): string
    {
        $prepend = trim($prepend);
        if ($prepend === '' || empty($map)) {
            // 表结构拿不到时无从校验，保持原样，交给 buildByTable 的兜底分支
            return $prepend;
        }

        if (!preg_match('/^(?:`?[A-Za-z0-9_]+`?\.)?`?([A-Za-z0-9_]+)`?\s+(?:ASC|DESC)$/i', $prepend, $m)) {
            return $prepend;
        }

        return isset($map[strtolower($m[1])]) ? $prepend : '';
    }

    /**
     * 表可排序字段表（结构 + 惯例别名/合计）
     *
     * @param string $prefix 表别名前缀，如 'c.'
     * @return array<string,string>
     */
    public static function fieldMap(string $table, string $prefix = ''): array
    {
        $columns = self::tableColumns($table);
        if (empty($columns)) {
            return [];
        }

        // 前缀统一带点，调用方传 'c' 或 'c.' 都行
        $prefix = $prefix !== '' && substr($prefix, -1) !== '.' ? $prefix . '.' : $prefix;
        $quote = static function (string $column) use ($prefix): string {
            return $prefix . '`' . $column . '`';
        };

        $map = [];
        foreach ($columns as $column) {
            $map[$column] = $quote($column);
        }

        return self::applyConventions($map, $quote);
    }

    /**
     * 按全站惯例给表结构补两层语义
     *
     * 1. 别名：后台 DIY 组件统一给「浏览量」传 `views`，而表里的列叫 `view`，
     *    不补这层别名就会静默回落默认排序（组件里选了等于没选）；
     * 2. 合计：列表展示普遍是 `view + f_view` / `sales + f_sales`（各模块
     *    handling_view / handling_sales 都是这么算的），排序若只按裸列，
     *    数字大的反而排在后面。
     *
     * @param array<string,string> $map
     * @param callable             $quote 列名 → SQL 标识符
     * @return array<string,string>
     */
    private static function applyConventions(array $map, callable $quote): array
    {
        // 展示量这类「真实 + 虚拟」成对的列：表里同时有两列时，排序按合计走
        foreach (['view', 'sales', 'download', 'favorites', 'support', 'comment'] as $column) {
            $fake = 'f_' . $column;
            if (!isset($map[$column])) {
                continue;
            }
            if (isset($map[$fake])) {
                $expr = '(' . $quote($column) . ' + ' . $quote($fake) . ')';
                $map[$fake] = $expr;
            } else {
                $expr = $quote($column);
            }
            $map[$column] = $expr;
        }

        // 后台 DIY 组件统一给「浏览量」传 views，表里的列叫 view
        if (isset($map['view'])) {
            $map['views'] = $map['view'];
        }

        return $map;
    }

    /**
     * 表结构缓存：字段名列表，一次请求内只查一次
     *
     * @return string[]
     */
    public static function tableColumns(string $table): array
    {
        static $cache = [];
        if (isset($cache[$table])) {
            return $cache[$table];
        }

        $columns = [];
        try {
            foreach (Db::name($table)->getTableFields() as $column) {
                $column = strtolower((string) $column);
                if ($column !== '') {
                    $columns[] = $column;
                }
            }
        } catch (\Throwable $e) {
            $columns = [];
        }

        return $cache[$table] = $columns;
    }

    /**
     * 表结构缓存：字段名 => `字段`（不带别名前缀）
     *
     * @return array<string,string>
     */
    public static function tableMap(string $table): array
    {
        $map = [];
        foreach (self::tableColumns($table) as $column) {
            $map[$column] = '`' . $column . '`';
        }

        return $map;
    }

    /**
     * 排序字段归一：大小写不敏感 + 白名单，未知值返回 $default
     */
    public static function normalizeField($field, array $map, string $default = 'id'): string
    {
        $field = strtolower(trim((string) $field));
        if (!array_key_exists($field, $map)) {
            return array_key_exists($default, $map) ? $default : (string) array_key_first($map);
        }

        return $field;
    }

    /**
     * 排序方向归一：`ASC` / `asc` / ` asc ` 都认，其他一律 desc
     */
    public static function normalizeType($type): string
    {
        return strtolower(trim((string) $type)) === 'asc' ? 'ASC' : 'DESC';
    }

    /**
     * 带「恒前置」开关的排序解析，供仍按旧习惯直接 `order($order)` 的页面使用
     *
     * 注意必须返回 Raw：TP6 的 order() 只认 `字段 方向` 这种朴素串，遇到反引号
     * 或逗号列表会抛 `order express error`，所以这里不能退化成字符串。
     *
     * @param bool $prependAlways 置顶片段是否恒前置；true 用于「分组级别」这类
     *                            必须始终排在前面的字段（如成员角色 role、运营置顶 sort），
     *                            false 则只在默认排序时前置，与 buildByTable 一致
     */
    public static function sql(string $table, $field, $type, array $expressions = [], string $default = 'id', string $prepend = '', string $prefix = '', bool $prependAlways = false): Raw
    {
        // 恒前置分支会绕过 buildByTable 的判断，这里先按表结构把非法列剔掉
        $prepend = self::sanitizePrepend($prepend, self::fieldMap($table, $prefix));
        $sql = self::buildByTable($table, $field, $type, $expressions, $default, $prepend, $prefix)->getValue();
        if ($prependAlways && $prepend !== '' && strpos($sql, $prepend) !== 0) {
            $sql = $prepend . ',' . $sql;
        }

        return new Raw($sql);
    }
}