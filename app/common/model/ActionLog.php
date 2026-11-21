<?php

namespace app\common\model;

use think\facade\Db;
use app\common\model\Action;

class ActionLog extends Base
{
	/**
	 * 记录行为日志，并执行该行为的规则
	 * @param string $action 行为标识
	 * @param string $model 触发行为的模型名
	 * @param int $record_id 触发行为的记录id
	 * @param int $uid 执行行为的用户id
	 * @return boolean
	 */
	public function add($action = null, $model = null, $record_id = null, $uid = null)
	{
		//参数检查
		if (empty($action) || empty($model) || empty($record_id)) {
			return false;
		}
		if (empty($uid)) {
			return false;
		}

		//查询行为,判断是否执行
		$action_info = Db::name('action')->where('name', $action)->find();

		if (empty($action_info) || $action_info['status'] != 1) {
			return false;
		}

		//插入行为日志
		$data['action_id'] = $action_info['id'];
		$data['uid'] = $uid;
		$data['action_ip'] = request()->ip();
		$data['model'] = $model;
		$data['record_id'] = $record_id;
		$data['create_time'] = time();

		//解析日志规则,生成日志备注
		if (!empty($action_info['log'])) {
			if (preg_match_all('/\[(\S+?)\]/', $action_info['log'], $match)) {
				$log['user'] = $uid;
				$log['record'] = $record_id;
				$log['model'] = $model;
				$log['time'] = time();
				$log['data'] = ['user' => $uid, 'model' => $model, 'record' => $record_id, 'time' => time()];


				//日志模板中允许调用的安全函数白名单，避免管理员写入任意函数
				$safeFunctions = ['get_nickname', 'get_username', 'time_format'];

				if (isset($match[1])) {
					foreach ($match[1] as $value) {
						$param = explode('|', $value);
						$paramValue = $log[$param[0]] ?? '';

						if (isset($param[1]) && in_array($param[1], $safeFunctions, true) && function_exists($param[1])) {
							$replace[] = call_user_func($param[1], $paramValue);
						} else {
							$replace[] = $paramValue;
						}
					}
				}

				$data['remark'] = str_replace($match[0], $replace, $action_info['log']);
			} else {
				$data['remark'] = $action_info['log'];
			}
		} else {
			//未定义日志规则，记录操作url（CLI 场景没有请求地址）
			$data['remark'] = '操作url：' . (PHP_SAPI === 'cli' ? 'cli' : request()->url());
		}

		$log_id = $this->insertGetId($data);
		if (!$log_id) {
			return false;
		}

	    //解析积分规则并执行
		$ActionModel = new Action();
	    if (!empty($action_info['rule'])) {
	        //解析行为
	        $rules = $ActionModel->parseAction($action, $uid);
	        //执行行为
	        $ActionModel->executeAction($rules, $action_info['id'], $uid, $log_id);
	    }

		return true;
	}

	
}
