<?php

namespace app\admin\controller;

use app\admin\lib\Cloud;
use app\admin\lib\Upgrade as UpgradeServer;
use think\Exception;
use think\facade\Cache;
use think\facade\Db;
use think\facade\View;
use think\Response;

/**
 * 升级包制作规则
 * 压缩方式：zip
 */
class Update extends Admin
{
    private $UpgradeServer;
    public $app_name; //应用标识

    /**
     * 构造方法
     * @access public
     */
    public function __construct()
    {
        parent::__construct();

        $this->app_name = input('app_name', 'system') ?: 'system';
        $this->UpgradeServer = new UpgradeServer();
    }

    /**
     * 系统升级首页
     * @return [type] [description]
     */
    public function index()
    {
        // 设置页面title
        $this->setTitle('在线更新');
        // 读取本地版本号
        $local_version = $this->UpgradeServer->version($this->app_name);
        // 读取云端最新版本号
        $cloud_version = $this->UpgradeServer->cloudVersion([
            'app_name' => $this->app_name,
        ]);
        if (is_array($cloud_version) && !empty($cloud_version)) {
            $cloud_version = $cloud_version['data'];
        }
        // 是否可升级
        $upgrade = false;
        if (!empty($cloud_version['version'])) {
            $upgrade = get_upgrade_status($local_version, $cloud_version['version']);
        }

        //备份地址
        $backup_path = $this->app_name == 'system' ? '网站根目录->data->upgrade' : '网站根目录->app->' . $this->app_name . '->info->backup';

        // ajax请求返回
        if (request()->isAjax()) {
            $result = [
                'local_version' => $local_version,
                'cloud_version' => $cloud_version,
                'upgrade' => $upgrade,
                'backup_path' => $backup_path,
                'app_name' => $this->app_name,
                'scene' => 'upgrade',
                'frame' => $this->UpgradeServer->frame(),
            ];
            return $this->success('success', $result);
        }

        View::assign('localVersion', $local_version);
        View::assign('cloudVersion', $cloud_version);
        View::assign('upgrade', $upgrade);
        View::assign('appName', $this->app_name);
        View::assign('backupPath', $backup_path);

        return View::fetch();
    }

    /*开始在线更新数据*/
    public function start()
    {
        $version = input('version', '', 'text');
        $app_name = input('app_name', '', 'text');
        $scene = input('scene', 'upgrade', 'text');
        $frame = input('frame', $this->UpgradeServer->frame(), 'text');
        $this->setTitle('在线更新');

        View::assign([
            'appName' => $app_name,
            'frame' => $frame,
            'localVersion' => $this->UpgradeServer->version($app_name ?: 'system'),
            'upgradeVersion' => $version,
            'scene' => $scene,
            'authCode' => Cloud::authCode(),
            'cloud' => config('cloud.api')
        ]);

        return View::fetch();
    }

    /**
     * 获取升级包
     */
    public function package()
    {
        $version = input('version');
        $app_name = input('app_name');
        $scene = input('scene', 'upgrade', 'text');
        // 到期/未授权/未激活的应用禁止获取安装、升级包（升级按钮仍展示，拦截在执行环节）
        if (!empty($app_name) && $app_name !== 'system') {
            $state = (new Cloud())->appState($app_name);
            if ($state['state'] !== 'ok') {
                // 操作级拦截：仅返回提示文案，不携带授权失败标识 data，
                // 避免前端全局拦截器跳转授权页，让用户在升级/安装弹窗内看到失败原因
                return json([
                    'code' => 0,
                    'msg'  => Cloud::stateMessage($state['state'], $scene === 'setup' ? 'install' : 'upgrade'),
                    'data' => '',
                ]);
            }
        }
        $auth_code = Cloud::authCode();
        // 生成请求json（安装场景不做删除文件回收）
        $result = $this->UpgradeServer->buildJson($app_name, $version, $auth_code, $scene);

        // 预检：依赖变化、目录权限、磁盘等硬性条件不满足时直接拒绝开始。
        // 注意 buildJson 已先落盘 manifests/ 与 removed/ 清单（apply 阶段要按文件读回），
        // 预检失败会留下这两份清单；下一次同版本升级会覆盖，不构成残留风险
        if (is_array($result) && (int) ($result['code'] ?? 0) === 200) {
            $files = $result['data']['data'] ?? [];
            $result['data']['preflight'] = $this->UpgradeServer->preflight(
                $app_name ?: 'system',
                is_array($files) ? $files : []
            );
            if (empty($result['data']['preflight']['ok'])) {
                $this->UpgradeServer->log($app_name ?: 'system', (string) $version, 'error', '升级预检未通过', [
                    'blockers' => $result['data']['preflight']['blockers'] ?? [],
                ]);
            }
            // 测试阶段（云端清单 status=6）：记下本次是测试版本，
            // 收尾写版本号时用本次实际安装的版本，而不是云端正式发布版本，
            // 否则装完测试版后本地版本号被写成正式版，后续「检查更新」会认为已是最新
            if ((int) ($result['data']['status'] ?? 0) === 6) {
                $this->UpgradeServer->updateState($app_name ?: 'system', (string) $version, function ($s) {
                    $s['is_test'] = true;
                    return $s;
                });
            }
            // 路径归属校验前置：包内混入应用目录之外的路径时，下载前就拒绝，
            // 不必等 apply 阶段再失败（云端包出错时用户能立刻看到原因）
            try {
                $this->UpgradeServer->assertApplyPaths($app_name ?: 'system', is_array($files) ? $files : []);
            } catch (\Throwable $e) {
                $this->UpgradeServer->log($app_name ?: 'system', (string) $version, 'error', '升级包路径归属校验未通过', [
                    'msg' => $e->getMessage(),
                ]);
                return json(['code' => 0, 'msg' => $e->getMessage(), 'data' => '']);
            }
        }

        return json($result);
    }

