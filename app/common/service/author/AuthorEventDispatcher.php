<?php

namespace app\common\service\author;

use think\facade\Db;
use think\facade\Log;

/**
 * 角色用户领域事件分发
 *
 * 框架只广播事实（角色用户变更 / 删除），不感知任何具体业务应用；
 * 按约定扫描已安装应用下的 app\{app}\service\AuthorEventSubscriber，
 * 实现 AuthorEventSubscriberInterface 的实例即为订阅者。
 * 与 TradeEventDispatcher / FollowPolicyRegistry 的软依赖惯例一致，
 * 卸载应用后只是扫描不到订阅者，框架主流程不受影响。
 *
 * 触发点（均在写入成功之后、异常不影响主流程）：
 * - admin/controller/Role.php           edit / status / del
 * - creator/controller/admin/Author.php status / 审核
 * - talent/controller/admin/Talent.php  edit / status
 */
class AuthorEventDispatcher
{
    /** 框架核心应用不参与订阅扫描 */
    private const CORE_MODULES = ['admin', 'api', 'common', 'index', 'ucenter', 'channel'];

    /** @var array<string,AuthorEventSubscriberInterface>|null 请求级缓存 */
    private static $subscribers = null;

    /**
     * 角色用户创建 / 编辑 / 状态变更
     *
     * @param int[] $authorIds 受影响的 author 主键
     */
    public static function changed(array $authorIds, int $shopid = 0, int $status = 0): void
    {
        $authorIds = self::normalizeIds($authorIds);
        if (empty($authorIds)) {
            return;
        }

        self::dispatch('changed', [
            'shopid'     => $shopid,
            'author_ids' => $authorIds,
            'status'     => $status,
        ]);
    }

    /**
     * 角色用户删除（含软删 / 物理删）
     *
     * @param int[] $authorIds 受影响的 author 主键
     */
    public static function deleted(array $authorIds, int $shopid = 0): void
    {
        $authorIds = self::normalizeIds($authorIds);
        if (empty($authorIds)) {
            return;
        }

        self::dispatch('deleted', [
            'shopid'     => $shopid,
            'author_ids' => $authorIds,
        ]);
    }

    /**
     * 广播事件；单个订阅者异常不影响其它订阅者与写入主流程
     */
    private static function dispatch(string $type, array $payload): void
    {
        foreach (self::resolveSubscribers() as $app => $subscriber) {
            try {
                if ($type === 'changed') {
                    $subscriber->onAuthorChanged($payload);
                } else {
                    $subscriber->onAuthorDeleted($payload);
                }
            } catch (\Throwable $e) {
                Log::warning('[author] ' . $app . ' 处理 ' . $type . ' 失败，author_ids='
                    . implode(',', $payload['author_ids']) . '：' . $e->getMessage());
            }
        }
    }

    protected static function normalizeIds(array $ids): array
    {
        return array_values(array_unique(array_filter(array_map('intval', $ids), static fn ($id) => $id > 0)));
    }

    /**
     * 已安装应用中的订阅者列表
     *
     * @return array<string,AuthorEventSubscriberInterface>
     */
    private static function resolveSubscribers(): array
    {
        static $resolvedAt = 0;
        if (self::$subscribers !== null && time() - $resolvedAt < 30) {
            return self::$subscribers;
        }
        $resolvedAt = time();
        self::$subscribers = [];

        try {
            $rows = Db::name('module')->where('is_setup', 1)->field('name')->select()->toArray();
        } catch (\Throwable $e) {
            Log::warning('[author] 读取已安装应用失败：' . $e->getMessage());

            return self::$subscribers;
        }

        foreach ($rows as $row) {
            $app = strtolower(trim((string)($row['name'] ?? '')));
            if ($app === '' || in_array($app, self::CORE_MODULES, true)) {
                continue;
            }
            if (!preg_match('/^[a-z][a-z0-9_]*$/', $app)) {
                continue;
            }
            $class = 'app\\' . $app . '\\service\\AuthorEventSubscriber';
            if (!class_exists($class)) {
                continue;
            }
            try {
                $instance = new $class();
                if ($instance instanceof AuthorEventSubscriberInterface) {
                    self::$subscribers[$app] = $instance;
                }
            } catch (\Throwable $e) {
                Log::warning('[author] 实例化 ' . $app . ' 角色事件订阅者失败：' . $e->getMessage());
            }
        }

        return self::$subscribers;
    }

    /** 供安装/卸载应用或测试时清除请求级缓存 */
    public static function reset(): void
    {
        self::$subscribers = null;
    }
}
