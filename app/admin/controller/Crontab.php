<?php

namespace app\admin\controller;

use think\facade\Db;
use app\common\model\Crontab as CrontabModel;
use app\common\logic\Crontab as CrontabLogic;
use app\common\model\CrontabLog as CrontabLogModel;
use app\common\model\CrontabRun;
use app\common\model\CrontabWorker;
use app\common\model\CrontabAlertRule;
use app\common\model\CrontabDependency;
use app\common\service\CrontabSchedule;
use app\common\service\CrontabRunner;
use app\common\service\CrontabRetention;

class Crontab extends Admin
{
    protected CrontabLogic $CrontabLogic;
    protected CrontabModel $CrontabModel;
    protected CrontabLogModel $CrontabLogModel;

    /**
     * 构造方法
     * @access public
     */
    public function __construct()
    {
        parent::__construct();
        $this->CrontabModel = new CrontabModel();
        $this->CrontabLogic = new CrontabLogic();
        $this->CrontabLogModel = new CrontabLogModel();
    }

    /**
     * 校验任务归属：按任务行 shopid 判定，不依赖请求参数
     */
    protected function checkTaskOwner(int $cid): bool
    {
        if ($cid <= 0) {
            return false;
        }
        $task = $this->CrontabModel->where('id', $cid)->field('id,shopid')->find();

        return $task !== null && intval($task['shopid']) === intval($this->shopid);
    }

    /**
     * 任务列表
     */
    public function list()
    {
        $map = [
            ['status', 'between', [0, 1]],
            ['shopid', '=', $this->shopid]
        ];

        $title = trim((string)input('title', ''));
        if ($title !== '') {
            $map[] = ['title', 'like', '%' . addcslashes($title, '%_\\') . '%'];
        }
        $statusFilter = (string)input('status', '');
        if (in_array($statusFilter, ['0', '1'], true)) {
            $map[] = ['status', '=', (int)$statusFilter];
        }

        $rows = input('rows', 20, 'intval');
        $list = $this->CrontabModel->getListByPage($map, 'id DESC', 'id,title,description,execute,cycle,day,hour,minute,status,update_time', $rows);
        $list = $list->toArray();
        foreach ($list['data'] as &$item) {
            $item = $this->CrontabLogic->formatData($item);
        }
        unset($item);
        $list['data'] = $this->CrontabLogic->attachRunStats($list['data']);

        // json response
        return $this->success('success', $list);
    }

    /**
     * 校验任务执行类：仅允许 app\{模块}\crontab\{类名} 下真实存在的类
     *
     * @param string $execute
     * @return bool
     */
    protected function checkExecute($execute)
    {
        $execute = (string)$execute;
        if (!preg_match('/^app\\\\[a-zA-Z0-9_]+\\\\crontab\\\\[A-Za-z0-9_]+$/', $execute)) {
            return false;
        }
        return class_exists($execute);
    }

    /**
     * 编辑任务
     */
    public function edit()
    {
        if (request()->isPost()) {
            $params = input('post.');
            $data = [
                'id'        =>  $params['id'],
                'shopid'    =>  $this->shopid,
                'title'     =>  $params['title'],
                'description'   =>  $params['description'],
                'execute'   =>  $params['execute'],
                'cycle'     =>  $params['cycle'],
                'day'       =>  $params['day'],
                'hour'      =>  $params['hour'],
                'minute'    =>  $params['minute'],
                'status'    =>  $params['status']
            ];
            // 基础校验：标题必填
            if (empty($data['title'])) {
                return $this->error('任务标题不能为空');
            }
            // 执行类校验：防止 execute 被写成任意类名
            if (!$this->checkExecute($data['execute'])) {
                return $this->error('任务执行类不存在或命名空间不合法');
            }
            // 周期枚举校验
            $cycles = ['hour', 'day', 'week', 'month', 'minute-n', 'hour-n', 'day-n'];
            if (!in_array($data['cycle'], $cycles, true)) {
                return $this->error('任务周期不合法');
            }
            // 数值范围校验（intval + 范围钳制）
            $data['day'] = max(0, min(31, intval($data['day'])));
            $data['hour'] = max(0, min(23, intval($data['hour'])));
            $data['minute'] = max(0, min(59, intval($data['minute'])));
            $data['status'] = in_array(intval($data['status']), [-1, 0, 1], true) ? intval($data['status']) : 1;

            $result = $this->CrontabModel->edit($data);
            if ($result) {
                return $this->success('设置成功', '', url('list'));
            }
            return $this->error('网路异常，请稍后再试');
        }
        $id = input('id', 0);
        $data = [];
        if (!empty($id)) {
            $data = $this->CrontabModel->getDataById($id);
            if ($data) {
                $data = $data->toArray();
            }
        }

        return $this->success('success', $data);
    }