    /**
     * @title 更新
     * @return Response|void
     */
    public function upgrade()
    {
        if (request()->isAjax()) {
            $params = request()->param();
            $path = str_replace('\\', '/', (string) ($params['file'] ?? '')); //文件路径
            $md5 = strtolower((string) ($params['md5'] ?? '')); //文件md5
            $app_name = $this->app_name; //应用标识
            $version = (string) ($params['version'] ?? ''); //目标版本
            // 写入路径必须落在根目录内：拒绝绝对路径与目录穿越，防云端字节写到 webroot 之外
            if ($path === '' || strpos($path, '..') !== false
                || $path[0] === '/' || preg_match('#^[a-zA-Z]:#', $path)) {
                return $this->error('文件路径不合法');
            }

            $local_version = $this->UpgradeServer->version($app_name); //本地版本
            if (!get_upgrade_status($local_version, $version)) {
                return $this->success('已经是最新版本！', 'same_version');
            }

            try {
                //检查忽略文件
                if ($this->UpgradeServer->checkIgnoreFile($path) === true) {
                    return $this->success('success', '忽略的文件');
                }

                // 兼容旧版前端（含浏览器缓存的旧 JS）：未上报 total 时仍按原来的直接落盘流程执行，
                // 仅在写盘方式上退化为「临时文件 + rename」的原子写，避免半截文件。
                if (!isset($params['total'])) {
                    $local_path = root_path() . $path;
                    if (is_file($local_path) && md5_file($local_path) === $md5) {
                        return $this->success('success', false);
                    }
                    if (is_file($local_path)) {
                        $this->UpgradeServer->backup($local_path, $app_name);
                    }
                    $this->UpgradeServer->downFile([
                        'md5'      => $md5,
                        'app_name' => $app_name,
                        'version'  => $version,
                    ], $local_path);

                    return $this->success('success', true);
                }

                // 阶段 A：只下载到暂存区，运行目录保持不变
                $phase = isset($params['phase']) ? (int) $params['phase'] : null;
                $staged_path = $this->UpgradeServer->getStagePath($app_name, $version, $path);
                if (is_file($staged_path) && md5_file($staged_path) === $md5) {
                    $this->UpgradeServer->addStateFile($app_name, $version, $path, $md5, $phase);
                    return $this->success('success', false);
                }

                $this->UpgradeServer->downFile([
                    'md5'      => $md5,
                    'app_name' => $app_name,
                    'version'  => $version,
                ], $staged_path);
                $this->UpgradeServer->addStateFile($app_name, $version, $path, $md5, $phase);

                return $this->success('success', true);
            } catch (Exception $e) {
                $this->UpgradeServer->log($app_name, (string) ($version ?? ''), 'error', '下载升级文件失败：' . $e->getMessage(), [
                    'file' => $path ?? '',
                ]);
                return $this->result($e->getCode(), $e->getMessage());
            }
        }
    }

