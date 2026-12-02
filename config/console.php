<?php
// +----------------------------------------------------------------------
// | 控制台配置
// +----------------------------------------------------------------------
return [
    // 指令定义
    'commands' => [
        'crontab' => 'app\common\command\Crontab',
        'crontab:watchdog' => 'app\common\command\CrontabWatchdog',
        'gateway:im' => 'app\im\command\GatewayWorker',
        'refund:reconcile' => 'app\common\command\RefundReconcile',
        'action:archive' => 'app\common\command\ActionLogArchive',
    ],
];
