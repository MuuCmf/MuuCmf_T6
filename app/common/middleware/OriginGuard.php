<?php

declare(strict_types=1);

namespace app\common\middleware;

use Closure;
use think\Response;

/**
 * POST 同源校验（CSRF 基础防护）
 *
 * 只处理"浏览器跨站表单/脚本携带 Cookie 发起的写请求"这一类攻击面，不引入 token：
 *   - 非写方法（GET/HEAD/OPTIONS）直接放行
 *   - 带 Authorization 头的请求放行（JWT 由前端显式携带，浏览器不会自动附带）
 *   - 后台应用（admin）跳过，后台另有登录态与权限校验
 *   - 第三方回调路径白名单放行
 *   - 有 Origin 则比对 Origin.host，无 Origin 再看 Referer.host
 *   - Origin 与 Referer 都没有（App / 小程序 / 服务端调用）放行
 *
 * 默认 mode=log：只记录不拦截，观察误判后再切 block。
 *
 * @package app\common\middleware
 */
class OriginGuard
{
    public const MODE_LOG   = 'log';
    public const MODE_BLOCK = 'block';

    /**
     * @param mixed $request
     * @param string ...$params 第一个参数可指定配置键（默认 throttle.origin_guard），
     *                          便于某个模块用独立阈值/独立开关挂载本中间件
     * @return Response
     */
    public function handle($request, Closure $next, ...$params): Response
    {
        $configKey = (string) ($params[0] ?? 'throttle.origin_guard');
        $config = (array) config($configKey, []);

        if (empty($config['enabled'])) {
            return $next($request);
        }

        if (!$this->isWriteMethod((string) $request->method())) {
            return $next($request);
        }

        if ($this->isAdminApp()) {
            return $next($request);
        }

        if (!empty($config['skip_with_auth']) && $request->header('authorization')) {
            return $next($request);
        }

        $path = trim((string) $request->pathinfo(), '/');
        foreach ((array) ($config['path_whitelist'] ?? []) as $white) {
            $white = trim((string) $white, '/');
            if ($white !== '' && ($path === $white || strpos($path, $white . '/') === 0)) {
                return $next($request);
            }
        }

        [$source, $present] = $this->sourceHost($request);
        if (!$present) {
            // 无 Origin/Referer：App、小程序、服务端调用，不做同源要求
            return $next($request);
        }

        if ($this->isAllowedHost($request, $source, $config)) {
            return $next($request);
        }

        $detail = sprintf('origin_guard reject path=%s method=%s source=%s host=%s',
            $path, $request->method(), $source, $this->selfHost($request)
        );

        if (($config['mode'] ?? self::MODE_LOG) !== self::MODE_BLOCK) {
            trace($detail, 'warning');

            return $next($request);
        }

        trace($detail, 'error');

        $data = [
            'code' => 0,
            'msg'  => (string) ($config['msg'] ?? '非法请求来源'),
            'data' => '',
            'url'  => '',
            'time' => time(),
            'wait' => 3,
        ];

        if ($request->isJson() || $request->isAjax()) {
            return json($data, 403);
        }

        return view(config('app.dispatch_error_tmpl'), $data)->code(403);
    }

    /**
     * 是否写方法
     */
    protected function isWriteMethod(string $method): bool
    {
        return in_array(strtoupper($method), ['POST', 'PUT', 'PATCH', 'DELETE'], true);
    }

    /**
     * 是否后台应用
     */
    protected function isAdminApp(): bool
    {
        try {
            return strtolower((string) app('http')->getName()) === 'admin';
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 取请求来源 host
     *
     * @return array{0:string,1:bool} [来源 host, 是否携带了来源头]
     *   来源头存在但无法解析（如 Origin: null 的不透明来源、畸形值）时返回 ['null', true]，
     *   交由 isAllowedHost 判定为不可信；不能当成"无来源"放行，否则沙箱 iframe / file:// 可绕过。
     */
    protected function sourceHost($request): array
    {
        foreach (['origin', 'referer'] as $header) {
            $value = trim((string) $request->header($header, ''));
            if ($value === '') {
                continue;
            }
            $host = parse_url($value, PHP_URL_HOST);
            if (is_string($host) && $host !== '') {
                return [strtolower($host), true];
            }

            return ['null', true];
        }

        return ['', false];
    }

    /**
     * 取站点自身 host（去端口）
     *
     * 只有来自可信代理的请求才采信 X-Forwarded-Host；Request::host() 会无条件读取该头，
     * 直接使用会把攻击者伪造的 host 当成自身 host。
     */
    protected function selfHost($request): string
    {
        $host = '';

        if ($this->isTrustedProxy((string) $request->ip())) {
            $forwarded = explode(',', (string) $request->header('x-forwarded-host', ''));
            $host      = trim((string) ($forwarded[0] ?? ''));
        }

        if ($host === '') {
            $host = trim((string) $request->server('HTTP_HOST', ''));
        }

        if ($host === '') {
            return '';
        }

        $parsed = parse_url('http://' . $host, PHP_URL_HOST);

        return is_string($parsed) && $parsed !== '' ? strtolower($parsed) : '';
    }

    /**
     * 是否可信反向代理（配置项 throttle.trusted_proxies，按 IP 精确匹配）
     */
    protected function isTrustedProxy(string $ip): bool
    {
        if ($ip === '') {
            return false;
        }

        foreach ((array) config('throttle.trusted_proxies', []) as $proxy) {
            if (trim((string) $proxy) === $ip) {
                return true;
            }
        }

        return false;
    }

    /**
     * 来源 host 是否被允许
     */
    protected function isAllowedHost($request, string $source, array $config): bool
    {
        // 站点自身 host（去端口；仅可信代理才采信 X-Forwarded-Host）
        $selfHost = $this->selfHost($request);
        if ($selfHost !== '' && $source === $selfHost) {
            return true;
        }

        // 额外允许的域（CDN 回源域、独立 H5 域、绑定域名）
        foreach ((array) ($config['trusted_hosts'] ?? []) as $trusted) {
            $trusted = strtolower(trim((string) $trusted));
            if ($trusted === '') {
                continue;
            }
            if ($source === $trusted || $this->isSubDomain($source, $trusted)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 是否 trusted 的子域（如 m.example.com 对 example.com）
     */
    protected function isSubDomain(string $source, string $trusted): bool
    {
        $suffix = '.' . ltrim($trusted, '.');

        return strlen($source) > strlen($suffix) && substr($source, -strlen($suffix)) === $suffix;
    }
}