    /**
     * @title 分批应用暂存文件（原子替换）
     * @return Response|void
     */
    public function apply()
    {
        if (!request()->isAjax()) {
            return;
        }
        $app_name = $this->app_name;
        $version = (string) input('version', '', 'text');
        $limit = max(1, min(500, (int) input('limit', 100)));
        $reset = (int) input('reset', 0) === 1;

        try {
            $lock = $this->UpgradeServer->acquireLock($app_name);
            try {
                $state = $this->UpgradeServer->readState($app_name, $version);
                if (empty($state['files']) || !is_array($state['files'])) {
                    throw new Exception('没有待应用的升级文件，请先获取升级包');
                }

                $files = $this->UpgradeServer->sortApplyFiles($state['files']);
                // 路径归属校验：整份清单一并检查，出现不属于本应用的路径时一条文件都不写，
                // 避免「写了一半合法文件再撞越界」的半升级状态
                $this->UpgradeServer->assertApplyPaths($app_name, $files);
                $total = count($files);
                $cursor = $reset ? 0 : max(0, (int) ($state['apply_cursor'] ?? 0));
                $processed = 0;
                $errors = [];
                $consecutive_failures = 0;
                // 本次升级新建的文件（升级前不存在），回滚只允许删除这部分；
                // 状态里没有该键（补丁部署前产生的历史状态）时，回滚不删除任何无备份文件。
                $created = [];
                foreach ((array) ($state['created_files'] ?? []) as $created_name) {
                    if (is_string($created_name) && $created_name !== '') {
                        $created[$created_name] = true;
                    }
                }

                // 进入替换阶段：开启维护标志，租户端不会看到半新半旧的页面
                $this->UpgradeServer->updateState($app_name, $version, function ($s) use ($reset) {
                    if (($s['stage'] ?? '') !== 'applied') {
                        $s['stage'] = 'applying';
                    }
                    if ($reset) {
                        $s['apply_cursor'] = 0;
                        $s['apply_failed'] = [];
                    }
                    return $s;
                });
                $this->UpgradeServer->enableMaintenance($app_name, $version);

                while ($cursor < $total && $processed < $limit) {
                    $item = $files[$cursor];
                    $file_name = str_replace('\\', '/', (string) ($item['name'] ?? ''));
                    $is_new_file = $file_name !== '' && !is_file(root_path() . $file_name);
                    try {
                        $result = $this->UpgradeServer->applyFile($app_name, $version, $item);
                        $consecutive_failures = 0;
                        // 只有真正落盘的新建文件才记 created：ignored/skipped 都不会写文件
                        if ($is_new_file && $result === 'applied') {
                            $created[$file_name] = true;
                        }
                    } catch (\Throwable $e) {
                        $errors[] = [
                            'name'   => (string) ($item['name'] ?? ''),
                            'reason' => $e->getMessage(),
                        ];
                        $consecutive_failures++;
                    }
                    $cursor++;
                    $processed++;
                    // 连续失败通常意味着目录只读等系统性问题，停止放大
                    if ($consecutive_failures >= 10) {
                        break;
                    }
                }

                $done = $cursor >= $total;
                // 全部批次结束后以磁盘实际 md5 为准做一次全量校验，避免前几批的失败被本批成功掩盖
                if ($done) {
                    $bad = $this->UpgradeServer->verifyStateFiles($app_name, $version, ['files' => $files]);
                    // 合并而非覆盖：本批替换阶段的失败原因（暂存缺失、目录只读）是排障的关键线索，
                    // 旧实现用「文件校验不一致」整体覆盖，具体原因全丢，只能翻日志
                    $known = [];
                    foreach ($errors as $item) {
                        $known[(string) ($item['name'] ?? '')] = true;
                    }
                    foreach ($bad as $name) {
                        if (isset($known[$name])) {
                            continue;
                        }
                        $errors[] = ['name' => $name, 'reason' => '文件校验不一致'];
                    }
                }

                // 新版本已删除的文件：全部文件替换成功后才回收，移入备份区 __removed__ 可随回滚恢复
                $removed_moved = 0;
                $removed_errors = [];
                if ($done && empty($errors)) {
                    $removed_names = $this->UpgradeServer->readRemovedList($app_name, $version);
                    if (!empty($removed_names)) {
                        $removed_result = $this->UpgradeServer->applyRemoved($app_name, $version, $removed_names);
                        $removed_moved = (int) ($removed_result['moved'] ?? 0);
                        $removed_errors = $removed_result['errors'] ?? [];
                        $this->UpgradeServer->log($app_name, $version, 'remove', '删除文件回收完成', [
                            'moved'  => $removed_moved,
                            'failed' => count($removed_errors),
                        ]);
                    }
                }

                $state = $this->UpgradeServer->updateState($app_name, $version, function ($s) use ($cursor, $done, $errors, $created) {
                    $s['apply_cursor'] = $cursor;
                    $s['apply_failed'] = $errors;
                    $s['created_files'] = array_keys($created);
                    if ($done) {
                        $s['stage'] = empty($errors) ? 'applied' : 'failed';
                    } else {
                        $s['stage'] = 'applying';
                    }
                    return $s;
                });

                return $this->success('success', [
                    'stage'          => $state['stage'] ?? 'applying',
                    'cursor'         => $cursor,
                    'total'          => $total,
                    'done'           => $done,
                    'errors'         => $errors,
                    'removed'        => $removed_moved,
                    'removed_errors' => $removed_errors,
                ]);
            } finally {
                $this->UpgradeServer->releaseLock($lock);
            }
        } catch (Exception $e) {
            $this->UpgradeServer->log($app_name, $version, 'error', '应用升级文件失败：' . $e->getMessage());
            return $this->error($e->getMessage());
        }
    }

