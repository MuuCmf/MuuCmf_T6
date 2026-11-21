<?php

namespace app\admin\controller;

use think\facade\Db;
use app\common\model\Action as ActionModel;
use app\common\model\ActionLimit as ActionLimitModel;
use app\common\model\ActionLog as ActionLogModel;
use app\common\model\Module as ModuleModel;
use app\common\model\ScoreType as ScoreTypeModel;

/**
 * 行为控制器
 */
class Action extends Admin
{
    protected ActionModel $ActionModel;
    protected ActionLimitModel $ActionLimitModel;
    protected ActionLogModel $ActionLogModel;
    protected ModuleModel $ModuleModel;
    protected ScoreTypeModel $ScoreTypeModel;

    public function __construct()
    {
        parent::__construct();

        $this->ActionModel = new ActionModel();
        $this->ActionLimitModel = new ActionLimitModel();
        $this->ActionLogModel = new ActionLogModel();
        $this->ModuleModel = new ModuleModel();
        $this->ScoreTypeModel = new ScoreTypeModel();
    }

    /**
     * 行为日志列表
     */
    public function log()
    {
        //获取列表数据
        $rows = input('rows', 20, 'intval');
        $rows = min(200, max(1, $rows));

        $map = $this->buildLogMap();
        if ($map === false) {
            return $this->error('时间范围不合法，请检查开始与结束时间');
        }

        $list = $this->ActionLogModel->getListByPage($map, 'id desc,create_time desc', '*', $rows);
        $list = $list->toArray();
        $list['data'] = $this->formatLogs($list['data']);

        // json result
        return $this->success('success', $list);
    }

    /**
     * 查看行为日志
     */
    public function detail()
    {
        $id = input('id', 0, 'intval');
        if (empty($id)) {
            return $this->error('参数错误');
        }

        $info = $this->ActionLogModel->where('status', '>', -1)->find($id);
        if (empty($info)) {
            return $this->error('日志不存在');
        }

        $info = $this->formatLogs([$info->toArray()])[0];

        // json result
        return $this->success('success', $info);
    }

    /**
     * 构造行为日志筛选条件（列表与导出共用）
     * @return array|false 查询条件，时间区间非法时返回 false
     */
    private function buildLogMap()
    {
        $map = [];

        // 精确用户ID
        $aUid = input('uid', 0, 'intval');
        if ($aUid) {
            $map[] = ['uid', '=', $aUid];
        }

        // 昵称 / 用户名 / 手机号模糊搜索
        $keyword = trim((string)input('keyword', '', 'text'));
        if ($keyword !== '') {
            $uids = Db::name('member')
                ->whereLike('nickname|username|mobile', '%' . $keyword . '%')
                ->column('uid');
            // 没有匹配用户时用 0 兜底，避免条件失效后变成全量查询
            $map[] = ['uid', 'in', empty($uids) ? [0] : $uids];
        }

        // 按时间筛选：支持只填一侧；时间非法或结束早于开始时返回 false
        $sTime = trim((string)input('sTime', '', 'text'));
        $eTime = trim((string)input('eTime', '', 'text'));
        $start = $sTime !== '' ? strtotime($sTime) : null;
        $end = $eTime !== '' ? strtotime($eTime) : null;
        if (($sTime !== '' && !$start) || ($eTime !== '' && !$end) || ($start && $end && $start > $end)) {
            return false;
        }
        if ($start) {
            $map[] = ['create_time', '>=', $start];
        }
        if ($end) {
            $map[] = ['create_time', '<=', $end];
        }

        // 按行为筛选
        $aSelect = input('select', 0, 'intval');
        if ($aSelect) {
            $map[] = ['action_id', '=', $aSelect];
        }

        $map[] = ['status', '>', -1];

        return $map;
    }

