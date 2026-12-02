<?php

namespace app\common\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Argument;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;
use think\facade\Log;
use Workerman\Lib\Timer;
use Workerman\Worker;
use app\common\model\Crontab as CrontabModel;
use app\common\model\CrontabLog;
use app\common\model\CrontabRun;
use app\common\model\CrontabWorker;
use app\common\service\CrontabRunner;
use app\common\service\CrontabSchedule;

/**
 * 定时任务调度器（Workerman 单 worker）
 *
 * 负责 cron/间隔任务调度、心跳写入和 queued 队列拉取。
 * 运行超时、漏跑、心跳异常的外部巡检由可选的 CrontabWatchdog 负责；
 * 当前部署不启用看门狗，因此这些异常只能通过管理端页面或人工日志发现。
 */
class Crontab extends Command
{
    /** 支持的操作 */
    const ACTIONS = ['start', 'stop', 'restart', 'reload', 'status', 'connections'];

    protected $interval;
    protected $CrontabModel; //计划任务模型

    /** 管理端排队记录的有效期（秒）：超过后不再执行，避免调度器恢复后补跑很早以前的手动任务 */
    const QUEUE_EXPIRE = 1800;

    /** 模块安装状态缓存有效期（秒）：运行中卸载模块后最迟一个周期内停止调度 */
    const MODULE_CACHE_TTL = 60;

    /** 基础框架目录：不受模块安装状态约束 */
    const CORE_MODULE_DIRS = ['common', 'admin', 'api', 'ucenter', 'index'];

    /** 模块安装状态缓存：[模块名 => 是否已安装] */
    protected $moduleSetupMap = null;

    /** 模块安装状态缓存时间戳 */
    protected $moduleSetupCacheAt = 0;

    /** 当前 worker 加载的任务数 */
    protected $loadedTasks = 0;

    /** 当前启用任务配置版本 */
    protected $configVersion = '';

    public function __construct()
    {
        parent::__construct();
        $this->CrontabModel = new CrontabModel();
    }

    protected function configure()
    {
        // 指令配置 php think crontab start --d 守护进程启动
        $this->setName('crontab')
            ->addArgument('action', Argument::OPTIONAL, 'start/stop/restart/reload/status/connections', 'start')
            ->addOption('daemon', 'd', Option::VALUE_NONE, 'Run the crontab server in daemon mode (Linux only).')
            ->setDescription('开启/关闭/重启 定时任务');
    }

    /**
     * 是否 Windows 环境
     * Workerman 在 Windows / Linux 下的启动方式、命令解析、信号机制完全不同
     *
     * @return bool
     */
    protected function isWindows()
    {
        return DIRECTORY_SEPARATOR === '\\';
    }

    protected function execute(Input $input, Output $output)
    {
        $action = (string)$input->getArgument('action');
        if (!in_array($action, self::ACTIONS, true)) {
            $output->error('未知操作: ' . $action . '，可选: ' . implode(' / ', self::ACTIONS));
            return;
        }

        Worker::$pidFile = app()->getRootPath() . 'Crontab.pid';

        // 真实存在的入口文件（Windows 下 Workerman 靠 argv 中的真实文件识别启动项）
        $startFile = realpath(app()->getRootPath() . 'think');
        if ($startFile === false) {
            $startFile = app()->getRootPath() . 'think';
        }

        if ($this->isWindows()) {
            // Windows：Workerman 3.x 的 parseCommand 直接 return（不识别命令/信号/守护进程），
            // 且 forkWorkersForWindows 只有在「argv 中恰好 1 个真实文件」时才在当前进程内运行 worker。
            // 所以 argv 固定为 [真实 think 入口, start]（is_file 命中 → 直接 run()）；
            // stop/restart/status 由本类基于 pid 文件实现，否则 stop 会被当成 start 再拉起一份调度器。
            global $argv;
            $argv = [$startFile, 'start'];

            if ($action !== 'start' && !$this->handleWindowsAction($action, $output)) {
                return;
            }

            if ((bool)$input->getOption('daemon')) {
                $output->writeln('[提示] Windows 不支持 -d 守护进程模式，定时任务将以前台进程运行（Ctrl+C 退出）');
            }

            $pid = $this->readPid();
            if ($pid && $this->isProcessAlive($pid)) {
                $output->writeln('定时任务已在运行 (PID: ' . $pid . ')，如需重启请执行 php think crontab restart');
                return;
            }
            @unlink(Worker::$pidFile);
        } else {
            // Linux：Workerman 依赖 argv[1] 识别 start/stop/restart/reload/status/connections，
            // argv[0] 保留真实入口文件（status/restart 会复用该路径）；守护进程由 Worker::$daemonize 控制
            global $argv;
            $argv = [$startFile, $action];
            if ((bool)$input->getOption('daemon')) {
                Worker::$daemonize = true;
            }
        }

        //创建定时器任务
        $task = new Worker();
        $task->name = 'Crontab';
        $task->count = 1;
        $task->onWorkerStart = [$this, 'start'];
        $task->runAll();
    }

