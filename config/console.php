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
        'lbs:to-gcj02' => 'app\common\command\LbsToGcj02',
        'aikf:offline-stale' => 'app\aikf\command\OfflineStale',
        'aikf:session-reap' => 'app\aikf\command\SessionReap',
        'trace:consistency' => 'app\trace\command\Consistency',
        'trace:archive' => 'app\trace\command\TraceArchive',
        'trace:clear-schema-cache' => 'app\trace\command\TraceClearSchemaCache',
        'activity:lbs-backfill' => 'app\activity\command\LbsBackfill',
        'activity:lbs-coord-check' => 'app\activity\command\LbsCoordCheck',
        'local:lbs-backfill' => 'app\local\command\LbsBackfill',
        'local:lbs-check' => 'app\local\command\LbsCheck',
    ],
];
