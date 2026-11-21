<?php

namespace app\common\model;

use think\facade\Db;
use think\Helper\Str;

class ActionLimit extends Base
{
    protected $autoWriteTimestamp = true;

    // 表中没有 update_time 字段，仅自动写入 create_time
    protected $updateTime = false;

    var $item = [];

    var $code = 1;

    var $url;

    var $msg = '';

    var $punish = [
        ['warning', '警告并禁止'],
        ['logoutAccount', '强制退出登陆'],
        ['banAccount', '封停账户'],
        ['banIp', '封IP'],
    ];

    /**
     * 封停账户：将会员状态置为禁用
     */
    public function banAccount($item, $val = null)
    {
        $uid = isset($item['uid']) ? (int)$item['uid'] : 0;
        if ($uid <= 0) {
            // 无具体用户（如注册前按 IP 统计）时退化为警告提示
            $this->warning($item, $val);
            return;
        }
        Db::name('member')->where('uid', $uid)->update(['status' => 0]);
        //同步失效当前会话与持久令牌，避免封停后已登录用户继续操作
        session('user_auth', null);
        session('user_auth_sign', null);
        Db::name('user_token')->where('uid', $uid)->delete();
        if ($this->code) {
            $this->code = 0;
            $this->msg = '操作过于频繁，账号已被封停';
        }
    }

    /**
     * 封禁IP：写入封禁表，由全局中间件拦截
     */
    public function banIp($item, $val = null)
    {
        $ip = !empty($item['action_ip']) ? $item['action_ip'] : request()->ip();
        if (!$ip || !filter_var($ip, FILTER_VALIDATE_IP)) {
            return;
        }

        //默认封禁 1 小时；限制项配置了周期时按周期时长封禁
        $seconds = 3600;
        if (!empty($val['time_unit']) && !empty($val['time_number'])) {
            $seconds = max(60, time() - get_time_ago($val['time_unit'], $val['time_number'], time()));
        }

        try {
            Db::name('action_ban_ip')->replace()->insert([
                'ip'          => $ip,
                'expire_time' => time() + $seconds,
                'create_time' => time(),
            ]);
        } catch (\Throwable $e) {
            //封禁表未初始化时不影响主流程
            return;
        }

        if ($this->code) {
            $this->code = 0;
            $this->msg = '操作过于频繁，当前IP已被限制访问';
        }
    }

    public function warning($item, $val)
    {
        //多条限制命中时保留首次处罚结果，不被后续限制覆盖
        if ($this->code) {
            $this->code = 0;
            // 使用中文兜底文案，避免缺少语言包时直接暴露语言键名
            $this->msg = '操作过于频繁，请等待' . $val['time_number'] . get_time_unit($val['time_unit']) . '后再试';
            $this->url = PHP_SAPI === 'cli' ? '' : url();
        }
    }

    /**
     * 强制退出登陆：清除会话与持久令牌（JWT 为无状态，已签发令牌到期前仍有效）
     */
    public function logoutAccount($item, $val = null)
    {
        $uid = isset($item['uid']) ? (int)$item['uid'] : 0;
        session('user_auth', null);
        session('user_auth_sign', null);
        if ($uid > 0) {
            Db::name('user_token')->where('uid', $uid)->delete();
        }
        if ($this->code) {
            $this->code = 0;
            $this->msg = '操作过于频繁，账号已被强制退出登陆';
        }
    }

    public function addCheckItem($action = null, $model = null, $record_id = null, $uid = null, $ip = false)
    {
        $this->item[] = array('action' => $action, 'model' => $model, 'record_id' => $record_id, 'uid' => $uid, 'action_ip' => $ip);
        return $this;
    }

    /**
     * 检查动作限制
     * 遍历所有限制项目并逐一进行检查
     * 
     * @return void
     */
    public function check()
    {
        $items = $this->item;
        foreach ($items as &$item) {
            $this->checkOne($item);
        }
        unset($item);
    }

    public function checkOne($item)
    {
        $item['action_ip'] = $item['action_ip'] ? request()->ip() : null;
        foreach ($item as $k => $v) {
            if (empty($v)) {
                unset($item[$k]);
            }
        }
        unset($k, $v);

        $actionId = Db::name('action')->where('name', $item['action'])->value('id');
        if (!$actionId) {
            return;
        }
        // action_list 为空表示对所有行为生效，否则按 [行为名] 精确匹配
        $limitList = $this->where('status', '=', 1)
            ->where(function ($query) use ($item) {
                $query->where('action_list', 'like', '%[' . $item['action'] . ']%')
                    ->whereOr('action_list', '=', '');
            })
            ->select();
        $item['action_id'] = $actionId;
        unset($item['action']);

        $punished = [];
        foreach ($limitList as &$val) {
            $ago = get_time_ago($val['time_unit'], $val['time_number'], time());

            $log = Db::name('action_log')->where($item)->where('create_time', '>=', $ago)->order('create_time desc')->select();

            if (count($log) >= $val['frequency']) {
                $punishes = explode(',', $val['punish']);
                foreach ($punishes as $punish) {
                    //执行惩罚
                    $punish = Str::camel($punish);
                    //同一处罚在多条限制命中时只执行一次
                    if (isset($punished[$punish])) {
                        continue;
                    }
                    if (method_exists($this, $punish)) {
                        $punished[$punish] = true;
                        $this->$punish($item, $val);
                    }
                }
                unset($punish);
            }
        }
        unset($val);
    }

    /**
     * 检查行为限制
     * @param  [type]  $action    [description]
     * @param  [type]  $model     [description]
     * @param  [type]  $record_id [description]
     * @param  [type]  $uid       [description]
     * @param  boolean $ip        [description]
     * @return [type]             [description]
     */
    public function checkActionLimit($action = null, $model = null, $record_id = null, $uid = null, $ip = false)
    {
        $item = [
            'action' => $action,
            'model' => $model,
            'record_id' => $record_id,
            'uid' => $uid,
            'action_ip' => $ip
        ];

        if (empty($record_id)) {
            unset($item['record_id']);
        }

        $this->checkOne($item);

        $return = [];
        if (!$this->code) {
            $return['code'] = $this->code;
            $return['msg'] = $this->msg;
            $return['url'] = $this->url;
        } else {
            $return['code'] = 1;
        }

        return $return;
    }

    /**
     * 获取限制
     * @param  [type] $key [description]
     * @return [type]      [description]
     */
    public function getPunishName($key)
    {
        !is_array($key) && $key = explode(',', $key);

        $punish = $this->punish;
        $return = array();
        foreach ($key as $val) {
            $val = trim((string)$val);
            if ($val === '') {
                continue;
            }
            foreach ($punish as $v) {
                // 兼容 camelCase 与 snake_case 两种历史存储格式
                if ($v[0] === $val || $v[0] === Str::camel($val)) {
                    $return[] = $v[1];
                }
            }
        }
        return implode(',', $return);
    }
}