    /**
     * Windows 下的非 start 操作
     *
     * @param string $action
     * @param Output $output
     * @return bool true=继续启动调度器（restart），false=已处理完成
     */
    protected function handleWindowsAction($action, Output $output)
    {
        switch ($action) {
            case 'stop':
                $this->stopWindows($output);
                return false;
            case 'restart':
                $this->stopWindows($output);
                return true;
            case 'status':
                $pid = $this->readPid();
                $output->writeln($pid && $this->isProcessAlive($pid)
                    ? '定时任务运行中 (PID: ' . $pid . ')'
                    : '定时任务未运行');
                return false;
            default: // reload / connections 依赖 Linux 信号机制
                $output->writeln('[提示] Windows 不支持 ' . $action . '，请使用 restart');
                return false;
        }
    }

    /**
     * Windows 下按 pid 文件结束调度器进程
     *
     * @param Output $output
     * @return void
     */
    protected function stopWindows(Output $output)
    {
        $pid = $this->readPid();
        if (!$pid || !$this->isProcessAlive($pid)) {
            @unlink(Worker::$pidFile);
            $output->writeln('定时任务未运行');
            return;
        }

        if (!function_exists('exec')) {
            $output->error('当前 PHP 禁用了 exec，无法结束进程，请手动结束 PID: ' . $pid);
            return;
        }

        $result = [];
        $code = 1;
        exec('taskkill /F /T /PID ' . $pid . ' 2>NUL', $result, $code);
        // 等待进程真正退出，避免 restart 后误判「已在运行」
        for ($i = 0; $i < 10 && $this->isProcessAlive($pid); $i++) {
            usleep(200000);
        }
        @unlink(Worker::$pidFile);

        if ($code === 0) {
            $output->writeln('定时任务已停止 (PID: ' . $pid . ')');
        } else {
            $output->error('停止失败，请手动结束进程 PID: ' . $pid);
        }
    }

    /**
     * 读取 pid 文件中的进程号
     *
     * @return int
     */
    protected function readPid()
    {
        $pidFile = Worker::$pidFile;
        if (!$pidFile || !is_file($pidFile)) {
            return 0;
        }
        $pid = intval(trim((string)@file_get_contents($pidFile)));
        return $pid > 0 ? $pid : 0;
    }

    /**
     * Windows 下判断进程是否存活
     *
     * @param int $pid
     * @return bool
     */
    protected function isProcessAlive($pid)
    {
        $pid = intval($pid);
        if ($pid <= 0) {
            return false;
        }
        if (!function_exists('exec')) {
            return true; // 无法探测，保守认为仍在运行
        }
        $result = [];
        exec('tasklist /FI "PID eq ' . $pid . '" /NH 2>NUL', $result);
        foreach ($result as $line) {
            if (preg_match('/\b' . $pid . '\b/', $line)) {
                return true;
            }
        }
        return false;
    }

