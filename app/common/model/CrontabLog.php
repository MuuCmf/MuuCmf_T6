<?php

namespace app\common\model;

use think\facade\Db;

/**
 * 计划任务日志
 */
class CrontabLog extends Base
{
    protected $autoWriteTimestamp = true;

    /**
     * 当前执行号栈
     *
     * handler 与运行器在同一进程内同步执行；用栈保存上下文，
     * 兼容未来 handler 内部再触发一次同步执行的场景。
     */
    protected static array $runNoStack = [];

    /**
     * 进入一次执行：后续未显式指定 run_no 的日志自动挂到本次运行记录
     */
    public static function pushRunNo(string $runNo): void
    {
        self::$runNoStack[] = mb_substr(trim($runNo), 0, 64);
    }

    /**
     * 退出当前执行，恢复上一层上下文
     */
    public static function popRunNo(): void
    {
        if (self::$runNoStack) {
            array_pop(self::$runNoStack);
        }
    }

    /**
     * 当前执行号；不在执行上下文内时返回空字符串
     */
    public static function currentRunNo(): string
    {
        if (!self::$runNoStack) {
            return '';
        }

        return (string)end(self::$runNoStack);
    }

    public static function addLog($params)
    {
        $now = time();
        // handler 通常不感知 run_no；这里沿用运行器压入的上下文，
        // 使执行记录详情可以直接展示本次业务日志。
        $runNo = isset($params['run_no']) ? trim((string)$params['run_no']) : '';
        if ($runNo === '') {
            $runNo = self::currentRunNo();
        }
        $data = [
            'shopid'    =>  isset($params['shopid']) ? intval($params['shopid']) : 0,
            'cid'       =>  isset($params['cid']) ? intval($params['cid']) : 0,
            'run_no'    =>  mb_substr($runNo, 0, 64),
            'description'   =>  mb_substr((string)($params['description'] ?? ''), 0, 500),
            'status'    =>  isset($params['status']) ? intval($params['status']) : 1,
            'create_time'   => $now,
            'update_time'   => $now,
        ];
        // 使用原生 INSERT：ORM 的表结构缓存可能在升级前生成，会静默丢弃新增的 run_no 字段
        $table = Db::name('crontab_log')->getTable();
        return Db::execute(
            "INSERT INTO `{$table}` (`shopid`,`cid`,`run_no`,`description`,`status`,`create_time`,`update_time`) VALUES (?,?,?,?,?,?,?)",
            [
                $data['shopid'], $data['cid'], $data['run_no'], $data['description'],
                $data['status'], $data['create_time'], $data['update_time'],
            ]
        );
    }

    /**
     * 日志轮转：清理指定天数前的历史日志
     * 由独立的清理入口（URL 接口/CLI 命令）显式调用，避免写日志时产生删除副作用
     *
     * @param int $days 保留天数（默认 180）
     * @return int 删除条数
     */
    public static function rotateLogs($days = 180)
    {
        $days = max(1, intval($days));
        return (new self())->where('create_time', '<', time() - ($days * 24 * 60 * 60))->delete();
    }
}