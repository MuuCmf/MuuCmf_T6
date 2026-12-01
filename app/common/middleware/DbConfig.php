<?php

namespace app\common\middleware;

use think\facade\App;
use think\facade\Config;
use think\facade\Cache;
use think\facade\Db;

class DbConfig
{
    /**
     * 配置缓存有效期（秒）
     *
     * 原实现 Cache::set 不带 TTL，是「永久缓存 + 只靠 delete 失效」。
     * 多节点漏删一次、或 delete 时缓存服务刚好不可用，那个节点就永远是旧配置且不会自愈。
     * 改为有限 TTL：即使漏了失效，最迟 5 分钟回到正确值。
     */
    protected const CACHE_TTL = 300;

    /** @var array 请求内兜底：缓存服务不可用时，同一请求内不重复查库 */
    protected static $requestFallback = [];

    public function handle($request, \Closure $next)
    {
        //获取数据库内配置数据
        if(strtolower(App('http')->getName())!='install'){
            //动态添加系统配置,非模块配置
            $sys_config = $this->loadConfig(request()->host() . '_MUUCMF_SYS_CONFIG_DATA', 'Config');
            if (!empty($sys_config)) {
                // 启用开发者模式
                if(($sys_config['DEVELOP_MODE'] ?? 0) == 1){
                    App::debug(true);
                }
                Config::set($sys_config,'system');
            }
            //动态更改app项目配置
            $app = Config::get('app');
            if(!empty($sys_config['DEFUALT_APP'] ?? '')){
                $app['default_app'] = $sys_config['DEFUALT_APP'];
                Config::set($app, 'app');
            }

            //动态添加扩展配置,非模块配置
            $ext_config = $this->loadConfig(request()->host() . '_MUUCMF_EXT_CONFIG_DATA', 'ExtendConfig');
            if (!empty($ext_config)) {
                Config::set($ext_config,'extend');
            }
        }

        return $next($request);
    }

    /**
     * 读取配置：缓存优先，缓存不可用时回落数据库，任何情况下都不抛异常
     *
     * 缓存是「加速层」不是「依赖层」：Redis 短时不可达时，这里必须继续把配置读出来，
     * 否则 mysql 还活着、页面却 500——单个缓存节点故障被放大成整站不可用。
     *
     * 数据库查询异常仍然向上抛出：连库失败是真的全站故障，静默降级成空配置会让
     * 「站点关闭」「鉴权」等开关失效，比报错更危险。
     *
     * @param string $cacheKey 缓存键（沿用原有 host + 常量名的口径）
     * @param string $table    配置表名（Config / ExtendConfig）
     * @return array
     */
    protected function loadConfig(string $cacheKey, string $table): array
    {
        $cached = self::cacheGet($cacheKey);
        if (!empty($cached)) {
            return $cached;
        }

        // 缓存不可用（或为空）时，同一请求内只查一次库
        if (array_key_exists($cacheKey, self::$requestFallback)) {
            return self::$requestFallback[$cacheKey];
        }

        $config = [];
        $data = Db::name($table)->where([['status', '=', 1]])->field('type,name,value')->select()->toArray();
        foreach ($data as $item) {
            $config[$item['name']] = self::parse($item['type'], $item['value']);
        }

        self::$requestFallback[$cacheKey] = $config;

        // 空结果不回写缓存：与原来「空数组视为未命中」的语义保持一致，避免把一次脏读固化 5 分钟
        if (!empty($config)) {
            self::cacheSet($cacheKey, $config);
        }

        return $config;
    }

    /**
     * 读缓存：不可用时返回 null，只记 warning
     *
     * @param string $key
     * @return array|null
     */
    protected static function cacheGet(string $key): ?array
    {
        try {
            $value = Cache::get($key);

            return is_array($value) ? $value : null;
        } catch (\Throwable $e) {
            trace('[dbconfig] cache get failed, fallback to db: ' . $e->getMessage(), 'warning');

            return null;
        }
    }

    /**
     * 写缓存：失败只记 warning，不影响本次请求
     *
     * @param string $key
     * @param array  $value
     * @return void
     */
    protected static function cacheSet(string $key, array $value): void
    {
        try {
            Cache::set($key, $value, self::CACHE_TTL);
        } catch (\Throwable $e) {
            trace('[dbconfig] cache set failed: ' . $e->getMessage(), 'warning');
        }
    }

    /**
     * 根据配置类型解析配置
     * @param  integer $type  配置类型
     * @param  string  $value 配置值
     */
    private static function parse($type, $value){
        switch ($type) {
            case 'entity': //解析成数组
                $array = preg_split('/[,;\r\n]+/', trim($value, ",;\r\n"));
                if(strpos($value,':')){
                    $value  = array();
                    foreach ($array as $val) {
                        list($k, $v) = explode(':', $val);
                        $value[$k]   = $v;
                    }
                }else{
                    $value =    $array;
                }
            break;
        }
        return $value;
    } 
}