    /**
     * 删除日志
     * @param array|int $ids  日志ID数组或ID
     * @return json
     */
    public function remove()
    {
        $ids = input('ids');
        // 前端批量删除传递的是逗号分隔字符串，统一解析为整数数组
        if (!is_array($ids)) {
            $ids = explode(',', (string)$ids);
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (empty($ids)) {
            return $this->error('参数错误');
        }

        $res = $this->ActionLogModel->where('id', 'in', $ids)->delete();
        if ($res !== false) {
            return $this->success('删除成功');
        } else {
            return $this->error('删除失败');
        }
    }

    /**
     * 清空日志
     */
    public function clear()
    {
        $res = Db::execute('TRUNCATE TABLE ' . config('database.connections.mysql.prefix') . 'action_log');

        if ($res !== false) {
            return $this->success('日志清理成功');
        } else {
            return $this->error('清理失败');
        }
    }

    /**
     * 导出csv（支持与列表一致的筛选条件）
     */
    public function csv()
    {
        $map = [];
        $aIds = input('ids', '', 'text');
        if ($aIds !== '') {
            $ids = array_values(array_filter(array_map('intval', explode(',', $aIds))));
            if (empty($ids)) {
                return $this->error('参数错误');
            }
            $map = [['id', 'in', $ids]];
        } else {
            // 与列表页保持一致的筛选条件
            $map = $this->buildLogMap();
            if ($map === false) {
                return $this->error('时间范围不合法，请检查开始与结束时间');
            }
        }

        $list = (new ActionLogModel())->where($map)->order('id asc')->select()->toArray();
        $list = $this->formatLogs($list);

        // 用 fputcsv 生成标准 CSV，自动处理逗号、引号与换行
        $fp = fopen('php://temp', 'r+');
        fputcsv($fp, ['ID', '行为名称', '执行者', '执行者IP', '日志内容', '执行时间']);
        foreach ($list as $val) {
            fputcsv($fp, [
                $val['id'],
                $this->csvSafe($val['action']['title'] ?? ''),
                $this->csvSafe($val['user_info']['nickname'] ?? ''),
                $this->csvSafe($val['action_ip']),
                $this->csvSafe($val['remark']),
                $val['create_time_str'] ?? ''
            ]);
        }
        rewind($fp);
        // 加 UTF-8 BOM，避免 Excel 打开中文乱码
        $data = "\xEF\xBB\xBF" . stream_get_contents($fp);
        fclose($fp);

        $filename = date('Ymd') . '.csv';
        $this->export_csv($filename, $data);
    }

    /**
     * 批量补全日志的用户与行为信息（避免逐行查询）
     * @param array $list 日志列表
     * @return array 补全后的日志列表
     */
    private function formatLogs(array $list)
    {
        $uids = array_values(array_unique(array_filter(array_column($list, 'uid'))));
        $actionIds = array_values(array_unique(array_filter(array_column($list, 'action_id'))));

        // 只取展示需要的字段，避免把密码、手机号等敏感信息返回给前端
        $memberMap = [];
        if (!empty($uids)) {
            $members = Db::name('member')->where('uid', 'in', $uids)->field('uid,nickname,username,avatar')->select()->toArray();
            $memberMap = array_column($members, null, 'uid');
        }

        $actionMap = [];
        if (!empty($actionIds)) {
            $actions = Db::name('action')->where('id', 'in', $actionIds)->field('id,title')->select()->toArray();
            $actionMap = array_column($actions, null, 'id');
        }

        foreach ($list as &$value) {
            $value['user_info'] = $memberMap[$value['uid']] ?? null;
            $value['action'] = $actionMap[$value['action_id']] ?? null;

            if (!empty($value['create_time'])) {
                $value['create_time_str'] = time_format($value['create_time']);
                $value['create_time_friendly_str'] = friendly_date($value['create_time']);
            }
        }
        unset($value);

        return $list;
    }

    /**
     * 转义 CSV 单元格，避免被 Excel 当作公式执行
     * @param mixed $value 单元格内容
     * @return string 转义后的内容
     */
    private function csvSafe($value)
    {
        $value = (string)$value;
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@'], true)) {
            return "'" . $value;
        }

        return $value;
    }

    /**
     * 导出csv文件
     * @param string $filename 文件名
     * @param string $data 数据
     */
    private function export_csv($filename, $data)
    {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment;filename="' . $filename . '"');
        header('Cache-Control: max-age=0');
        echo $data;
    }