    /**
     * 任务日志
     */
    public function log()
    {
        $cid = input('cid', 0, 'intval');
        $runNo = input('run_no', '', 'trim');
        $status = input('status', '', 'trim');
        $keyword = input('keyword', '', 'trim');
        $start = input('start', 0, 'intval');
        $end = input('end', 0, 'intval');
        if ($cid > 0 && !$this->checkTaskOwner($cid)) {
            return $this->error('任务不存在或无权查看');
        }
        $map = [
            ['shopid', '=', $this->shopid],
        ];
        if ($status === '0' || $status === '1') {
            $map[] = ['status', '=', (int)$status];
        } else {
            $map[] = ['status', 'between', [0, 1]];
        }
        if ($cid > 0) {
            $map[] = ['cid', '=', $cid];
        }
        if ($runNo !== '') {
            $map[] = ['run_no', '=', $runNo];
        }
        if ($keyword !== '') {
            $map[] = ['description', 'like', '%' . addcslashes($keyword, '%_\\') . '%'];
        }
        if ($start > 0) {
            $map[] = ['create_time', '>=', $start];
        }
        if ($end > 0) {
            $map[] = ['create_time', '<=', $end];
        }
        $rows = input('rows', 10, 'intval');
        $list = $this->CrontabLogModel->getListByPage($map, 'id DESC', '*', $rows)->toArray();

        // json response
        return $this->success('success', $list);
    }

    /**
     * 运行记录列表
     */
    public function runs()
    {
        $cid = input('cid', 0, 'intval');
        $status = input('status', '', 'trim');
        $trigger = input('trigger_type', '', 'trim');
        $start = input('start', 0, 'intval');
        $end = input('end', 0, 'intval');
        $rows = input('rows', 20, 'intval');
        if ($cid > 0 && !$this->checkTaskOwner($cid)) {
            return $this->error('任务不存在或无权查看');
        }

        $map = [['shopid', '=', $this->shopid]];
        if ($cid > 0) {
            $map[] = ['cid', '=', $cid];
        }
        if ($status !== '') {
            $map[] = ['status', '=', intval($status)];
        }
        if ($trigger !== '') {
            $map[] = ['trigger_type', '=', $trigger];
        }
        if ($start > 0) {
            $map[] = ['create_time', '>=', $start];
        }
        if ($end > 0) {
            $map[] = ['create_time', '<=', $end];
        }

        $list = (new CrontabRun())->getListByPage($map, 'id DESC', '*', $rows)->toArray();
        $parentIds = [];
        foreach ($list['data'] as $item) {
            $parentId = intval($item['parent_run_id'] ?? 0);
            if ($parentId > 0) {
                $parentIds[$parentId] = $parentId;
            }
        }
        $parents = [];
        if ($parentIds) {
            $parentRows = CrontabRun::whereIn('id', array_values($parentIds))
                ->field('id,run_no,status,trigger_type')->select();
            foreach ($parentRows as $parentRow) {
                $parents[intval($parentRow['id'])] = $parentRow->toArray();
            }
        }
        foreach ($list['data'] as &$item) {
            $item['status_str'] = $this->runStatusText((int)($item['status'] ?? -1));
            $item['started_at_str'] = !empty($item['started_at']) ? date('Y-m-d H:i:s', $item['started_at']) : '';
            $item['finished_at_str'] = !empty($item['finished_at']) ? date('Y-m-d H:i:s', $item['finished_at']) : '';
            $item['duration_ms'] = intval($item['duration_ms'] ?? 0);
            $item['duration_str'] = $item['duration_ms'] >= 1000
                ? round($item['duration_ms'] / 1000, 2) . 's'
                : $item['duration_ms'] . 'ms';
            $parentId = intval($item['parent_run_id'] ?? 0);
            $item['parent_run_no'] = $parents[$parentId]['run_no'] ?? '';
            $item['parent_status_str'] = isset($parents[$parentId])
                ? $this->runStatusText((int)($parents[$parentId]['status'] ?? -1))
                : '';
        }
        unset($item);

        return $this->success('success', $list);
    }

