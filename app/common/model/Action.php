<?php

namespace app\common\model;

use think\facade\Db;

class Action extends Base
{
    /**
     * 新增或更新一个行为
     * @return boolean fasle 失败 ， int  成功 返回完整的数据
     */
    public function editAction($data)
    {
        if (empty($data)) {
            return false;
        }

        if (!empty($data['action_rule'])) {
            $action_rule = $data['action_rule'];
            if (!empty($action_rule)) {

                for ($i = 0; $i < count($action_rule['table']); $i++) {
                    $data['rule'][] = [
                        'table' => $action_rule['table'][$i],
                        'field' => $action_rule['field'][$i],
                        'rule' => $action_rule['rule'][$i],
                        'cycle' => $action_rule['cycle'][$i],
                        'max' => $action_rule['max'][$i],
                    ];
                }
            }
        }

        if (empty($data['rule'])) {
            $data['rule'] = '';
        } else {
            if (!is_array($data['rule'])) {
                $this->error = '积分规则格式错误';
                return false;
            }
            //校验积分规则，避免非法表达式/缺失参数在行为触发时抛异常
            $check = $this->validateActionRules($data['rule']);
            if ($check !== true) {
                $this->error = $check;
                return false;
            }
            $data['rule'] = json_encode($data['rule']);
        }

        unset($data['action_rule']);
        /* 添加或新增行为 */
        if (empty($data['id'])) { //新增数据

            $res = $this->save($data); //添加行为
            if (!$res) {
                $this->error = lang('_NEW_BEHAVIOR_WITH_EXCLAMATION_');
                return false;
            }
        } else { //更新数据
            $res = $this->update($data); //更新基础内容
            if (!$res) {
                $this->error = lang('_UPDATE_BEHAVIOR_WITH_EXCLAMATION_');
                return false;
            }
        }
        //删除缓存
        cache('action_list', null);

        //内容添加或更新完成
        return $data;
    }


    public function getAction($map)
    {
        $result = $this->where($map)->select()->toArray();
        foreach ($result as &$v) {
            if ($v['module'] == '' || empty($v['module'])) {
                //默认系统行为模块名
                $v['module'] = 'admin';
            }
        }
        unset($v);
        return $result;
    }

    public function getActionOpt()
    {
        $result = $this->where(['status' => 1])->field('name,title')->select()->toArray();
        return $result;
    }

    public function getActionName($key)
    {
        !is_array($key) && $key = explode(',', str_replace(array('[', ']'), '', $key));
        $return = array();
        foreach ($key as $val) {
            $return[] = $this->where(['name' => $val])->value('title');
        }

        return implode(',', $return);
    }

    /**
     * 校验积分规则
     * @param array $rules 规则数组（会就地规整 field/rule/cycle/max）
     * @return bool|string true 表示通过，否则返回错误提示
     */
    private function validateActionRules(array &$rules)
    {
        $scoreTypes = array_map('intval', Db::name('score_type')->where('status', 1)->column('id'));

        foreach ($rules as $index => &$rule) {
            $no = $index + 1;

            //积分类型必须存在且启用
            $field = isset($rule['field']) ? intval($rule['field']) : 0;
            if ($field <= 0 || !in_array($field, $scoreTypes, true)) {
                return '第' . $no . '条积分规则的积分类型无效或已停用';
            }

            //积分字段为整数列，操作值只允许整数（可带正负号）
            $expr = isset($rule['rule']) ? trim((string)$rule['rule']) : '';
            if (!preg_match('/^[+-]?\d+$/', $expr) || intval($expr) == 0) {
                return '第' . $no . '条积分规则的操作值必须是 0 以外的整数，例如 10 或 -5';
            }

            //周期与次数必须同时填写，同时为 0 表示不限制
            $cycle = isset($rule['cycle']) && $rule['cycle'] !== '' ? intval($rule['cycle']) : 0;
            $max = isset($rule['max']) && $rule['max'] !== '' ? intval($rule['max']) : 0;
            if ($cycle < 0 || $max < 0) {
                return '第' . $no . '条积分规则的周期和次数不能为负数';
            }
            if (($cycle > 0) !== ($max > 0)) {
                return '第' . $no . '条积分规则的周期与最大次数必须同时填写';
            }

            $rule['field'] = $field;
            $rule['rule'] = $expr;
            $rule['cycle'] = $cycle;
            $rule['max'] = $max;
        }
        unset($rule);

        return true;
    }

