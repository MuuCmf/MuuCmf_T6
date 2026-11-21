<?php

namespace app\admin\controller;

use think\facade\Cache;
use think\facade\Db;

class Index extends Admin
{
    /** 控制台首屏数据缓存时长（秒），允许短暂延迟以降低数据库压力 */
    const CONSOLE_CACHE_TTL = 30;

    /** 系统信息缓存时长（秒），版本类信息基本不变 */
    const SYSTEM_INFO_CACHE_TTL = 86400;

    public function __construct()
    {
        parent::__construct();
    }

    /**
     * 控制台首页
     * @return \think\Response
     */
    public function index()
    {
        $result = $this->getConsoleData();

        // json response
        return $this->success('success', $result);
    }

    /**
     * 获取控制台数据（优先读缓存，fresh=1 时强制刷新）
     * @return array 统计数据、趋势数据与系统信息
     */
    private function getConsoleData()
    {
        $cacheKey = 'admin_console_index_data';
        if (!input('fresh')) {
            $cached = $this->cacheGet($cacheKey);
            if (is_array($cached)) {
                return $cached;
            }
        }

        $result = [
            'count' => $this->getUserCount(),
            'reg_member' => $this->getRegUser(),
            'action_log' => $this->getActionLog(),
            'system_info' => $this->getSystemInfo(),
        ];

        $this->cacheSet($cacheKey, $result, self::CONSOLE_CACHE_TTL);

        return $result;
    }