    /**
     * 运行详情
     */
    public function runDetail()
    {
        $runNo = input('run_no', '', 'trim');
        if ($runNo === '') {
            return $this->error('参数错误');
        }
        $run = CrontabRun::getByRunNo($runNo);
        if (!$run || intval($run['shopid'] ?? -1) !== intval($this->shopid)) {
            return $this->error('运行记录不存在或无权查看');
        }
        $run['status_str'] = $this->runStatusText((int)($run['status'] ?? -1));
        $run['started_at_str'] = !empty($run['started_at']) ? date('Y-m-d H:i:s', $run['started_at']) : '';
        $run['finished_at_str'] = !empty($run['finished_at']) ? date('Y-m-d H:i:s', $run['finished_at']) : '';
        $durationMs = intval($run['duration_ms'] ?? 0);
        $run['duration_ms'] = $durationMs;
        $run['duration_str'] = $durationMs > 0
            ? ($durationMs >= 1000 ? round($durationMs / 1000, 2) . 's' : $durationMs . 'ms')
            : '';

        $logs = $this->CrontabLogModel->where('run_no', $runNo)->order('id', 'desc')->limit(50)->select()->toArray();
        $logsTimeFallback = false;
        // 升级前的 handler 日志没有 run_no，按任务 + 店铺 + 本次执行时间窗兜底归集；
        // 只在本条运行记录没有关联日志时启用，避免把相邻执行日志重复算进来。
        if (!$logs) {
            $start = intval($run['started_at'] ?: $run['scheduled_at'] ?: $run['create_time']);
            $end = intval($run['finished_at'] ?: time());
            if ($start > 0 && $end >= $start) {
                $logs = $this->CrontabLogModel
                    ->where('run_no', '')
                    ->where('cid', intval($run['cid']))
                    ->where('shopid', intval($run['shopid']))
                    ->where('create_time', 'between', [$start, $end])
                    ->order('id', 'desc')
                    ->limit(50)
                    ->select()
                    ->toArray();
                $logsTimeFallback = !empty($logs);
            }
        }
        $parent = null;
        if (!empty($run['parent_run_id'])) {
            $parentRow = CrontabRun::where('id', intval($run['parent_run_id']))->find();
            $parent = $parentRow ? $parentRow->toArray() : null;
            if ($parent) {
                $parent['status_str'] = $this->runStatusText((int)($parent['status'] ?? -1));
                $parent['started_at_str'] = !empty($parent['started_at']) ? date('Y-m-d H:i:s', $parent['started_at']) : '';
            }
        }

        $children = [];
        if (!empty($run['id'])) {
            $childRows = CrontabRun::where('parent_run_id', intval($run['id']))->order('id', 'asc')->limit(20)->select();
            foreach ($childRows as $childRow) {
                $child = $childRow->toArray();
                $child['status_str'] = $this->runStatusText((int)($child['status'] ?? -1));
                $child['started_at_str'] = !empty($child['started_at']) ? date('Y-m-d H:i:s', $child['started_at']) : '';
                $child['duration_str'] = intval($child['duration_ms'] ?? 0) >= 1000
                    ? round(intval($child['duration_ms']) / 1000, 2) . 's'
                    : intval($child['duration_ms'] ?? 0) . 'ms';
                $children[] = $child;
            }
        }

        return $this->success('success', [
            'run' => $run,
            'logs' => $logs,
            'logs_time_fallback' => $logsTimeFallback,
            'parent' => $parent,
            'children' => $children,
        ]);
    }