    /**
     * @title 查询升级状态（刷新页面后续传）
     * @return Response|void
     */
    public function state()
    {
        if (!request()->isAjax()) {
            return;
        }
        $version = (string) input('version', '', 'text');
        if ($version === '') {
            return $this->success('success', []);
        }
        return $this->success('success', $this->UpgradeServer->getStateSummary($this->app_name, $version));
    }

    /**
     * @title 回滚到升级前（按备份区整版恢复）
     * @return Response|void
     */
    public function rollback()
    {
        if (!request()->isAjax()) {
            return;
        }
        $app_name = $this->app_name;
        $version = (string) input('version', '', 'text');

        try {
            $lock = $this->UpgradeServer->acquireLock($app_name);
            try {
                $state = $this->UpgradeServer->readState($app_name, $version);
                if (empty($state['files']) || !is_array($state['files'])) {
                    throw new Exception('没有可回滚的升级记录');
                }

                // 阶段校验：只有真正动过文件的阶段才谈得上回滚。
                // 已回滚的记录重复点击会拿备份再覆盖一次，下载阶段回滚更是把暂存区当已替换
                $stage = (string) ($state['stage'] ?? '');
                if ($stage === 'rolledback') {
                    throw new Exception('本次升级已回滚，无需重复操作');
                }
                if (!in_array($stage, ['applying', 'applied', 'failed', 'finished'], true)) {
                    throw new Exception('当前升级尚未进入文件替换阶段（stage=' . ($stage === '' ? 'empty' : $stage) . '），无需回滚');
                }

                $restored = 0;
                $removed = 0;
                $kept = [];
                // 只删除「本次升级新建」的文件：无备份且不在 created 集合里，说明升级前就已存在，
                // 绝不删除（历史实现把这类文件当新文件 unlink，是数据丢失的根因）。
                $created = [];
                foreach ((array) ($state['created_files'] ?? []) as $created_name) {
                    if (is_string($created_name) && $created_name !== '') {
                        $created[$created_name] = true;
                    }
                }
                foreach (array_reverse($state['files']) as $item) {
                    $name = str_replace('\\', '/', (string) ($item['name'] ?? ''));
                    if ($name === '' || strpos($name, '..') !== false || $name[0] === '/') {
                        continue;
                    }
                    // 修复前留下的越界路径不参与回滚：既不还原也不删除应用目录外的文件
                    if (!$this->UpgradeServer->isAppWritablePath($app_name, $name)) {
                        $this->UpgradeServer->log($app_name, $version, 'rollback', '跳过不属于本应用的路径', ['name' => $name]);
                        continue;
                    }
                    $target = root_path() . $name;
                    $backup = $this->UpgradeServer->getBackupPath($app_name, $version, $name);
                    if (is_file($backup)) {
                        $this->UpgradeServer->ensureDir(dirname($target));
                        $tmp = $target . '.rollback_tmp';
                        if (!@copy($backup, $tmp) || !@rename($tmp, $target)) {
                            @unlink($tmp);
                            throw new Exception('回滚文件失败：' . $name);
                        }
                        $restored++;
                    } elseif (isset($created[$name])) {
                        // 本次升级新建的文件，回滚时移除
                        if (@unlink($target)) {
                            $removed++;
                        }
                    } elseif (is_file($target)) {
                        // 无备份且非本次新建：升级前已存在、未被替换（中途失败/中途回滚/被忽略），保留不动
                        $kept[] = $name;
                    }
                }

                $this->UpgradeServer->disableMaintenance();
                // 恢复被回收的删除文件（__removed__），保证回滚后与升级前完全一致
                $removed_result = $this->UpgradeServer->restoreRemoved($app_name, $version);
                $this->UpgradeServer->updateState($app_name, $version, function ($s) {
                    $s['stage'] = 'rolledback';
                    $s['apply_cursor'] = 0;
                    $s['apply_failed'] = [];
                    // 回滚后不再有「待补写版本号」：文件已退回旧版，版本号本就是旧值
                    $s['version_pending'] = false;
                    unset($s['version_written'], $s['version_written_at']);
                    return $s;
                });

                // 版本号一并回退：成功升级后回滚（stage=finished）时版本号已被写成新版，
                // 文件回旧版而版本号仍是新版，下次「检查更新」会永远显示已是最新。
                // 只认升级开始时记录的 from_version；历史状态没有该键就不猜，明确告知未回退
                $version_restored = false;
                $from_version = trim((string) ($state['from_version'] ?? ''));
                // 版本号待补写时本来就还是旧值，无需（也不应）再写一遍
                $version_pending = !empty($state['version_pending']);
                if ($stage === 'finished' && $version_pending) {
                    $this->UpgradeServer->log($app_name, $version, 'rollback', '版本号未写入（待补写），无需回退');
                } elseif ($stage === 'finished') {
                    if ($from_version === '') {
                        $this->UpgradeServer->log($app_name, $version, 'error', '回滚未回退版本号：缺少升级前版本记录');
                    } else {
                        try {
                            if ($app_name == 'system') {
                                $iniPath = root_path() . 'data/version.ini';
                                @file_put_contents($iniPath, $from_version);
                                $now = trim((string) @file_get_contents($iniPath));
                            } else {
                                Db::name('module')->where('name', '=', $app_name)->update(['version' => $from_version]);
                                $now = (string) Db::name('module')->where('name', '=', $app_name)->value('version');
                            }
                            $version_restored = ($now === $from_version);
                            if (!$version_restored) {
                                $this->UpgradeServer->log($app_name, $version, 'error', '回滚后版本号写入不一致', [
                                    'expect' => $from_version,
                                    'actual' => $now,
                                ]);
                            }
                        } catch (\Throwable $e) {
                            $this->UpgradeServer->log($app_name, $version, 'error', '回滚后版本号写入失败：' . $e->getMessage());
                        }
                    }
                }

                $this->UpgradeServer->log($app_name, $version, 'rollback', '回滚完成', [
                    'restored'         => $restored,
                    'removed'          => $removed,
                    'removed_restored' => (int) ($removed_result['restored'] ?? 0),
                    'kept'             => count($kept),
                    'failed'           => count($removed_result['errors'] ?? []),
                    'version_restored' => $version_restored,
                ]);

                $notes = [];
                if (!empty($kept)) {
                    $notes[] = count($kept) . ' 个升级前已存在的文件未删除，明细见升级日志';
                }
                if ($stage === 'finished') {
                    if ($version_pending) {
                        $notes[] = '版本号未写入（待补写），无需回退';
                    } else {
                        $notes[] = $version_restored
                            ? '版本号已退回 ' . $from_version
                            : '版本号未回退（缺少升级前版本记录或写入失败），请手动核对';
                    }
                }
                $msg = empty($notes) ? '回滚完成' : '回滚完成（' . implode('；', $notes) . '）';

                return $this->success($msg, [
                    'restored'         => $restored,
                    'removed'          => $removed,
                    'removed_restored' => (int) ($removed_result['restored'] ?? 0),
                    'kept'             => count($kept),
                    'kept_files'       => array_slice($kept, 0, 20),
                    'version_restored' => $version_restored,
                    'from_version'     => $from_version,
                ]);
            } finally {
                $this->UpgradeServer->releaseLock($lock);
            }
        } catch (Exception $e) {
            $this->UpgradeServer->log($app_name, $version, 'error', '回滚失败：' . $e->getMessage());
            return $this->error($e->getMessage());
        }
    }

