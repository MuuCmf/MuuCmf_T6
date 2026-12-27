<?php

namespace app\admin\controller;

use think\facade\Cache;
use app\common\model\Member as CommonMember;

class Common extends Admin
{
    /* 退出登录 */
    public function logout()
    {
        if (is_login()) {
            $commonMemberModel = new CommonMember;
            $commonMemberModel->logout(is_login());
            return $this->success('退出成功', '', url('ucenter/common/login'));
        } else {
            return $this->error('已退出登录');
        }
    }

    /**
     * 清理缓存 clear cache
     *
     * 不能直接调用 Cache::clear()：Redis 驱动底层是 flushDB()，会清空整个 Redis 库，
     * 连同 Session、队列任务、JWT 黑名单一起删除，导致所有在线用户掉线。
     * 改为扫描并删除业务缓存键，保留登录态及基础设施数据。
     *
     * @return \think\Response
     */
    public function clearCache()
    {
        // 清理业务缓存
        $res = $this->clearBusinessCache();

        // 清理运行目录
        $runtime_path = root_path() . 'runtime/';
        clear_directory($runtime_path);

        if ($res) return $this->success('缓存清理成功');
        return $this->error('缓存清理失败');
    }

    /**
     * 选择性清理业务缓存，保留 Session、Session 锁、队列任务与 JWT 黑名单
     *
     * @return bool 清理成功返回 true
     */
    protected function clearBusinessCache(): bool
    {
        $store   = Cache::store();
        $handler = $store->handler();

        // 仅 Redis 驱动（phpredis 扩展）支持按 key 选择性清理；其它驱动沿用框架原逻辑
        if (!$store instanceof \think\cache\driver\Redis || !is_a($handler, 'Redis')) {
            return (bool) $store->clear();
        }

        // 缓存键前缀（config/cache.php 中配置，默认为空）
        $cachePrefix = $store->getCacheKey('');

        try {
            $iterator = null;
            $batch    = [];
            $batchMax = 500;

            while (true) {
                $keys = $handler->scan($iterator, '*', $batchMax);
                if (!is_array($keys)) {
                    break;
                }
                foreach ($keys as $key) {
                    if ($this->isProtectedCacheKey((string) $key, $cachePrefix)) {
                        continue;
                    }
                    $batch[] = $key;
                }
                if (count($batch) >= $batchMax) {
                    $handler->del($batch);
                    $batch = [];
                }
                if ((int) $iterator === 0) {
                    break;
                }
            }

            if (!empty($batch)) {
                $handler->del($batch);
            }
        } catch (\Throwable $e) {
            trace('[cache] clear business cache failed: ' . $e->getMessage(), 'error');
            return false;
        }

        return true;
    }

    /**
     * 判断缓存键是否属于必须保留的基础设施数据
     *
     * @param string $key         Redis 中的实际键名
     * @param string $cachePrefix 缓存驱动配置的键前缀
     * @return bool true-保留，不删除
     */
    protected function isProtectedCacheKey(string $key, string $cachePrefix): bool
    {
        // 去掉缓存前缀，还原业务写入时的原始键名
        $rawKey = $key;
        if ($cachePrefix !== '' && strpos($key, $cachePrefix) === 0) {
            $rawKey = substr($key, strlen($cachePrefix));
        }

        // 1. Session：session.prefix + 32 位 session id（见 think\Session\Store::setId）
        $sessionPrefix = (string) config('session.prefix', 'muucmf');
        if (preg_match('/^' . preg_quote($sessionPrefix, '/') . '[A-Za-z0-9]{32}$/', $rawKey)) {
            return true;
        }

        // 2. Session 互斥锁：session.prefix + '_session_lock:' + session id（见 SessionInit）
        if (strpos($rawKey, $sessionPrefix . '_session_lock:') === 0) {
            return true;
        }

        // 3. 队列任务：think-queue Redis 连接器的键名形如 {queues:default}、{queues:default}:delayed
        if (strpos($rawKey, '{queues:') === 0) {
            return true;
        }

        // 4. JWT 黑名单：键名即 payload.jti，为 md5 生成的 32 位十六进制字符串
        if (preg_match('/^[a-f0-9]{32}$/', $rawKey)) {
            return true;
        }

        return false;
    }
}