    /**
     * 用户行为列表
     */
    public function list()
    {
        //获取列表数据，rows 供行为下拉等场景一次性取更多选项
        $rows = input('rows', 20, 'intval');
        $rows = min(200, max(1, $rows));
        $keyword = input('keyword', '', 'text');
        $status = input('status', '', 'text');
        $map = [];
        if ($status !== '' && in_array((int)$status, [0, 1], true)) {
            $map[] = ['status', '=', (int)$status];
        } else {
            $map[] = ['status', 'in', [1, 0]];
        }
        if ($keyword !== '') {
            $map[] = ['name|title', 'like', '%' . $keyword . '%'];
        }
        $list = $this->ActionModel->getListByPage($map, 'update_time desc', '*', $rows);
        $paper = $list->render();
        $list = $list->toArray();

        $alias_set = [];
        $alias = $this->ModuleModel->select();
        foreach ($alias as $value) {
            $alias_set[$value['name']] = $value['alias'];
        }

        foreach ($list['data'] as &$value) {
            if (empty($value['module'])) {
                $value['module_alias'] = '';
            }else{
                $value['module_alias'] = $alias_set[$value['module']] ?? '';
            }
            $value['rule'] = json_decode($value['rule'], true);
            $value['status_str'] = $value['status'] == 1 ? '启用' : '禁用';
        }
        unset($value);

        // json result
        return $this->success('success', $list);
    }

    /**
     * 新增、编辑行为
     * @author dameng <59262424@qq.com>
     */
    public function edit()
    {
        if (request()->isPost()) {
            /* 获取数据对象 */
            $data = input();

            $res = $this->ActionModel->editAction($data);
            if (!$res) {
                return $this->error($this->ActionModel->getError());
            } else {
                return $this->success(!empty($res['id']) ? '更新成功！' : '新增成功', $res, cookie('__forward__'));
            }
        }
    }