    /**
     * 解析行为规则
     * 规则定义  table:$table|field:$field|condition:$condition|rule:$rule[|cycle:$cycle|max:$max][;......]
     * 规则字段解释：table->保留字段，仅兼容历史规则，暂未使用；
     *              field->积分类型ID，对应 score_type.id；
     *              rule->积分操作值，仅支持整数（可带正负号），如：10、-5；
     *              cycle->执行周期，单位（小时）；
     *              max->单个周期内的最大执行次数（$cycle和$max必须同时为正，同时为0表示不限制）
     * 单个行为后可加 ； 连接其他规则
     * @param string $action 行为id或者name
     * @param int $self 替换规则里的变量为执行用户的id
     * @return boolean|array: false解析出错 ， 成功返回规则数组
     * @author huajie <banhuajie@163.com>
     */
    public function parseAction($action, $uid)
    {
        if (empty($action)) {
            return false;
        }

        //参数支持id或者name
        if (is_numeric($action)) {
            $map = array('id' => $action);
        } else {
            $map = array('name' => $action);
        }

        //查询行为信息
        $info = Db::name('Action')->where($map)->find();

        if (!$info || $info['status'] != 1) {
            return false;
        }


        //解析规则:table:$table|field:$field|condition:$condition|rule:$rule[|cycle:$cycle|max:$max][;......]
        $rules = json_decode($info['rule'], true);

        if (empty($rules) || !is_array($rules)) {
            return false;
        }

        foreach ($rules as $key => &$rule) {
            foreach ($rule as $k => &$v) {
                if (empty($v)) {
                    unset($rule[$k]);
                }
            }
            unset($k, $v);
        }
        unset($key, $rule);

        return $rules;
    }

    /**
     * 执行行为
     * @param array $rules 解析后的规则数组
     * @param int $action_id 行为id
     * @param array $uid 执行的用户id
     * @return boolean false 失败 ， true 成功
     * @author huajie <banhuajie@163.com>
     */
    public function executeAction($rules = false, $action_id = null, $uid = null, $log_id = null)
    {
        if (!$rules || empty($action_id) || empty($uid)) {
            return false;
        }
        $return = true;

        $action_log = Db::name('ActionLog')->where(['id' => $log_id])->find()
            ?: ['model' => '', 'record_id' => 0, 'remark' => ''];

        //行为日志
        $logScores = [];
        foreach ($rules as $rule) {
            //规则自校验：历史脏数据直接跳过，避免异常中断调用方（如登录流程）
            $fieldId = isset($rule['field']) ? intval($rule['field']) : 0;
            $expr = isset($rule['rule']) ? trim((string)$rule['rule']) : '';
            if ($fieldId <= 0 || !preg_match('/^[+-]?\d+$/', $expr)) {
                continue;
            }

            //积分类型必须存在且启用，否则不发放
            $sType = Db::name('score_type')->where(['id' => $fieldId])->find();
            if (empty($sType) || $sType['status'] != 1) {
                continue;
            }

            $value = intval($expr);
            if ($value == 0) {
                continue;
            }

            //检查执行周期：周期与次数必须同时为正，否则视为不限制
            if (isset($rule['cycle'], $rule['max']) && intval($rule['cycle']) > 0 && intval($rule['max']) > 0) {
                $map = [];
                $map[] = ['action_id', '=', $action_id];
                $map[] = ['uid', '=', $uid];
                $map[] = ['create_time', '>', time() - intval($rule['cycle']) * 3600];
                $exec_count = Db::name('ActionLog')->where($map)->count();
                if ($exec_count > intval($rule['max'])) {
                    continue;
                }
            }

            //加减积分：事务内按行加锁读取，避免并发丢更新，并保证扣减后不低于 0
            $field = 'score' . $fieldId;
            Db::startTrans();
            try {
                $nowScore = Db::name('member')->where(['uid' => $uid, 'status' => 1])->lock(true)->value($field);
                if ($nowScore === null) {
                    Db::rollback();
                    $return = false;
                    continue;
                }

                $nowScore = intval($nowScore);
                $newScore = $nowScore + $value;
                $realChange = $value;
                if ($newScore < 0) {
                    $newScore = 0;
                    $realChange = -$nowScore;
                }

                if ($realChange == 0) {
                    Db::rollback();
                    continue;
                }

                $res = Db::name('member')->where(['uid' => $uid, 'status' => 1])->update([$field => $newScore]);
                if (!$res) {
                    Db::rollback();
                    $return = false;
                    continue;
                }

                $log_score = '【' . $sType['title'] . '：' . ($realChange > 0 ? '+' : '') . $realChange . $sType['unit'] . '】';

                //按实际增减方向记账，避免负数规则被记成增加
                $action = $realChange < 0 ? 'dec' : 'inc';
                $scoreModel = new \app\common\model\ScoreLog();
                $scoreModel->addScoreLog($uid, $fieldId, $action, abs($realChange), $action_log['model'], $action_log['record_id'], $action_log['remark'] . $log_score);

                $logScores[] = $log_score;
                Db::commit();
            } catch (\Throwable $e) {
                Db::rollback();
                $return = false;
                continue;
            }
        }

        //多条规则命中时累加积分说明，避免相互覆盖
        if (!empty($logScores)) {
            Db::name('ActionLog')->where(['id' => $log_id])->update([
                'remark' => $action_log['remark'] . ',' . implode(',', $logScores),
            ]);
        }

        return $return;
    }
}