    /**
     * 运行概览
     */
    public function overview()
    {
        $today = (int)strtotime(date('Y-m-d 00:00:00'));
        $enabled = $this->CrontabModel->where('status', 1)->where('shopid', $this->shopid)->count();
        $success = CrontabRun::where('shopid', $this->shopid)->where('status', 2)
            ->where('create_time', '>=', $today)->count();
        $failed = CrontabRun::where('shopid', $this->shopid)->whereIn('status', [3, 6])
            ->where('create_time', '>=', $today)->count();

        // 看门狗未部署时，失联 worker 不会被标记 stale；这里仍按心跳时间判断存活，
        // 所以页面能显示“心跳异常”，但不会主动发告警。
        $workers = CrontabWorker::active();
        usort($workers, function ($a, $b) {
            return intval($b['last_heartbeat_at'] ?? 0) <=> intval($a['last_heartbeat_at'] ?? 0);
        });
        $worker = $workers[0] ?? null;

        // 调度器加载的是全库任务，配置版本必须用同一份全量任务计算；
        // 若用本店任务对比全局 worker hash，多店场景下会恒为 stale。
        $allTasks = $this->CrontabModel->where('status', 1)
            ->field('id,shopid,execute,cycle,day,hour,minute,status')->select()->toArray();
        $version = CrontabSchedule::configHash($allTasks);

        return $this->success('success', [
            'enabled' => $enabled,
            'success_today' => $success,
            'failed_today' => $failed,
            'success_rate_today' => ($success + $failed) > 0 ? (int)round($success * 100 / ($success + $failed)) : null,
            'worker' => $worker ? [
                'worker_id' => $worker['worker_id'] ?? '',
                'host' => $worker['host'] ?? '',
                'pid' => intval($worker['pid'] ?? 0),
                'last_heartbeat_at' => intval($worker['last_heartbeat_at'] ?? 0),
                'last_heartbeat_str' => !empty($worker['last_heartbeat_at']) ? date('Y-m-d H:i:s', $worker['last_heartbeat_at']) : '',
                'loaded_tasks' => intval($worker['loaded_tasks'] ?? 0),
                'config_version' => $worker['config_version'] ?? '',
            ] : null,
            'worker_alive' => $worker ? (time() - intval($worker['last_heartbeat_at'] ?? 0) <= 180) : false,
            'config_stale' => $worker ? (($worker['config_version'] ?? '') !== $version) : false,
        ]);
    }

    /**
     * 告警规则读取/保存
     */
    public function alertRule()
    {
        $cid = input('cid', 0, 'intval');
        if (request()->isPost()) {
            $scope = input('scope', 'global', 'trim');
            if (!in_array($scope, ['global', 'shop', 'task'], true)) {
                return $this->error('规则范围不合法');
            }
            $ruleId = input('id', 0, 'intval');

            // 更新已有规则时按原记录归属校验，禁止用任意 id 覆盖他店/全局规则
            if ($ruleId > 0) {
                $existing = CrontabAlertRule::where('id', $ruleId)->find();
                if (!$existing) {
                    return $this->error('告警规则不存在');
                }
                $existing = $existing->toArray();
                $existingScope = (string)($existing['scope'] ?? 'global');
                if ($existingScope === 'global') {
                    if (intval($this->shopid) !== 0) {
                        return $this->error('无权修改全局规则');
                    }
                    $scope = 'global';
                    $cid = 0;
                } elseif ($existingScope === 'shop') {
                    if (intval($existing['shopid']) !== intval($this->shopid)) {
                        return $this->error('无权修改该店铺规则');
                    }
                    $scope = 'shop';
                    $cid = 0;
                } else {
                    if (intval($existing['shopid']) !== intval($this->shopid)
                        || !$this->checkTaskOwner(intval($existing['cid'] ?? 0))) {
                        return $this->error('无权修改该任务规则');
                    }
                    $scope = 'task';
                    $cid = intval($existing['cid'] ?? 0);
                }
            } elseif ($scope === 'global' && intval($this->shopid) !== 0) {
                return $this->error('无权修改全局规则');
            } elseif ($scope === 'task' && !$this->checkTaskOwner($cid)) {
                return $this->error('任务不存在或无权配置');
            }

            $channels = input('channels/a', []);
            if (empty($channels)) {
                $channels = ['inbox'];
            }
            CrontabAlertRule::saveRule([
                'id'               => $ruleId,
                'scope'            => $scope,
                'shopid'           => $scope === 'global' ? 0 : intval($this->shopid),
                'cid'              => $scope === 'task' ? $cid : 0,
                'channels'         => $channels,
                'receivers'        => input('receivers/a', []),
                'threshold'        => input('threshold', 1, 'intval'),
                'window_minutes'   => input('window_minutes', 30, 'intval'),
                'cooldown_minutes' => input('cooldown_minutes', 30, 'intval'),
                'severity'         => input('severity', 'warning', 'trim'),
                'status'           => input('status', 1, 'intval'),
            ]);

            return $this->success('保存成功');
        }

        if ($cid > 0 && !$this->checkTaskOwner($cid)) {
            return $this->error('任务不存在或无权查看');
        }

        return $this->success('success', ['rules' => CrontabAlertRule::allForTask(intval($this->shopid), $cid)]);
    }