    public function setStatus()
    {
        $ids = input('ids');
        !is_array($ids) && $ids = explode(',', (string)$ids);
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), function ($id) {
            return $id > 0;
        })));
        if (empty($ids)) {
            return $this->error('请选择要操作的数据');
        }

        $status = input('status', 0, 'intval');
        $titles = [-1 => '删除', 0 => '禁用', 1 => '启用'];
        if (!isset($titles[$status])) {
            return $this->error('状态值不合法');
        }
        $title = $titles[$status];

        $res = $this->ActionModel->where('id', 'in', $ids)->update(['status' => $status]);
        // update 返回受影响行数，状态未变化时为 0，同样视为成功
        if ($res !== false) {
            return $this->success($title . '成功');
        }
        return $this->error($title . '失败');
    }

    /**
     * 行为限制列表
     */
    public function limit()
    {
        $this->setTitle('行为限制');

        $keyword = trim((string)input('keyword', '', 'text'));
        $status = input('status', '', 'text');
        $action_name = input('get.action', '', 'text');

        //读取规则列表，默认排除已删除；支持关键字、状态与关联行为名筛选
        $map = [];
        if ($status !== '' && in_array((int)$status, [0, 1], true)) {
            $map[] = ['status', '=', (int)$status];
        } else {
            $map[] = ['status', '>=', 0];
        }
        if ($keyword !== '') {
            $map[] = ['title|name', 'like', '%' . $keyword . '%'];
        }
        !empty($action_name) && $map[] = ['action_list', 'like', '%[' . $action_name . ']%'];
        $list = $this->ActionLimitModel->getListByPage($map);
        // 获取分页显示
        $page = $list->render();

        $timeUnit = get_time_unit();
        // 处理数据：保留原始 action_list/punish 供编辑回填，展示文案单独返回
        foreach ($list as &$val) {
            $val['time'] = $val['time_number'] . ($timeUnit[$val['time_unit']] ?? '');
            $val['action_list_info'] = $this->ActionModel->getActionName($val['action_list']);
            empty($val['action_list_info']) && $val['action_list_info'] = '所有行为';

            $val['punish_info'] = $this->ActionLimitModel->getPunishName($val['punish']);
            $val['status_str'] = $val['status'] == 1 ? '启用' : '禁用';
        }
        unset($val);

        // json result
        return $this->success('success', $list);
    }

    /**
     * [editLimit description]
     * @return [type] [description]
     */
    public function limitEdit()
    {
        $aId = input('id', 0, 'intval');

        if (request()->isPost()) {

            $data['title'] = input('post.title', '', 'text');
            $data['name'] = input('post.name', '', 'text');
            $data['frequency'] = input('post.frequency', 1, 'intval');
            $data['time_number'] = input('post.time_number', 1, 'intval');
            $data['time_unit'] = input('post.time_unit', 'minute', 'text');
            $data['punish'] = (array)input('post.punish/a', array());
            $data['if_message'] = input('post.if_message', '', 'text');
            $data['message_content'] = input('post.message_content', '', 'text');
            $data['action_list'] = (array)input('post.action_list/a', array());
            $data['status'] = input('post.status', 1, 'intval');
            $data['module'] = input('post.module', '', 'text');
            $data['id'] = $aId;

            // 参数校验：频率/时间必须为正整数，时间单位、处罚方式必须在白名单内
            if ($data['frequency'] < 1) {
                return $this->error('频率必须大于 0');
            }
            if ($data['time_number'] < 1) {
                return $this->error('时间数值必须大于 0');
            }
            $timeUnits = get_time_unit();
            if (!isset($timeUnits[$data['time_unit']])) {
                return $this->error('时间单位不合法');
            }
            $allowedPunish = ['warning', 'logoutAccount', 'logout_account', 'banAccount', 'ban_account', 'banIp', 'ban_ip'];
            foreach ($data['punish'] as $punishItem) {
                $punishItem = trim((string)$punishItem);
                if ($punishItem !== '' && !in_array($punishItem, $allowedPunish, true)) {
                    return $this->error('处罚方式不合法');
                }
            }

            // 过滤空值；不选择行为表示对所有行为生效，统一存空字符串
            $data['punish'] = implode(',', array_filter(array_map('strval', $data['punish']), 'strlen'));
            $actionList = [];
            foreach ($data['action_list'] as $v) {
                foreach (explode(',', (string)$v) as $one) {
                    $one = trim($one);
                    if ($one !== '') {
                        $actionList[] = $one;
                    }
                }
            }
            // 校验行为标识必须存在，避免存入无法识别的行为名
            if (!empty($actionList)) {
                $exists = Db::name('action')->where('name', 'in', $actionList)->column('name');
                $invalid = array_values(array_diff($actionList, $exists));
                if (!empty($invalid)) {
                    return $this->error('行为标识不存在：' . implode(',', $invalid));
                }
            }
            $data['action_list'] = empty($actionList) ? '' : '[' . implode('],[', $actionList) . ']';

            $res = $this->ActionLimitModel->edit($data);

            if ($res) {
                return $this->success(($aId == 0 ? '新增' : '编辑') . '成功', '', url('limit'));
            } else {
                return $this->error('提交失败');
            }
        }
    }

    /**
     * 行为限制状态
     */
    public function limitStatus()
    {
        $ids = (array)input('ids/a', array());
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), function ($id) {
            return $id > 0;
        })));
        $status = input('status', 0, 'intval');
        if (empty($ids)) {
            return $this->error('请选择要操作的数据');
        }

        $title = '更新';
        switch ($status) {
            case 0:
                $title = '禁用';
                break;
            case 1:
                $title = '启用';
                break;
            case -1:
                $title = '删除';
                break;
            default:
                return $this->error('参数错误');
        }

        $data['status'] = $status;

        $res = $this->ActionLimitModel->where('id', 'in', $ids)->update($data);
        // update 返回受影响行数，状态未变化时为 0，同样视为成功
        if ($res !== false) {
            return $this->success($title . '成功', $res, 'refresh');
        }
        return $this->error($title . '失败');
    }
}
