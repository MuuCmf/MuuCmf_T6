<?php

declare(strict_types=1);

namespace app\common\middleware;

use app\common\service\RateLimiter;
use Closure;
use think\Response;

/**
 * 平台声明式限流中间件
 *
 * 场景（scene）解析优先级：
 *   1. 显式参数：控制器中间件写 'app\common\middleware\Throttle:scene_name'
 *   2. 精确键：strtolower(app.controller.action)，如 ask.api.questions.add
 *   3. 通配键：支持 * 匹配，如 certificate.*.query
 *   4. 都没匹配到 → 不拦截（默认安全，漏配不会误伤线上）
 *
 * 注意：uid 维度依赖 app\common\middleware\CheckAuth 先执行并写入 $request->uid，
 * 因此声明时必须把 Throttle 排在 CheckAuth 之后。
 *
 * @package app\common\middleware
 */
class Throttle
{
    /**
     * @param mixed $request
     * @return Response
     */
    public function handle($request, Closure $next, ...$params): Response
    {
        if (!config('throttle.enabled', true)) {
            return $next($request);
        }

        $scene = $this->resolveScene($request, $params);
        $rules = $this->rules($scene);

        if (empty($rules)) {
            return $next($request);
        }

        $dryRun = (bool) config('throttle.dry_run', false);

        foreach ($rules as $rule) {
            $by = (string) ($rule['by'] ?? '');
            $subject = $this->subject($request, $by);

            // 该维度不适用（如匿名请求的 uid 维度），跳过由 ip 维度兜底
            if ($subject === '') {
                continue;
            }

            $result = RateLimiter::attempt(
                RateLimiter::key($scene, $by, $subject),
                (int) ($rule['max'] ?? 1),
                (int) ($rule['ttl'] ?? 60),
                (bool) config('throttle.fail_open', true)
            );

            if ($result['allowed']) {
                continue;
            }

            if ($dryRun) {
                // 阶段一双跑观察：只记录"本应拦截"，不改变用户侧行为
                trace(sprintf(
                    'throttle dry-run would block scene=%s by=%s subject=%s max=%d ttl=%d',
                    $scene,
                    $by,
                    $subject,
                    (int) ($rule['max'] ?? 1),
                    (int) ($rule['ttl'] ?? 60)
                ), 'warning');

                continue;
            }

            return $this->deny($request, $rule, $result['retry_after']);
        }

        return $next($request);
    }

    /**
     * 场景解析
     */
    protected function resolveScene($request, array $params): string
    {
        if (!empty($params[0])) {
            return (string) $params[0];
        }

        $appName = '';
        try {
            $appName = (string) app('http')->getName();
        } catch (\Throwable $e) {
            $appName = '';
        }

        $scene = strtolower(trim(
            $appName . '.' . $request->controller(true) . '.' . $request->action(true),
            '.'
        ));

        $scenes = (array) config('throttle.scenes', []);

        if (isset($scenes[$scene])) {
            return $scene;
        }

        // 通配匹配，取最长的（最具体）键
        $matched = '';
        foreach (array_keys($scenes) as $pattern) {
            if (strpos((string) $pattern, '*') === false) {
                continue;
            }
            $regex = '#^' . str_replace('\*', '[^.]*', preg_quote((string) $pattern, '#')) . '$#i';
            if (preg_match($regex, $scene) && strlen((string) $pattern) > strlen($matched)) {
                $matched = (string) $pattern;
            }
        }

        return $matched !== '' ? $matched : $scene;
    }

    /**
     * 取场景规则
     */
    protected function rules(string $scene): array
    {
        $scenes = (array) config('throttle.scenes', []);

        return (array) ($scenes[$scene] ?? []);
    }

    /**
     * 生成维度主体；不适用返回空串
     */
    protected function subject($request, string $by): string
    {
        switch ($by) {
            case 'uid':
                $uid = (int) ($request->uid ?? 0);

                return $uid > 0 ? (string) $uid : '';

            case 'ip':
                // 取真实客户端 IP：nginx 前置 CDN/LB 时 REMOTE_ADDR 是代理地址，
                // 直接用 request()->ip() 会让所有访客共用一个限流桶（见 common.php: client_ip）
                $ip = client_ip($request);

                return $ip !== '' ? md5($ip) : '';

            case 'shop':
                $shopid = (int) $request->param('shopid', 0);

                return $shopid > 0 ? (string) $shopid : '';

            case 'content':
                $content = trim((string) $request->param('content', ''));
                if ($content === '') {
                    return '';
                }
                $uid = (int) ($request->uid ?? 0);

                return md5($uid . '|' . $content);

            default:
                return '';
        }
    }

    /**
     * 统一拒绝响应：与 Base::error() 同结构，附 Retry-After
     */
    protected function deny($request, array $rule, int $retryAfter): Response
    {
        $msg = $this->message($rule, $retryAfter);
        $data = [
            'code' => 0,
            'msg'  => $msg,
            'data' => '',
            'url'  => '',
            'time' => time(),
            'wait' => 3,
        ];
        $header = ['Retry-After' => (string) max(1, $retryAfter)];

        if ($request->isJson() || $request->isAjax()) {
            return json($data, 200, $header);
        }

        return view(config('app.dispatch_error_tmpl'), $data)->header($header)->code(429);
    }

    /**
     * 文案：规则内 msg 优先，支持 {wait} 占位
     */
    protected function message(array $rule, int $retryAfter): string
    {
        $template = (string) ($rule['msg'] ?? config('throttle.msg', '操作过于频繁，请{wait}后再试'));

        if (strpos($template, '{wait}') === false) {
            return $template;
        }

        if ($retryAfter >= 3600) {
            $wait = ' ' . (int) round($retryAfter / 3600) . ' 小时';
        } else {
            $wait = ' ' . $retryAfter . ' 秒';
        }

        return str_replace('{wait}', $wait, $template);
    }
}