    /**
     * 依赖关系读取/保存
     */
    public function dependency()
    {
        $cid = input('cid', 0, 'intval');
        $task = $cid > 0 ? $this->CrontabModel->where('id', $cid)->field('id,shopid,title')->find() : null;
        if (!$task || intval($task['shopid']) !== intval($this->shopid)) {
            return $this->error('任务不存在或无权配置');
        }
        $taskShopid = intval($task['shopid']);

        if (!request()->isPost()) {
            $edges = CrontabDependency::allEdges($taskShopid, $cid);
            $titles = [];
            if ($edges) {
                $upstreamIds = array_values(array_unique(array_map(static fn($e) => intval($e['depends_on_cid']), $edges)));
                $rows = $this->CrontabModel->whereIn('id', $upstreamIds)->field('id,title,status,cycle')->select();
                foreach ($rows as $row) {
                    $titles[intval($row['id'])] = [
                        'title'  => (string)$row['title'],
                        'status' => intval($row['status']),
                        'cycle'  => (string)$row['cycle'],
                    ];
                }
            }
            foreach ($edges as &$edge) {
                $up = intval($edge['depends_on_cid']);
                $edge['upstream_title'] = $titles[$up]['title'] ?? ('任务 #' . $up);
                $edge['upstream_status'] = $titles[$up]['status'] ?? -1;
                $edge['upstream_cycle'] = $titles[$up]['cycle'] ?? '';
            }
            unset($edge);

            return $this->success('success', ['edges' => $edges]);
        }

        $raw = input('edges', []);
        if (!is_array($raw)) {
            return $this->error('依赖参数格式不正确');
        }
        $raw = array_slice($raw, 0, 20);
        $clean = [];
        $seen = [];
        foreach ($raw as $edge) {
            $upstream = intval($edge['depends_on_cid'] ?? 0);
            if ($upstream <= 0 || $upstream === $cid || isset($seen[$upstream])) {
                continue;
            }
            $upTask = $this->CrontabModel->where('id', $upstream)->field('id,shopid,title')->find();
            if (!$upTask) {
                return $this->error('上游任务 #' . $upstream . ' 不存在');
            }
            if (intval($upTask['shopid']) !== $taskShopid) {
                return $this->error('上游任务 #' . $upstream . ' 不属于当前店铺');
            }
            try {
                if (CrontabDependency::wouldCycle($taskShopid, $cid, $upstream)) {
                    return $this->error('依赖关系会形成环：任务 #' . $upstream . ' 已直接或间接依赖当前任务');
                }
            } catch (\Throwable $e) {
                return $this->error('依赖关系校验失败，请稍后重试');
            }
            $seen[$upstream] = true;
            $clean[] = [
                'depends_on_cid'  => $upstream,
                'mode'            => in_array($edge['mode'] ?? '', ['all_success', 'any_success', 'always'], true)
                    ? $edge['mode'] : 'all_success',
                'max_wait_minutes' => min(1440, max(1, intval($edge['max_wait_minutes'] ?? 60))),
                'enabled'         => intval($edge['enabled'] ?? 1) === 1 ? 1 : 0,
            ];
        }

        try {
            CrontabDependency::saveEdges($taskShopid, $cid, $clean);
        } catch (\Throwable $e) {
            return $this->error('保存失败：' . $e->getMessage());
        }

        return $this->success('保存成功');
    }