    /**
     * @title 更新完成
     * @return Response|void
     */
    public function finish()
    {
        if (request()->isAjax()) {
            $params = request()->post();
            $version = (string) ($params['version'] ?? '');
            $skip = (int) ($params['skip'] ?? 0);
            // setup（云端新装）链路是 finish → module/install：此时业务表还没建，
            // 跑 upgrade.sql 会大面积报「表不存在」，既解决不了问题又掩盖真正的失败语句
            $scene = (string) ($params['scene'] ?? '');
            // 只补写版本号：文件与 SQL 早已完成，仅因云端版本号取不到而遗留时使用。
            // 走同一个 finish 入口（不新增路由，避免权限节点未登记导致 403）
            $only_version = (int) ($params['only_version'] ?? 0) === 1;

            try {
                $lock = $this->UpgradeServer->acquireLock($this->app_name);
                try {
                    // 状态校验：仍有文件未替换或校验不一致时，不允许写版本号
                    $state = $this->UpgradeServer->readState($this->app_name, $version);
                    if ($only_version) {
                        // 只补版本号必须建立在「文件已全部就绪」之上：
                        // 回滚过（rolledback）或仍在校验不一致状态时不允许写版本号
                        if (($state['stage'] ?? '') !== 'finished') {
                            throw new Exception('当前升级未处于「文件已就绪」状态，无法单独补写版本号');
                        }
                        if (empty($state['version_pending'])) {
                            throw new Exception('当前升级没有待补写的版本号');
                        }
                    }
                    if (!empty($state['files']) && ($state['stage'] ?? '') !== 'finished') {
                        $files_total = count($state['files']);
                        $cursor = (int) ($state['apply_cursor'] ?? 0);
                        if ($cursor < $files_total) {
                            throw new Exception('仍有 ' . ($files_total - $cursor) . ' 个文件未完成替换，请继续升级');
                        }
                        $bad = $this->UpgradeServer->verifyStateFiles($this->app_name, $version, $state);
                        if (!empty($bad)) {
                            throw new Exception('有 ' . count($bad) . ' 个文件校验不一致，请重试或回滚：'
                                . implode('、', array_slice($bad, 0, 3)));
                        }
                    }

                    //执行升级sql（单条失败继续执行，失败语句随结果返回）
                    //setup 场景跳过：新装结构由随后的 module/install 按 install.sql 建齐，
                    //已实测 install.sql 含 upgrade.sql 的全部列与索引，不需要在这里补
                    $sql_result = ['executed' => 0, 'skipped' => 0, 'errors' => []];
                    if ($scene !== 'setup' && !$only_version) {
                        $sql_result = $this->UpgradeServer->executeUpgradeSql($this->app_name, $version);
                    }

                    // 升级前的本地版本号，用于上报升级记录
                    $local_version = $skip === 0 ? $this->UpgradeServer->version($this->app_name) : '';

                    // 落一份「升级前版本」：成功后回滚要靠它把版本号一并退回。
                    // 否则文件回到旧版、版本号仍是新版，「检查更新」永远显示已是最新
                    if ($skip === 0 && $local_version !== '' && empty($state['from_version'])) {
                        $state = $this->UpgradeServer->updateState($this->app_name, $version, function ($s) use ($local_version) {
                            if (empty($s['from_version'])) {
                                $s['from_version'] = $local_version;
                            }
                            return $s;
                        });
                    }

                    // 更新版本号：以云端当前发布版本为准，不信任客户端提交值
                    $target_version = '';
                    // 降级标记：文件与 SQL 已完成，只是云端版本号取不到，记为「待补写」
                    $version_pending = false;
                    if ($skip === 0) {

                        if (!empty($state['is_test'])) {
                            // 测试阶段安装：本次清单来自云端测试版本行（status=6），
                            // 若仍写「云端正式版本号」，装完测试版后本地版本号就变成正式版，
                            // 后续检查更新会误判为已是最新版，测试版再也迭代不动
                            $target_version = trim((string) $version);
                            if ($target_version === '') {
                                throw new Exception('测试版本号缺失，请重新获取升级包');
                            }
                        } else {
                            // 向云端确认当前发布版本
                            $cloud = $this->UpgradeServer->cloudVersion(['app_name' => $this->app_name]);
                            $target_version = trim((string) ($cloud['data']['version'] ?? ''));
                            if ($target_version === '' || $target_version === '服务器错误') {
                                if ($only_version) {
                                    throw new Exception('仍无法获取云端发布版本，请稍后重试补写版本号');
                                }
                                // 降级：文件替换与升级 SQL 都已落地，纯网络/授权问题不该把整个升级
                                // 卡在「失败」上（站点长期停在旧版本号、每次检查更新都提示可升级）。
                                // 这里不写任何猜测的版本号，只置 version_pending，等云端恢复后补写
                                $version_pending = true;
                                $target_version = '';
                                $this->UpgradeServer->log($this->app_name, $version, 'error', '云端版本获取失败，升级转为待补写版本号', [
                                    'cloud_code' => $cloud['code'] ?? null,
                                    'cloud_msg'  => $cloud['data']['remark'] ?? ($cloud['msg'] ?? ''),
                                ]);
                            }
                        }

                        // 系统更新：写入后必须回读校验，写不进去就不能算完成
                        // （只读文件系统、磁盘满、open_basedir 拦截都会让 file_put_contents 静默失败）
                        if ($target_version !== '' && $this->app_name == 'system') {
                            $iniPath = root_path() . 'data/version.ini';
                            $written = @file_put_contents($iniPath, $target_version);
                            if ($written === false) {
                                throw new Exception('版本号写入失败（data/version.ini 不可写），升级未标记完成；修复权限后重新点击完成即可');
                            }
                            $readBack = trim((string) @file_get_contents($iniPath));
                            if ($readBack !== $target_version) {
                                throw new Exception('版本号回读不一致（写入 ' . $target_version . '，读回 ' . $readBack . '），升级未标记完成');
                            }
                        } elseif ($target_version !== '') {
                            // 应用：module 行不存在时 update 影响 0 行同样「看起来成功」，必须先确认行在
                            $row = Db::name('module')->where('name', '=', $this->app_name)->find();
                            if (empty($row)) {
                                throw new Exception('应用记录不存在，版本号无法写入（应用可能已被卸载），升级未标记完成');
                            }
                            Db::name('module')->where('name', '=', $this->app_name)->update(['version' => $target_version]);
                            $now = (string) Db::name('module')->where('name', '=', $this->app_name)->value('version');
                            if ($now !== $target_version) {
                                throw new Exception('版本号写入后校验不一致（期望 ' . $target_version . '，实际 ' . $now . '），升级未标记完成');
                            }
                        }
                        // target_version 为空即 version_pending（云端取不到）：这里什么都不写，
                        // 版本号保持旧值，等补写时再按云端值落库
                    }

                    // 上报应用安装/升级记录（失败不影响升级结果）
                    if (!empty($local_version) && $target_version !== '' && $local_version != $target_version) {
                        (new Cloud())->reportAppRecord($this->app_name, 'upgrade', $local_version, $target_version);
                    }

                    //队列 worker 与 crontab 调度器都是常驻进程，升级后需重新加载代码，
                    //否则新模块投递的队列任务仍会走旧代码；此处写入重启信号（等同 php think queue:restart）
                    Cache::set('think:queue:restart', time());

                    //入口域名/IP 变更后旧授权码仍会缓存 30 分钟，提前失效避免后续检查更新误报未授权
                    Cache::delete(request()->host() . '_MUUCMF_CLOUD_AUTH');

                    //应用升级完成后清理应用管理列表的云端状态缓存
                    Cache::tag('module_cloud')->clear();

                    // 让 PHP 立即载入新文件，避免 validate_timestamps=0 时继续执行旧字节码
                    if (function_exists('opcache_reset')) {
                        @opcache_reset();
                    }

                    // 收尾：关闭维护标志、清理暂存区；备份保留用于回滚
                    $this->UpgradeServer->disableMaintenance();
                    if (!empty($state['files'])) {
                        $this->UpgradeServer->finishState($this->app_name, $version);
                    }
                    // 目标版本清单提升为「已安装清单」，供下次升级计算删除文件
                    try {
                        $this->UpgradeServer->promoteManifest($this->app_name, $version);
                    } catch (\Throwable $e) {
                        // 清单提升失败不影响升级结果，下次升级最多退化为不回收本地删除文件
                        $this->UpgradeServer->log($this->app_name, $version, 'error', '升级清单提升失败：' . $e->getMessage());
                    }

                    // 版本号状态落到 state 上：待补写时要能被「查询状态」读出来，
                    // 前端据此展示「补写版本号」入口（刷新/关弹窗后仍可续上）
                    $state = $this->UpgradeServer->updateState($this->app_name, $version, function ($s) use ($version_pending, $target_version, $only_version) {
                        if ($version_pending) {
                            $s['version_pending'] = true;
                        } elseif ($only_version || $target_version !== '') {
                            $s['version_pending'] = false;
                            $s['version_written'] = $target_version;
                            $s['version_written_at'] = date('Y-m-d H:i:s');
                        }
                        return $s;
                    });

                    $this->UpgradeServer->log($this->app_name, $version, 'finish', $version_pending
                        ? '升级文件与 SQL 已完成，版本号待补写'
                        : '升级完成', [
                        'target_version'   => $target_version,
                        'version_pending'  => $version_pending ? 1 : 0,
                        'only_version'     => $only_version ? 1 : 0,
                        'scene'            => $scene === 'setup' ? 'setup' : 'upgrade',
                        'sql_executed'     => $sql_result['executed'] ?? 0,
                        'sql_skipped'      => $sql_result['skipped'] ?? 0,
                        'sql_failed'       => count($sql_result['errors'] ?? []),
                    ]);

                    //返回
                    return $this->success(
                        $version_pending
                            ? '升级文件已就绪，版本号待补写（云端版本获取失败，可稍后点击「补写版本号」）'
                            : '更新完成',
                        [
                            'sql_errors'      => $sql_result['errors'] ?? [],
                            'sql_executed'    => $sql_result['executed'] ?? 0,
                            'sql_skipped'     => $sql_result['skipped'] ?? 0,
                            'version_pending' => $version_pending,
                            'version_written' => $target_version,
                            'only_version'    => $only_version,
                        ]
                    );
                } finally {
                    $this->UpgradeServer->releaseLock($lock);
                }
            } catch (Exception $e) {
                $this->UpgradeServer->log($this->app_name, (string) ($version ?? ''), 'error', '完成升级失败：' . $e->getMessage());
                return $this->error($e->getMessage());
            }
        }
    }

