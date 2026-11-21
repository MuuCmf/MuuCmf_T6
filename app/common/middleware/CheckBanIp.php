<?php

namespace app\common\middleware;

use think\facade\Db;

/**
 * 行为限制-封IP拦截
 */
class CheckBanIp
{
    public function handle($request, \Closure $next)
    {
        //CLI 不拦截，避免影响命令行任务
        if (PHP_SAPI === 'cli') {
            return $next($request);
        }

        $ip = $request->ip();
        if (!$ip) {
            return $next($request);
        }

        try {
            $banned = Db::name('action_ban_ip')
                ->where('ip', $ip)
                ->where('expire_time', '>', time())
                ->find();
        } catch (\Throwable $e) {
            //封禁表不存在或查询异常时放行，避免影响站点可用性
            return $next($request);
        }

        if (!$banned) {
            return $next($request);
        }

        $accept = (string)$request->header('accept');
        if ($request->isJson() || $request->isAjax() || stripos($accept, 'json') !== false) {
            return json(['code' => 0, 'msg' => '当前IP已被限制访问']);
        }

        return response('当前IP已被限制访问', 403);
    }
}