    protected function runStatusText(int $status): string
    {
        $map = [
            0 => '排队', 1 => '运行中', 2 => '成功', 3 => '失败',
            4 => '阻断', 5 => '跳过', 6 => '超时',
        ];

        return $map[$status] ?? '未知';
    }

    /**
     * 当前操作人信息
     */
    protected function operatorInfo(): array
    {
        $uid = (int)get_uid();
        $name = '';
        if ($uid > 0) {
            $user = query_user($uid, ['nickname', 'username']);
            if (is_array($user)) {
                $name = (string)($user['nickname'] ?? '') ?: (string)($user['username'] ?? '');
            }
        }

        return [$uid, $name];
    }

    /**
     * 立即执行 / 按时间窗补跑：先落 queued 记录，由调度器拉取
     */
    public function run()
    {
        $cid = input('id', 0, 'intval');
        $reason = input('reason', '', 'trim');
        if ($reason === '') {
            return $this->error('请填写执行原因');
        }
        if (!$this->checkTaskOwner($cid)) {
            return $this->error('任务不存在或无权执行');
        }
        $task = $this->CrontabModel->where('id', $cid)
            ->field('id,shopid,execute,cycle,day,hour,minute,status')->find();
        if (intval($task['status'] ?? 0) !== 1) {
            return $this->error('任务未启用，无法执行');
        }

        $now = time();
        $pending = Db::name('crontab_run')->where('cid', $cid)
            ->where('trigger_type', 'manual')->whereIn('status', [CrontabRun::STATUS_QUEUED, CrontabRun::STATUS_RUNNING])
            ->where('create_time', '>', $now - 60)->find();
        if ($pending) {
            return $this->error('已有待执行的手动任务，请稍后再试');
        }
        $anchor = $now;
        $cycleKey = CrontabSchedule::cycleKey($task->toArray(), $anchor);
        $attempt = 1 + (int)Db::name('crontab_run')
            ->where('cid', $cid)->where('trigger_type', 'manual')->where('cycle_key', $cycleKey)->max('attempt');

        $params = input('params', []);
        if (is_string($params)) {
            $decoded = json_decode($params, true);
            $params = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($params)) {
            $params = [];
        }

        [$operatorId, $operatorName] = $this->operatorInfo();
        $runNo = CrontabRun::makeRunNo();
        $runId = CrontabRun::add([
            'run_no'       => $runNo,
            'shopid'       => intval($task['shopid']),
            'cid'          => $cid,
            'execute'      => (string)$task['execute'],
            'trigger_type' => 'manual',
            'cycle_key'    => $cycleKey,
            'attempt'      => $attempt,
            'status'       => CrontabRun::STATUS_QUEUED,
            'scheduled_at' => $now,
            'params'       => json_encode(CrontabRunner::sanitizeForStorage($params), JSON_UNESCAPED_UNICODE),
            'operator_id'  => $operatorId,
            'operator_name'=> $operatorName,
            'reason'       => mb_substr($reason, 0, 255),
        ]);
        if (!$runId) {
            return $this->error('加入执行队列失败，请稍后重试');
        }

        return $this->success('已加入执行队列', ['run_no' => $runNo]);
    }