    /**
     * 校验任务执行类是否合法
     * 仅允许 app\{模块}\crontab\{类名} 命名空间下真实存在的类，防止数据库 execute 字段被污染导致任意类实例化
     *
     * @param string $execute
     * @return bool
     */
    protected function isValidTaskClass($execute)
    {
        $execute = (string)$execute;
        if (!preg_match('/^app\\\\[a-zA-Z0-9_]+\\\\crontab\\\\[A-Za-z0-9_]+$/', $execute)) {
            return false;
        }
        return class_exists($execute);
    }

    /**
     * 任务所属模块是否处于安装状态
     *
     * 基础框架目录（common/admin/api/ucenter/index）直接放行；其余目录一律视为模块目录，
     * 必须在 muucmf_module 中登记且 is_setup=1 才允许执行。无记录同样视为未安装，
     * 用于拦截「模块已卸载但定时任务行残留」或手工导入 SQL 产生的任务。
     *
     * @param string $execute
     * @return bool
     */
    protected function isModuleInstalled($execute)
    {
        if (!preg_match('/^app\\\\([a-zA-Z0-9_]+)\\\\crontab\\\\/', (string)$execute, $match)) {
            return false;
        }

        $name = $match[1];
        if (in_array($name, self::CORE_MODULE_DIRS, true)) {
            return true;
        }

        try {
            $map = $this->getModuleSetupMap();
        } catch (\Throwable $e) {
            // 模块表查询失败时放行，避免数据库短时不可用导致全部定时任务停摆
            return true;
        }

        return isset($map[$name]) && $map[$name] === true;
    }

    /**
     * 读取模块安装状态（带短时缓存，避免每个任务、每次调度都查库）
     *
     * @return array<string,bool> 模块名 => 是否已安装
     */
    protected function getModuleSetupMap()
    {
        $now = time();
        if ($this->moduleSetupMap !== null && $now - $this->moduleSetupCacheAt < self::MODULE_CACHE_TTL) {
            return $this->moduleSetupMap;
        }

        $map = [];
        $rows = Db::name('module')->field('name,is_setup')->select()->toArray();
        foreach ($rows as $row) {
            $map[(string)$row['name']] = intval($row['is_setup']) === 1;
        }

        $this->moduleSetupMap = $map;
        $this->moduleSetupCacheAt = $now;
        return $map;
    }

    /**
     * 安全执行任务：统一委托 CrontabRunner，异常不中断调度循环
     *
     * @param array $task
     * @return void
     */
    protected function runTask(array $task)
    {
        $now = time();
        $slot = CrontabSchedule::slotAt($task, $now);
        CrontabRunner::run(intval($task['id'] ?? 0), [
            'trigger_type' => 'schedule',
            'scheduled_at' => $slot,
            'cycle_key'    => CrontabSchedule::cycleKey($task, $slot),
        ]);
    }

    /**
     * 写调度器心跳（只写不判）
     *
     * 心跳超时判定由 CrontabWatchdog 负责，但看门狗是可选组件，当前部署未启用；
     * 未启用时心跳仅用于管理端展示 worker_alive，不会产生超时告警。
     */
    public function heartbeat()
    {
        $host = (string)(gethostname() ?: 'localhost');
        CrontabWorker::heartbeat(
            $host . '_' . getmypid(),
            (int)getmypid(),
            $host,
            $this->loadedTasks,
            $this->configVersion
        );
    }