    /**
     * @title 只重跑升级 SQL
     *
     * 版本号已经写入、文件也已替换完成，但 upgrade.sql 里有失败语句时使用。
     * 幂等守卫（注释剥离 + INSERT 判重 + 幂等错误归类）已就位，重跑不会重复插菜单。
     * 允许 stage 为 finished / failed / applied：finish 已执行但 SQL 有失败时状态就是 finished。
     *
     * @return Response|void
     */
    public function replaySql()
    {
        if (!request()->isAjax()) {
            return;
        }

        $params = request()->post();
        $version = (string) ($params['version'] ?? '');
        if ($version === '') {
            return $this->error('版本号缺失，无法定位本次升级状态');
        }

        try {
            $lock = $this->UpgradeServer->acquireLock($this->app_name);
            try {
                $state = $this->UpgradeServer->readState($this->app_name, $version);
                if (empty($state)) {
                    throw new Exception('未找到该版本的升级状态，无法重跑 SQL');
                }
                $stage = (string) ($state['stage'] ?? '');
                if (!in_array($stage, ['finished', 'failed', 'applied'], true)) {
                    throw new Exception('当前升级尚未进入收尾阶段（stage=' . $stage . '），请先完成文件替换');
                }

                $result = $this->UpgradeServer->executeUpgradeSql($this->app_name, $version);
                $this->UpgradeServer->log($this->app_name, $version, 'sql', '重跑升级 SQL', [
                    'executed' => $result['executed'] ?? 0,
                    'skipped'  => $result['skipped'] ?? 0,
                    'failed'   => count($result['errors'] ?? []),
                ]);

                $msg = '已重跑 SQL：执行 ' . ($result['executed'] ?? 0) . ' 条';
                if (!empty($result['skipped'])) {
                    $msg .= '，幂等跳过 ' . $result['skipped'] . ' 条';
                }
                if (!empty($result['errors'])) {
                    $msg .= '，仍有 ' . count($result['errors']) . ' 条失败';
                }

                return $this->success($msg, [
                    'executed'   => $result['executed'] ?? 0,
                    'skipped'    => $result['skipped'] ?? 0,
                    'sql_errors' => $result['errors'] ?? [],
                ]);
            } finally {
                $this->UpgradeServer->releaseLock($lock);
            }
        } catch (Exception $e) {
            $this->UpgradeServer->log($this->app_name, $version, 'error', '重跑升级 SQL 失败：' . $e->getMessage());
            return $this->error($e->getMessage());
        }
    }

    /**
     * 检查是否可升级
     */
    public function check()
    {
        // 读取本地版本号
        $local_version = $this->UpgradeServer->version($this->app_name);
        // 读取云端最新版本号
        $cloud_version = $this->UpgradeServer->cloudVersion([
            'app_name' => $this->app_name,
        ]);
        if (is_array($cloud_version) && !empty($cloud_version)) {
            $cloud_version = $cloud_version['data'];
        }
        // 是否可升级
        $upgrade = false;
        if (!empty($cloud_version['version'])) {
            $upgrade = get_upgrade_status($local_version, $cloud_version['version']);
        }

        if ($upgrade) {
            return $this->success('云端有新版版可更新', $cloud_version['version']);
        }
        return $this->error('已经是最新版本', $local_version);
    }
}