    /**
     * 基于失败/超时/阻断记录补跑
     */
    public function runRetry()
    {
        $runId = input('run_id', 0, 'intval');
        $reason = input('reason', '', 'trim');
        if ($reason === '') {
            return $this->error('请填写补跑原因');
        }
        $run = CrontabRun::where('id', $runId)->find();
        if (!$run || intval($run['shopid'] ?? -1) !== intval($this->shopid)) {
            return $this->error('运行记录不存在或无权补跑');
        }
        if (!in_array(intval($run['status'] ?? -1), [3, 4, 6], true)) {
            return $this->error('仅失败、阻断或超时的记录可以补跑');
        }
        $cid = intval($run['cid'] ?? 0);
        if (!$this->checkTaskOwner($cid)) {
            return $this->error('任务不存在或无权执行');
        }
        $task = $this->CrontabModel->where('id', $cid)
            ->field('id,shopid,execute,cycle,day,hour,minute,status')->find();
        if (intval($task['status'] ?? 0) !== 1) {
            return $this->error('任务未启用，无法补跑');
        }

        $pending = Db::name('crontab_run')->where('cid', $cid)
            ->where('trigger_type', 'manual')->whereIn('status', [CrontabRun::STATUS_QUEUED, CrontabRun::STATUS_RUNNING])
            ->where('create_time', '>', time() - 60)->find();
        if ($pending) {
            return $this->error('已有待执行的手动任务，请稍后再试');
        }
        $cycleKey = (string)($run['cycle_key'] ?? '');
        $attempt = max(
            intval($run['attempt'] ?? 1) + 1,
            1 + (int)Db::name('crontab_run')
                ->where('cid', $cid)->where('trigger_type', 'manual')->where('cycle_key', $cycleKey)->max('attempt')
        );
        $params = json_decode((string)($run['params'] ?? ''), true);
        $params = is_array($params) ? $params : [];

        [$operatorId, $operatorName] = $this->operatorInfo();
        $runNo = CrontabRun::makeRunNo();
        $newRunId = CrontabRun::add([
            'run_no'        => $runNo,
            'shopid'        => intval($task['shopid']),
            'cid'           => $cid,
            'execute'       => (string)$task['execute'],
            'trigger_type'  => 'manual',
            'cycle_key'     => $cycleKey,
            'attempt'       => $attempt,
            'parent_run_id' => $runId,
            'status'        => CrontabRun::STATUS_QUEUED,
            'scheduled_at'  => time(),
            'params'        => json_encode(CrontabRunner::sanitizeForStorage($params), JSON_UNESCAPED_UNICODE),
            'operator_id'   => $operatorId,
            'operator_name' => $operatorName,
            'reason'        => mb_substr($reason, 0, 255),
        ]);
        if (!$newRunId) {
            return $this->error('加入补跑队列失败，请稍后重试');
        }

        return $this->success('已加入补跑队列', ['run_no' => $runNo]);
    }

    /**
     * 设置状态
     */
    public function status()
    {
        $ids = input('ids');
        !is_array($ids) && $ids = explode(',', (string)$ids);
        $ids = array_map('intval', (array)$ids);
        if (empty($ids)) {
            return $this->error('参数错误');
        }
        $status = input('status', 0, 'intval');
        $title = '更新';
        if ($status == 0) {
            $title = '禁用';
        }
        if ($status == 1) {
            $title = '启用';
        }
        if ($status == -1) {
            $title = '删除';
        }
        $data['status'] = $status;

        // 归属校验：仅允许操作本店（含平台 shopid=0）任务，防止多店管理员越权
        $res = $this->CrontabModel->where('id', 'in', $ids)
            ->where('shopid', $this->shopid)
            ->update($data);
        if ($res) {
            return $this->success($title . '成功');
        } else {
            return $this->error($title . '失败');
        }
    }

    /**
     * 清空日志表 / 按保留期清理历史数据
     */
    public function clear()
    {
        $mode = input('mode', 'all', 'trim');
        if ($mode === 'retention') {
            $logDays = input('log_days', 0, 'intval');
            $runDays = input('run_days', 0, 'intval');
            $preview = input('preview', 0, 'intval') === 1;

            try {
                if ($preview) {
                    return $this->success('success', CrontabRetention::preview($logDays, $runDays, intval($this->shopid)));
                }

                $result = CrontabRetention::purge($logDays, $runDays, intval($this->shopid));
                if (!empty($result['locked'])) {
                    return $this->success('已有清理任务正在执行，本次未删除数据', $result);
                }

                return $this->success('历史数据清理完成', $result);
            } catch (\Throwable $e) {
                return $this->error('清理失败：' . $e->getMessage());
            }
        }

        // 按当前店铺清理，避免多店环境下清空其他店铺日志
        Db::name('crontab_log')->where('shopid', intval($this->shopid))->delete();

        return $this->success('当前店铺任务日志已清空');
    }
}
