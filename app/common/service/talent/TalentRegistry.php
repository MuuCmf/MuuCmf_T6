<?php

namespace app\common\service\talent;

/**
 * 角色档案消费者注册表
 *
 * 与 contribution / follow 策略同构：约定命名空间 + 文件扫描，无中心登记表。
 * 注册键固定为**模块名**（= app 目录名），不再对应一份后台应用开关表。
 *
 * 不做请求级缓存：常驻进程里静态缓存会长期不失效；消费者只在真正取数时解析一次。
 */
class TalentRegistry
{
    /** @var array<string, TalentConsumerInterface> 显式注册（进程内，仅测试/特殊场景使用） */
    protected static array $registered = [];

    /**
     * 约定实现类名
     */
    public static function consumerClass(string $module): string
    {
        return 'app\\' . $module . '\\service\\TalentConsumer';
    }

    /**
     * 解析单个模块的消费者；未实现/不合规返回 null
     */
    public static function resolve(string $module): ?TalentConsumerInterface
    {
        $module = strtolower(trim($module));
        if ($module === '' || !preg_match('/^[a-z][a-z0-9_]*$/', $module)) {
            return null;
        }

        $class = self::consumerClass($module);
        if (!class_exists($class)) {
            return null;
        }

        try {
            $consumer = new $class();
        } catch (\Throwable $e) {
            trace('talent consumer init failed: ' . $module . ' ' . $e->getMessage(), 'error');

            return null;
        }

        return $consumer instanceof TalentConsumerInterface ? $consumer : null;
    }

    /**
     * 显式注册（同 key 覆盖自动发现）
     */
    public static function register(string $module, TalentConsumerInterface $consumer): void
    {
        self::$registered[strtolower(trim($module))] = $consumer;
    }

    /**
     * 全部消费者
     *
     * @return array<string, TalentConsumerInterface> 模块名 => 消费者
     */
    public static function all(): array
    {
        $consumers = [];
        // __DIR__ 是 app/common/service/talent，往上三级即 app
        $appPath = str_replace('\\', '/', dirname(__DIR__, 3));

        foreach (glob($appPath . '/*/service/TalentConsumer.php') ?: [] as $file) {
            // app/{module}/service/TalentConsumer.php → {module}
            $module = basename(dirname($file, 2));
            if ($module === '' || $module === 'talent' || $module === 'common') {
                continue;
            }
            $consumer = self::resolve($module);
            if ($consumer !== null) {
                $consumers[$module] = $consumer;
            }
        }

        return array_merge($consumers, self::$registered);
    }

    /**
     * 取单个消费者
     */
    public static function get(string $module): ?TalentConsumerInterface
    {
        $module = strtolower(trim($module));
        if ($module === '') {
            return null;
        }

        return self::all()[$module] ?? null;
    }

    /**
     * 已接入的模块名列表
     */
    public static function keys(): array
    {
        return array_keys(self::all());
    }

    /**
     * 是否已接入
     */
    public static function has(string $module): bool
    {
        return self::get($module) !== null;
    }
}