    /**
     * 拉取管理端提交的 queued 运行记录
     *
     * 过期队列的收口依赖本 worker 存活；若 worker 已死亡且未部署看门狗，
     * 这些记录会一直停在 queued，没有外部进程代为失效。
     */
    public function pollQueued()
    {
        try {
            $rows = CrontabRun::where('status', CrontabRun::STATUS_QUEUED)
                ->order('id', 'asc')
                ->limit(20)
                ->select();
        } catch (\Throwable $e) {
            Log::warning('[crontab] 拉取排队运行记录失败：' . $e->getMessage());
            return;
        }

        foreach ($rows as $row) {
            $data = $row->toArray();
            $runNo = (string)($data['run_no'] ?? '');
            if ($runNo === '') {
                continue;
            }
            $createdAt = intval($data['create_time'] ?? 0);
            if ($createdAt > 0 && time() - $createdAt > self::QUEUE_EXPIRE) {
                try {
                    CrontabRun::updateByRunNo($runNo, [
                        'status'      => CrontabRun::STATUS_SKIPPED,
                        'finished_at' => time(),
                        'error_msg'   => '排队超过 ' . intdiv(self::QUEUE_EXPIRE, 60) . ' 分钟未执行，已失效',
                    ], [CrontabRun::STATUS_QUEUED]);
                } catch (\Throwable $e) {
                    Log::warning('[crontab] 过期排队记录收口失败：run_no=' . $runNo . ' ' . $e->getMessage());
                }
                continue;
            }

            $params = json_decode((string)($data['params'] ?? ''), true);
            try {
                CrontabRunner::run(intval($data['cid']), [
                    'trigger_type'  => (string)($data['trigger_type'] ?? 'manual'),
                    'scheduled_at'  => intval($data['scheduled_at'] ?? time()),
                    'cycle_key'     => (string)($data['cycle_key'] ?? ''),
                    'attempt'       => intval($data['attempt'] ?? 1),
                    'run_no'        => $runNo,
                    'params'        => is_array($params) ? $params : [],
                    'parent_run_id' => intval($data['parent_run_id'] ?? 0),
                    'operator_id'   => intval($data['operator_id'] ?? 0),
                    'operator_name' => (string)($data['operator_name'] ?? ''),
                    'reason'        => (string)($data['reason'] ?? ''),
                ]);
            } catch (\Throwable $e) {
                Log::warning('[crontab] 执行排队任务失败：run_no=' . $runNo . ' ' . $e->getMessage());
            }
        }
    }

    /**
     * @title 开启定时任务
     */
    public function start()
    {
        // Windows 下 Workerman 不会写主进程 pid（saveMasterPid 仅 Linux 生效），这里自行记录，
        // 供 stop / restart / status 使用
        if ($this->isWindows()) {
            @file_put_contents(Worker::$pidFile, (string)getmypid());
        }

        //查询任务队列
        $map = [
            ['status', '=', 1]
        ];
        $task_list = $this->CrontabModel->where($map)->field('id,shopid,execute,cycle,day,hour,minute,status')->select()->toArray();
        $this->loadedTasks = count($task_list);
        $this->configVersion = CrontabSchedule::configHash($task_list);
        Timer::add(60, [$this, 'heartbeat']);
        Timer::add(5, [$this, 'pollQueued']);
        foreach ($task_list as $index => $task) {
            //任务执行类合法性前置校验：不合法直接跳过，避免 fatal error 拖垮调度器
            if (!$this->isValidTaskClass($task['execute'])) {
                CrontabLog::addLog([
                    'shopid' => intval($task['shopid']),
                    'cid'    => intval($task['id']),
                    'description' => '任务执行类不合法或不存在，已跳过: ' . substr((string)$task['execute'], 0, 120),
                    'status' => 0,
                ]);
                continue;
            }
            // 所属模块未安装（任务行是卸载残留）时跳过且不写失败日志，避免每次启动产生噪音
            if (!$this->isModuleInstalled($task['execute'])) {
                continue;
            }
            // 统一由 CrontabSchedule 生成规则，避免调度器与页面/计算逻辑各写一套（此前 week 会落到 60 秒间隔）
            $rule = CrontabSchedule::toRule($task);
            if ($rule !== null) {
                //完整日期任务
                new \Workerman\Crontab\Crontab($rule, function () use ($task) {
                    $this->runTask($task); //处理任务（带校验与异常容错）
                });
                continue;
            }

            //N段时间执行
            $time_interval = CrontabSchedule::intervalSeconds($task);
            Timer::add($time_interval, function () use ($task) {
                $this->runTask($task); //处理任务（带校验与异常容错）
            });
        }
    }
}
