<?php

namespace app\common\middleware;

use app\common\service\Lock;
use Closure;
use think\App;
use think\Request;
use think\Response;
use think\Session;

/**
 * Session 初始化与持久化中间件（替代框架 \think\middleware\SessionInit）
 *
 * 框架默认实现存在两个竞态问题：
 * 1. 框架在响应发送（Response::send() 内含 fastcgi_finish_request）之后才在 end() 里保存 session，
 *    前端收到「登录成功」后，会话可能尚未落库，立刻发起的下一个请求会读到旧 session；
 * 2. cache 驱动的 session 是「整包读写」且无并发保护，同一 session 的只读并发请求
 *    （页面加载 AJAX、轮询、公告等）结束时的整包写回，会覆盖或删除其它请求（如登录）刚写入的 user_auth。
 *
 * 处理方式：
 * - 同一 session id 的请求用 Redis 互斥锁串行化：拿到锁之后再读取 session、执行业务、保存并释放；
 * - 在响应返回浏览器之前完成 session 保存，不再依赖 end()；
 * - 本次请求未改动 session 时只续期 TTL，不整包写回，避免无谓覆盖；
 * - 不实现 end()，避免释放锁后框架再次整包写回覆盖。
 */
class SessionInit
{
    /** 等锁超时（毫秒），超时降级放行，避免锁异常阻塞业务 */
    const LOCK_WAIT_MS = 3000;

    /** 轮询等锁间隔（毫秒） */
    const LOCK_RETRY_INTERVAL_MS = 20;

    /** 锁有效期（秒），兜底进程异常退出导致的死锁 */
    const LOCK_TTL = 15;

    /** @var App */
    protected $app;

    /** @var Session */
    protected $session;

    public function __construct(App $app, Session $session)
    {
        $this->app     = $app;
        $this->session = $session;
    }

    /**
     * Session 初始化
     * @param Request $request
     * @param Closure $next
     * @return Response
     */
    public function handle($request, Closure $next)
    {
        $varSessionId = $this->app->config->get('session.var_session_id');
        $cookieName   = $this->session->getName();

        if ($varSessionId && $request->request($varSessionId)) {
            $sessionId = $request->request($varSessionId);
        } else {
            $sessionId = $request->cookie($cookieName);
        }

        // 与 Store::setId() 保持一致：只有合法的 32 位字母数字才是已有会话
        $hasExistingSession = is_string($sessionId) && strlen($sessionId) === 32 && ctype_alnum($sessionId);

        if ($sessionId) {
            $this->session->setId($sessionId);
        }

        // 只对已有会话加锁：新访客的 session id 由本请求新生成，不存在同会话并发
        $lockKey = '';
        $locked  = false;
        if ($hasExistingSession) {
            $lockKey = $this->lockKey($this->session->getId());
            $locked  = $this->acquireLock($lockKey);
        }

        try {
            // 拿到锁之后再读取 session，确保读到的是前一个请求落库后的最新数据
            $this->session->init();
            $baseline = $this->session->all();

            $request->withSession($this->session);

            /** @var Response $response */
            $response = $next($request);

            $response->setSession($this->session);

            $this->persist($baseline);
        } catch (\Throwable $e) {
            // 异常路径与框架原行为保持一致：仍然保存一次，并确保锁释放
            try {
                $this->session->save();
            } catch (\Throwable $ignore) {
                // 保存失败不覆盖原始异常
            }
            if ($locked) {
                Lock::release($lockKey);
            }
            throw $e;
        }

        if ($locked) {
            Lock::release($lockKey);
        }

        $this->app->cookie->set($cookieName, $this->session->getId(), $this->session->getConfig('expire'));

        return $response;
    }

    /**
     * 持久化 session：
     * - 有改动（或存在 flash 数据需要轮转）时整包保存；
     * - 未改动时只续期 TTL，避免只读请求的整包写回覆盖其它请求刚写入的数据。
     *
     * @param array $baseline 请求开始（持锁读取）时的 session 快照
     * @return void
     */
    protected function persist(array $baseline): void
    {
        $current = $this->session->all();
        $dirty   = $current !== $baseline
            || $this->session->has('__flash__.__next__')
            || $this->session->has('__flash__.__current__');

        if ($dirty) {
            $this->session->save();
            return;
        }

        $this->refreshSessionTtl();
    }

    /**
     * 未改动 session 时仅续期 Redis TTL；非 Redis 驱动无法单独续期，沿用整体保存
     *
     * @return void
     */
    protected function refreshSessionTtl(): void
    {
        try {
            $storeName = $this->app->config->get('session.store') ?: $this->app->config->get('cache.default');
            $store     = $this->app->make('cache')->store($storeName);

            if (!$store instanceof \think\cache\driver\Redis) {
                $this->session->save();
                return;
            }

            $expire = (int) $this->app->config->get('session.expire', 1440);
            if ($expire <= 0) {
                return;
            }

            $prefix = (string) $this->app->config->get('session.prefix', '');
            $store->handler()->expire($store->getCacheKey($prefix . $this->session->getId()), $expire);
        } catch (\Throwable $e) {
            // 续期失败不影响本次请求；最坏情况是 session 到期后需重新登录
            trace('[session] refresh ttl failed: ' . $e->getMessage(), 'warning');
        }
    }

    /**
     * 等待获取同一 session 的互斥锁
     *
     * @param string $lockKey
     * @return bool true-已持有锁；false-等待超时降级放行（不持有锁，结束时不可释放）
     */
    protected function acquireLock(string $lockKey): bool
    {
        $deadline = microtime(true) + self::LOCK_WAIT_MS / 1000;
        do {
            if (Lock::acquire($lockKey, self::LOCK_TTL)) {
                return true;
            }
            usleep(self::LOCK_RETRY_INTERVAL_MS * 1000);
        } while (microtime(true) < $deadline);

        trace('[session] lock wait timeout: ' . $lockKey, 'warning');
        return false;
    }

    /**
     * 生成 session 锁键
     *
     * @param string $sessionId
     * @return string
     */
    protected function lockKey(string $sessionId): string
    {
        $prefix = (string) $this->app->config->get('session.prefix', 'muucmf');
        return $prefix . '_session_lock:' . $sessionId;
    }
}
