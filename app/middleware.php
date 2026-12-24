<?php
// 全局中间件
return [
    \app\common\middleware\SessionInit::class,
    \app\common\middleware\DbConfig::class,
    \app\common\middleware\CheckBanIp::class,
    // GEO 的 AI 引荐流量采集（旁路统计，只对 Get 请求 + 2xx/3xx + Referer 命中 AI 来源时记账）
    // 用闭包 + class_exists 守卫：GEO 模块未安装/已删除时自动跳过，不会因类不存在而 500；
    // 采集异常在 AiTraffic::capture() 内部吞掉，不影响页面响应。停用只需注释本行。
    function ($request, \Closure $next) {
        $response = $next($request);
        if (class_exists(\app\geo\middleware\AiTraffic::class)) {
            \app\geo\middleware\AiTraffic::capture($request, (int)$response->getCode());
        }
        return $response;
    },
];