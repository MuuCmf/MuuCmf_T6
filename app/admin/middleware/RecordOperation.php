<?php

namespace app\admin\middleware;

use think\facade\Db;

/**
 * 后台写操作记录中间件
 *
 * 统一把后台的写请求（POST/PUT/DELETE/PATCH）以及导出等审计动作记录到行为日志，
 * 已显式调用 action_log() 的路由通过白名单排除，避免重复记录。
 */
class RecordOperation
{
    /** 不记录日志的请求方法 */
    const SKIP_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    /** 需要记录日志的只读行为（导出等审计场景） */
    const AUDIT_ACTIONS = ['csv'];

    /** 已显式记录日志、无需重复记录的路由，格式 module/controller/action */
    const SKIP_RULES = [
        'admin/config/edit',
        'admin/config/del',
        'admin/extend/edit',
        'admin/extend/del',
        'admin/menu/edit',
        'admin/module/menuedit',
        // CSV 导出属于纯读取，审计价值低，不重复记录
        'admin/action/csv',
    ];

    /** 后台操作行为定义ID，null 表示尚未查询 */
    private static $actionId = null;

    /**
     * 中间件入口
     * @param \think\Request $request 当前请求
     * @param \Closure $next 后续处理
     * @return \think\Response
     */
    public function handle($request, \Closure $next)
    {
        $response = $next($request);

        try {
            $this->record($request, $response);
        } catch (\Throwable $e) {
            // 日志记录失败不能影响正常业务响应
        }

        return $response;
    }

    /**
     * 写入行为日志
     * @param \think\Request $request 当前请求
     * @param mixed $response 响应对象
     * @return void
     */
    private function record($request, $response)
    {
        $method = strtoupper($request->method());
        $action = strtolower($request->action());

        // 只记录写操作，导出等审计动作单独放行
        if (in_array($method, self::SKIP_METHODS, true) && !in_array($action, self::AUDIT_ACTIONS, true)) {
            return;
        }

        $module = strtolower(app('http')->getName());
        $controller = strtolower($request->controller());
        $rule = $module . '/' . $controller . '/' . $action;
        if (in_array($rule, self::SKIP_RULES, true)) {
            return;
        }

        $uid = (int)get_uid();
        if (!$uid) {
            return;
        }

        $actionId = $this->getActionId();
        if (!$actionId) {
            return;
        }

        $recordId = $this->getRecordId($request);

        Db::name('action_log')->insert([
            'action_id' => $actionId,
            'uid' => $uid,
            'action_ip' => client_ip($request),
            'model' => $controller,
            'record_id' => (string)$recordId,
            'remark' => sprintf(
                '执行后台操作：%s/%s/%s%s',
                $module,
                $controller,
                $action,
                $recordId ? ' #' . $recordId : ''
            ),
            'status' => $this->getStatus($response),
            'create_time' => time(),
        ]);
    }

    /**
     * 获取后台操作行为定义ID
     * @return int 行为ID，未初始化时返回 0
     */
    private function getActionId()
    {
        if (self::$actionId === null) {
            self::$actionId = (int)Db::name('action')->where('name', 'admin_operation')->value('id');
        }

        return self::$actionId;
    }

    /**
     * 获取业务对象ID
     * @param \think\Request $request 当前请求
     * @return int 对象ID，无法解析时返回 0
     */
    private function getRecordId($request)
    {
        foreach (['id', 'ids'] as $key) {
            $value = $request->param($key);
            if (is_array($value)) {
                $value = reset($value);
            }
            if (is_scalar($value) && (int)$value > 0) {
                return (int)$value;
            }
        }

        return 0;
    }

    /**
     * 从响应中解析操作结果
     * @param mixed $response 响应对象
     * @return int 1-成功，0-失败
     */
    private function getStatus($response)
    {
        if ($response instanceof \think\response\Json) {
            $data = $response->getData();
            if (is_array($data) && isset($data['code'])) {
                return (int)$data['code'] === 200 ? 1 : 0;
            }
        }

        return 1;
    }
}
