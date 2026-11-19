<?php
/**
 * 平台限流与同源校验配置
 *
 * 阈值即代码：改动走 PR 评审，不落后台配置表。
 * 场景键 = strtolower(app.controller.action)，如 ask.api.questions.add。
 */

return [
    // 全局开关：false 时所有 Throttle 直接放行（灰度/紧急回滚用）
    'enabled' => env('THROTTLE_ENABLED', true),

    // 阶段一双跑：只记录"本应拦截"（trace warning），不真正拦截。
    // 观察 2-3 天确认与模块内旧限流判定一致后改 false，并删除模块内旧实现。
    'dry_run' => env('THROTTLE_DRY_RUN', true),

    // 计数缓存：null = 用 cache 默认驱动；多节点部署必须切 redis，否则计数不共享
    'store' => env('THROTTLE_STORE', null),

    // 缓存异常时是否放行（强烈建议 true）
    'fail_open' => true,

    // 计数键前缀
    'prefix' => 'rl:',

    // 可信反向代理 IP（逗号分隔，精确匹配）
    // 只有来自这些 IP 的请求才会采信 X-Forwarded-Host，避免伪造该头绕过同源校验。
    // 未配置时一律使用 Host 头；反代会改写 Host 时必须补齐。
    'trusted_proxies' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('THROTTLE_TRUSTED_PROXIES', '127.0.0.1'))
    ))),

    // 默认文案，{wait} 会替换成 " 30 秒" / " 1 小时"
    'msg' => '操作过于频繁，请{wait}后再试',

    // 场景注册表
    'scenes' => [
        // 提问：uid 连点 + uid 小时量 + IP 小时量 + 内容指纹去重
        // 注：单店铺兜底（200/小时）暂由 app\ask\service\Throttle 继续负责，
        // 中间件拿不到控制器内的 $this->shopid，阶段二确认 shopid 来源后再迁。
        'ask.api.questions.add' => [
            ['by' => 'uid', 'max' => 1, 'ttl' => 30],
            ['by' => 'uid', 'max' => 5, 'ttl' => 3600],
            ['by' => 'ip', 'max' => 20, 'ttl' => 3600],
            ['by' => 'content', 'max' => 1, 'ttl' => 600, 'msg' => '请勿重复提交相同内容'],
        ],

        // 回复：uid 连点 + uid 小时量 + IP 小时量 + 内容指纹去重
        'ask.api.questions.answer' => [
            ['by' => 'uid', 'max' => 1, 'ttl' => 15],
            ['by' => 'uid', 'max' => 20, 'ttl' => 3600],
            ['by' => 'ip', 'max' => 60, 'ttl' => 3600],
            ['by' => 'content', 'max' => 1, 'ttl' => 600, 'msg' => '请勿重复提交相同内容'],
        ],

        // ===== 阶段二待迁移（先留位，不生效） =====
        // 'certificate.pc.index.query'   => [['by' => 'ip', 'max' => 10, 'ttl' => 60]],
        // 'certificate.pc.index.detail'  => [['by' => 'ip', 'max' => 30, 'ttl' => 60]],
        // 'certificate.api.issue.query'  => [['by' => 'ip', 'max' => 10, 'ttl' => 60]],
        // 'certificate.api.issue.detail' => [['by' => 'ip', 'max' => 30, 'ttl' => 60]],
        // 'classroom.api.groupbuy.groups'=> [['by' => 'ip', 'max' => 60, 'ttl' => 60]],
    ],

    // 同源校验（CSRF 基础防护）：先 log 观察，再 block
    'origin_guard' => [
        'enabled' => env('ORIGIN_GUARD_ENABLED', false),
        'mode'    => env('ORIGIN_GUARD_MODE', 'log'), // log | block
        'msg'     => '非法请求来源',

        // 带 Authorization 头视为 JWT 调用，浏览器不会自动附带，跳过
        'skip_with_auth' => true,

        // 额外允许的域（独立 H5 域、CDN 回源域、站群绑定域名）
        'trusted_hosts' => [],

        // 第三方回调路径白名单（按前缀匹配）
        // 必须与 app/api/route 下真实注册的路径一致，否则等于没有白名单
        'path_whitelist' => [
            'api/pay/callback',         // 支付异步通知
            'api/wechat/callback',      // 公众号消息/事件
            'api/wechat_work/callback', // 企业微信回调
            'api/douyin/callback',      // 抖音小程序回调
        ],
    ],
];