    /**
     * 获取顶部块统计数据
     * @return array 今日新增、今日登录、总用户、今日行为
     */
    private function getUserCount()
    {
        $t = time();
        $start = mktime(0, 0, 0, date("m", $t), date("d", $t), date("Y", $t));
        $end = mktime(23, 59, 59, date("m", $t), date("d", $t), date("Y", $t));

        // 会员三项指标用条件聚合一次取回：今日注册 / 今日登录 / 总用户
        $memberStat = Db::name('Member')
            ->where('status', 'in', [0, 1])
            ->field("COUNT(*) AS total_user,
                SUM(CASE WHEN status = 1 AND create_time >= {$start} AND create_time <= {$end} THEN 1 ELSE 0 END) AS today_user,
                SUM(CASE WHEN status = 1 AND last_login_time >= {$start} AND last_login_time <= {$end} THEN 1 ELSE 0 END) AS login_users")
            ->find();

        // 今日用户行为
        $today_action_log = Db::name('action_log')
            ->where('status', '=', 1)
            ->where('create_time', '>=', $start)
            ->where('create_time', '<=', $end)
            ->count();

        $count['today_user'] = (int)($memberStat['today_user'] ?? 0);
        $count['login_users'] = (int)($memberStat['login_users'] ?? 0);
        $count['total_user'] = (int)($memberStat['total_user'] ?? 0);
        $count['today_action_log'] = (int)$today_action_log;

        return $count;
    }

    /**
     * 最近N日用户增长
     * @return array 天数、日期标签与每日注册数
     */
    private function getRegUser()
    {
        $countDay = $this->getCountDay();
        $days = $this->buildDayRange($countDay);
        $data = $this->countByDay('Member', $days, 'status = 1');

        $regMemberResult = [
            'count_day' => $countDay,
            'data' => [
                'days' => array_column($days, 'label'),
                'data' => $data,
            ],
        ];

        return $regMemberResult;
    }

    /**
     * 最近N日用户行为数据
     * @return array 天数、日期标签与每日行为数
     */
    private function getActionLog()
    {
        $countDay = $this->getCountDay();
        $days = $this->buildDayRange($countDay);
        $data = $this->countByDay('action_log', $days, 'status = 1');

        return [
            'count_day' => $countDay,
            'days' => array_column($days, 'label'),
            'data' => $data,
        ];
    }

    /**
     * 读取统计天数配置
     * @return int 统计天数，非法配置回退为 10
     */
    private function getCountDay()
    {
        $countDay = (int)config('system.COUNT_DAY');

        return $countDay > 0 ? $countDay : 10;
    }

    /**
     * 构建按天统计的日期区间
     * @param int $countDay 统计天数
     * @return array 每天的日期键、展示标签与起止时间戳
     */
    private function buildDayRange(int $countDay)
    {
        $today = strtotime(date('Y-m-d', time()));
        $weekMap = [
            'Mon' => '周一',
            'Tue' => '周二',
            'Wed' => '周三',
            'Thu' => '周四',
            'Fri' => '周五',
            'Sat' => '周六',
            'Sun' => '周日'
        ];

        $days = [];
        for ($i = $countDay - 1; $i >= 0; $i--) {
            $start = $today - $i * 86400;
            $days[] = [
                'key' => date('Y-m-d', $start),
                'label' => date('m月d日 ', $start) . ($weekMap[date('D', $start)] ?? ''),
                'start' => $start,
                'end' => $start + 86399,
            ];
        }

        return $days;
    }

    /**
     * 按天聚合统计（单条 GROUP BY SQL，避免按天循环查询）
     * @param string $tableName 数据表名
     * @param array $days 日期区间
     * @param string $whereSql 附加的固定条件（字段均来自代码常量，无外部输入）
     * @return array 与 $days 顺序一致的每日数量
     */
    private function countByDay(string $tableName, array $days, string $whereSql)
    {
        $start = $days[0]['start'];
        $end = $days[count($days) - 1]['end'];
        $table = Db::name($tableName)->getTable();

        // 用「距区间起点的天数」分组，避免依赖 MySQL 与 PHP 的时区设置
        $rows = Db::query(
            "SELECT CAST(FLOOR((create_time - ?) / 86400) AS UNSIGNED) AS day_index, COUNT(*) AS total
             FROM `{$table}`
             WHERE {$whereSql} AND create_time >= ? AND create_time <= ?
             GROUP BY day_index",
            [$start, $start, $end]
        );

        $countMap = [];
        foreach ($rows as $row) {
            $countMap[(int)$row['day_index']] = (int)$row['total'];
        }

        // 缺失的日期补 0，保证与日期标签一一对应
        $result = [];
        for ($i = 0; $i < count($days); $i++) {
            $result[] = $countMap[$i] ?? 0;
        }

        return $result;
    }

    /**
     * 获取系统信息（缓存一天，缓存不可用时降级为实时探测）
     * @return array 系统信息
     */
    private function getSystemInfo()
    {
        $cacheKey = 'admin_console_system_info';
        $cached = $this->cacheGet($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $systemInfo = [
            // 获取操作系统
            'os' => PHP_OS,
            // 获取服务器软件信息
            'server_software' => $_SERVER['SERVER_SOFTWARE'] ?? '未知版本',
            // 获取MySQL版本号
            'mysql_version' => $this->getMysqlVersion(),
            // 获取Redis版本号
            'redis_version' => $this->getRedisVersion(),
            // 上传最大文件大小
            'upload_max_filesize' => ini_get('upload_max_filesize'),
            // PHP版本号
            'php_version' => phpversion(),
            // 系统版本号
            'version' => $this->version(),
        ];

        $this->cacheSet($cacheKey, $systemInfo, self::SYSTEM_INFO_CACHE_TTL);

        return $systemInfo;
    }

    /**
     * 获取 MySQL 版本号
     * @return string|null 版本号，查询失败返回 null
     */
    private function getMysqlVersion()
    {
        try {
            $version = Db::query("SELECT VERSION() as mysql_version")[0]['mysql_version'] ?? null;

            return $version;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * 获取 Redis 版本号
     * @return string|null 版本号，Redis 不可用时返回 null
     */
    public function getRedisVersion()
    {
        try {
            // 1. 获取Redis缓存连接实例（默认使用config/cache.php中的redis配置）
            $redis = Cache::store('redis')->handler();
            // 2. 执行INFO命令获取Redis详细信息（包含版本号）
            $info = $redis->info();
            // 3. 提取版本号（不同Redis版本key可能为redis_version或version）
            $version = $info['redis_version'] ?? $info['version'] ?? null;

            return $version;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * 读取缓存
     * @param string $key 缓存键
     * @return mixed 缓存值，缓存不可用时返回 null
     */
    private function cacheGet(string $key)
    {
        try {
            return Cache::get($key);
        } catch (\Throwable $e) {
            // 缓存服务不可用时降级为实时查询，不影响控制台展示
            return null;
        }
    }

    /**
     * 写入缓存
     * @param string $key 缓存键
     * @param mixed $value 缓存值
     * @param int $ttl 过期时间（秒）
     * @return void
     */
    private function cacheSet(string $key, $value, int $ttl)
    {
        try {
            Cache::set($key, $value, $ttl);
        } catch (\Throwable $e) {
            // 缓存写入失败不影响接口返回
        }
    }
}
