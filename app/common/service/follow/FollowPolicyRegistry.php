<?php

namespace app\common\service\follow;

/**
 * 关注策略解析器
 *
 * 沿用 contribution / evaluate 两个目录的「约定命名空间 + 文件扫描」惯例：
 * 无中心登记表、无 DB 声明字段，模块卸载后策略自然消失，框架不需要知道任何模块名。
 *
 * 不做请求级缓存：常驻进程（queue / gateway worker）里静态缓存会长期不失效，
 * 配置改完不生效；关注动作是低频写操作，多扫一次目录的代价可以接受。
 */
class FollowPolicyRegistry
{
    /**
     * 约定实现类名
     */
    public static function policyClass(string $app): string
    {
        return 'app\\' . $app . '\\service\\FollowPolicy';
    }

    /**
     * 解析单个应用的关注策略；未实现/不合规返回 null
     */
    public static function resolve(string $app): ?FollowPolicyInterface
    {
        $app = strtolower(trim($app));
        // 应用名会拼进类名，仅接受合法标识符，避免任意类加载
        if ($app === '' || !preg_match('/^[a-z][a-z0-9_]*$/', $app)) {
            return null;
        }

        $class = self::policyClass($app);
        if (!class_exists($class)) {
            return null;
        }

        try {
            $policy = new $class();
        } catch (\Throwable $e) {
            return null;
        }

        return $policy instanceof FollowPolicyInterface ? $policy : null;
    }

    /**
     * 已实现关注策略的应用
     *
     * @return array<string, FollowPolicyInterface> 应用标识 => 策略
     */
    public static function all(): array
    {
        $policies = [];
        // __DIR__ 是 app/common/service/follow，往上三级即 app
        $appPath = str_replace('\\', '/', dirname(__DIR__, 3));

        foreach (glob($appPath . '/*/service/FollowPolicy.php') ?: [] as $file) {
            // app/{module}/service/FollowPolicy.php → {module}
            $app    = basename(dirname($file, 2));
            $policy = self::resolve($app);
            if ($policy !== null) {
                $policies[$app] = $policy;
            }
        }

        return $policies;
    }

    /**
     * 汇总判定：首个明确表态的策略决定结果，全部不表态则默认放行
     *
     * @param array $context shopid / uid / author_id
     * @return array{allowed: bool, message: string, by: string}
     */
    public static function decide(array $context = []): array
    {
        foreach (self::all() as $app => $policy) {
            try {
                $allowed = $policy->allows($context);
            } catch (\Throwable $e) {
                // 策略自身异常不阻断关注主流程（fail-open），但要留痕
                trace('follow policy failed: ' . $app . ' ' . $e->getMessage(), 'error');
                continue;
            }

            if ($allowed === null) {
                continue;
            }

            return [
                'allowed' => (bool)$allowed,
                'message' => $allowed ? '' : $policy->blockMessage(),
                'by'      => $app,
            ];
        }

        return ['allowed' => true, 'message' => '', 'by' => ''];
    }
}
