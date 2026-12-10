<?php

namespace app\common\model;

use app\common\service\CloudAppSource;
use think\facade\Db;
use think\Exception;

class Module extends Base
{
    public $error = '';
    /**
     * [getAll description]
     * @return [type] [description]
     */
    public function getAll($where = [])
    {
        $list = $this->where($where)->order('sort desc,id desc')->select()->toArray();
        foreach ($list as &$item) {

            if (empty($item['icon'])) {
                //图标所在位置为模块静态目录下（推荐）
                if (file_exists(PUBLIC_PATH . '/static/' . $item['name'] . '/images/icon.png')) {
                    $item['icon_100'] = $item['icon_200'] = $item['icon_300'] = $item['icon_400'] = request()->domain() . '/static/' . $item['name'] . '/images/icon.png';
                } else {
                    $item['icon_100'] = $item['icon_200'] = $item['icon_300'] = $item['icon_400'] = request()->domain() . '/static/admin/images/module_default_icon.png';
                }
            } else {
                $width = 100;
                $height = 100;
                $item['icon_100'] = get_thumb_image($item['icon'], intval($width), intval($height));
                $item['icon_200'] = get_thumb_image($item['icon'], intval($width * 2), intval($height * 2));
                $item['icon_300'] = get_thumb_image($item['icon'], intval($width * 3), intval($height * 3));
                $item['icon_400'] = get_thumb_image($item['icon'], intval($width * 4), intval($height * 4));

                if (strpos($item['icon'], 'https://') !== false && file_exists(PUBLIC_PATH . '/static/' . $item['name'] . '/images/icon.png')) {
                    //图标所在位置为模块静态目录下（推荐）
                    $item['icon_100'] = $item['icon_200'] = $item['icon_300'] = $item['icon_400'] = request()->domain() . '/static/' . $item['name'] . '/images/icon.png';
                }
            }

            // 调整入口路径
            if (file_exists(APP_PATH . '/' . $item['name'] . '/info/info.php') && $item['name'] != '.' && $item['name'] != '..') {
                // 获取配置数据
                $info = $this->getInfo($item['name']);
                if (empty($info['entry'])) {
                    $item['entry'] = $item['name'] . 'admin.Index/index';
                } else {
                    $item['entry'] = $info['entry'];
                }
            }

            // 已安装应用的代码目录被删（手工删包、迁移漏拷）时收回「进入应用」入口：
            // 旧实现只在目录存在时才回填 entry，库内旧值会保留下来，点进去必然 404
            $item = $this->markDirMissing($item);
        }
        unset($item);

        return $list;
    }

    /**
     * 标记「已安装但代码目录缺失」的应用并收回进入入口
     *
     * 列表页与 getAll() 共用同一份判断：目录不存在时 entry 置空、dir_missing=1，
     * 前端据此隐藏「进入应用」并提示重装，避免点击后 404。
     *
     * 仅对已安装应用（is_setup=1）判断：未安装的云端应用安装前本就没有本地目录，
     * 若一并标记会在「全部 / 未安装」标签页误报「应用文件缺失」。
     *
     * 入参兼容两种形态：getAll() 传数组，后台列表页分页项是模型对象。
     * 统一通过 ArrayAccess 原地写入，模型对象上的修改才能反映到最终输出。
     *
     * @param array|object $item
     * @return array|object
     */
    public function markDirMissing($item)
    {
        if (!is_array($item) && !is_object($item)) {
            return $item;
        }
        $item['dir_missing'] = 0;
        $name = (string) ($item['name'] ?? '');
        if ($name === '' || $name === '.' || $name === '..') {
            return $item;
        }
        if ((int) ($item['is_setup'] ?? 0) !== 1) {
            return $item;
        }
        // APP_PATH 自带尾斜杠，不能再拼 '/'，否则双斜杠虽能匹配但会污染日志与判断
        if (!is_dir(APP_PATH . $name)) {
            $item['dir_missing'] = 1;
            $item['entry'] = '';
        }
        return $item;
    }

    /**
     * 重置应用
     * @return bool 云端应用同步是否成功
     */
    public function reload(): bool
    {
        $this->getLocalApp();
        return $this->getCloudAuthApp();
    }

    /**
     * 同步云端授权应用
     * @return bool 同步是否成功
     */
    public function getCloudAuthApp(): bool
    {
        $url = config('cloud.api') . 'authorization/allapp';
        $domain = request()->host();
        $params = ['domain' => $domain];
        // 与云端 allapp 同发版：先带凭证，再由域名 legacy_off 决定是否只接受签名
        // 生成失败时保持旧行为，避免「重置应用」整体不可用
        try {
            $params['auth_code'] = \app\admin\lib\Cloud::authCode();
        } catch (\Throwable $e) {
            // 凭证不可用时回落为仅传域名，由云端 legacy_off 决定是否放行
        }
        // S1：已激活则叠加签名参数；未激活时保持 auth_code 单通道
        try {
            $sig = \app\admin\lib\CloudSignature::payload('authorization.allapp');
            if (!empty($sig)) {
                $params = array_merge($params, $sig);
            }
        } catch (\Throwable $e) {
            // 签名不可用时回落 legacy，不阻断「重置应用」
        }
        $result = \app\admin\lib\Cloud::request($url, $params);

        $result = json_decode($result, true);
        if (is_array($result) && $result['code'] == 200) {
            // 写入应用模块表
            // 查询存在应用
            $has = $this->column('name');
            $list = $result['data'] ?? [];
            if (!is_array($list)) {
                trace('cloud allapp sync failed: invalid data', 'error');
                return false;
            }
            $data = [];
            foreach ($list as $v) {
                // 排除版本未发布的
                if (!empty($v['app']['version'])) {
                    if (!in_array($v['app']['name'], $has)) {
                        $data[] = [
                            'name' => $v['app']['name'],
                            'alias' => $v['app']['title'],
                            'icon' => $v['app']['cover_400'],
                            'version' => $v['app']['version'],
                            'summary' => $v['app']['summary'],
                            'developer' => $v['app']['developer'],
                            'website' => '',
                            'entry' => $v['app']['name'] . '/admin.index/index',
                            'is_setup' => 0,
                            'sort' => 0,
                            'source' => 'cloud'
                        ];
                    } else {
                        $has_data = $this->where('name', $v['app']['name'])->find();
                        $icon = $has_data['icon'];
                        if (empty($has_data['icon'])) {
                            $icon = $v['app']['cover_400'];
                        }
                        $data[] = [
                            'id' => $has_data['id'],
                            'source' => 'cloud',
                            'icon' => $icon
                        ];
                    }
                }
            }

            $this->saveAll($data);

            // 仅已购口径：清理已不在授权清单内的未安装云端应用。
            // 只删「纯云端行」：已安装或本地目录仍存在的应用一律保留，
            // 避免撤权后站点无法继续使用/续费，也避免误删随包内置应用。
            // 只有云端成功返回完整清单才会走到这里，失败已提前 return false。
            $syncedNames = [];
            foreach ($list as $v) {
                if (!empty($v['app']['name']) && !empty($v['app']['version'])) {
                    $syncedNames[] = (string) $v['app']['name'];
                }
            }
            $stale = $this->where('source', 'cloud')
                ->where('is_setup', 0)
                ->when(!empty($syncedNames), function ($query) use ($syncedNames) {
                    $query->where('name', 'not in', $syncedNames);
                })
                ->field('id,name')
                ->select()
                ->toArray();
            $removeIds = [];
            foreach ($stale as $row) {
                if (!is_dir(APP_PATH . $row['name'])) {
                    $removeIds[] = $row['id'];
                }
            }
            if (!empty($removeIds)) {
                $removed = $this->where('id', 'in', $removeIds)->delete();
                if ($removed) {
                    trace('cloud app sync removed ' . $removed . ' unpurchased rows', 'info');
                }
            }
            return true;
        }

        // 云端同步失败不再静默：刷新应用是用户主动操作，失败需要回显（多为激活密钥失效）
        trace(
            'cloud allapp sync failed: '
            . (is_array($result) ? json_encode($result, JSON_UNESCAPED_UNICODE) : 'invalid response'),
            'error'
        );
        return false;
    }

    /**
     * 重新通过文件来同步模块
     */
    public function getLocalApp()
    {
        //获取所有本地模块
        $dir[] = NULL;
        if (false != ($handle = opendir(APP_PATH))) {
            $i = 0;
            while (false !== ($file = readdir($handle))) {
                //去掉"“.”、“..”以及带“.xxx”后缀的文件
                if ($file != "." && $file != ".." && !strpos($file, ".")) {
                    $dir[$i] = $file;
                    $i++;
                }
            }
            //关闭句柄
            closedir($handle);
        }

        // 排除无效目录
        $exclude = ['.htaccess', 'extra', 'lang', 'admin', 'common', 'api', 'index', 'ucenter'];
        foreach ($dir as $k => $v) {
            if (in_array($v, $exclude)) {
                unset($dir[$k]);
            }
        }

        $module = [];
        $isNewLocal = [];
        foreach ($dir as $subdir) {
            if (file_exists(APP_PATH . '/' . $subdir . '/info/info.php') && $subdir != '.' && $subdir != '..') {
                // 获取配置数据
                $info = $this->getInfo($subdir);
                $info['sort'] = 0;
                $info['source'] = 'local';
                // 合并数据表内模块（此处跳过单条云端判定，避免逐个应用发请求，
                // 循环结束后统一批量判定、纠正来源并拦截重名）
                $module_info = $this->getModule($info['name'], '*', false);
                // 无库记录的本地目录才算「新登记」，重名拦截只针对这类应用
                $isNewLocal[(string) $info['name']] = empty($module_info);
                if ($module_info) {
                    $info = array_merge($info, $module_info);
                    $info['id'] = $module_info['id'];
                    // 保留库内来源标记：云端安装的应用同样有本地目录与 info.php，
                    // 无条件改写为 local 会永久丢失 cloud 标记（allapp 同步失败时无法自愈）
                    $info['source'] = !empty($module_info['source']) ? (string) $module_info['source'] : 'local';
                }
                $module[] = $info;
            }
        }

        if (!empty($module)) {
            // 一次批量云端判定：既用于重名拦截，也用于历史来源纠正
            $cloudStates = CloudAppSource::versions(array_column($module, 'name'));
            $cloudNames = [];
            $conflicts = [];
            $registered = [];
            foreach ($module as $item) {
                $name = (string) $item['name'];
                if (empty($cloudStates[$name]['exists'])) {
                    $registered[] = $item;
                    continue;
                }
                // 标识唯一：本地应用禁止占用云端已发布标识，重名直接拒绝登记
                if (!empty($isNewLocal[$name])) {
                    $conflicts[] = $name;
                    continue;
                }
                // 已有库记录：云端已发布即按云端应用处理，纠正历史 local 标记
                $registered[] = $item;
                $cloudNames[] = $name;
            }

            if (!empty($registered)) {
                $this->saveAll($registered);
            }
            CloudAppSource::heal($cloudNames);

            if (!empty($conflicts)) {
                $this->error = '应用标识与云端应用重名，已拒绝登记：' . implode('、', $conflicts)
                    . '。请使用唯一标识后重新刷新应用。';
                trace('local app name conflicts with cloud app: ' . implode(',', $conflicts), 'error');
            }
        }

        // 获取所有本地未安装应用
        $list = $this->where([
            ['source', '=', 'local'],
            ['is_setup', '=', 0]
        ])->select();

        if (!empty($list)) {
            foreach ($list as $v) {
                if (!is_dir(APP_PATH . '/' . $v['name'])) {
                    // 清除无文件应用
                    $this->where('id', $v['id'])->delete();
                }
            }
        }
    }

    /**
     * 安装某个模块
     * @param $id
     * @return bool
     */
    public function install($name, $alias = '')
    {
        $log = '';

        $module = $this->getModule($name);

        if (empty($module)) {
            // 未登记通常意味着本地目录标识与云端应用重名被拒，或应用已被移除
            throw new Exception('应用不存在或标识与云端应用重名，请检查应用标识');
        }

        if ($module['is_setup'] == 1) {
            throw new Exception('应用已安装');
        }

        // 安装/卸载互斥：快速双击会同时通过 is_setup==0 的判断，两次 cleanMenus + addMenus
        // 交叉执行造成菜单重复，这里用与升级同一套 data/upgrade/locks 文件锁拦住第二次请求
        $lock = $this->acquireModuleLock($module['name']);
        if ($lock === false) {
            throw new Exception('该应用正在安装或卸载，请稍后重试');
        }
        if ($lock === null) {
            throw new Exception('无法创建安装锁，请检查 data 目录是否可写');
        }

        try {
            // 前置校验：缺 info.php 时旧实现静默跳过合并、照样置 is_setup=1，
            // 后台留下「已安装但无菜单无表」的空壳应用
            $infoPath = APP_PATH . '/' . $module['name'] . '/info/info.php';
            if (!file_exists($infoPath)) {
                throw new Exception('应用定义文件缺失（info/info.php），无法安装');
            }
            $info = $this->getInfo($name);
            if (!is_array($info) || empty($info)) {
                throw new Exception('应用定义文件返回非法内容（info/info.php），无法安装');
            }

            // 云端 setup 链路已由 finish() 先把版本写成云端版本，
            // 这里若被包内 info.php 的旧版本覆盖，装完版本号会倒退、下次又提示可升级
            $dbVersion = (string) ($module['version'] ?? '');
            $module = array_merge($module, $info);
            if ($dbVersion !== '') {
                $module['version'] = $dbVersion;
            }
            // 用户在安装弹窗里填写的名称要生效，info.php 的 alias 只作兜底
            if ($alias !== '') {
                $module['alias'] = $alias;
            }

            // 导入菜单 / 行为 / 行为限制
            $guideFile = APP_PATH . $module['name'] . DIRECTORY_SEPARATOR . 'info' . DIRECTORY_SEPARATOR . 'guide.json';
            if (file_exists($guideFile)) {
                $data = json_decode((string) file_get_contents($guideFile), true);
                if (!is_array($data)) {
                    throw new Exception('guide.json 不是合法 JSON，无法导入菜单');
                }

                $menu = $this->normalizeGuideList(isset($data['menu']) ? $data['menu'] : null);
                if (!empty($menu)) {
                    $this->cleanMenus($module['name']);
                    // 旧实现只 addMenus($menu[0])，多根菜单会丢掉除第一个以外的全部
                    foreach ($menu as $root) {
                        $this->addMenus($root);
                    }
                    $log .= '&nbsp;&nbsp;>菜单成功安装;<br/>';
                }

                $action = $this->normalizeGuideList(isset($data['action']) ? $data['action'] : null);
                if (!empty($action)) {
                    $this->cleanAction($module['name']);
                    $this->addAction($action);
                    $log .= '&nbsp;&nbsp;>行为成功导入。<br/>';
                }

                $action_limit = $this->normalizeGuideList(isset($data['action_limit']) ? $data['action_limit'] : null);
                if (!empty($action_limit)) {
                    $this->cleanActionLimit($module['name']);
                    $this->addActionLimit($action_limit);
                    $log .= '&nbsp;&nbsp;>行为限制成功导入。<br/>';
                }
            }

            // 导入sql文件：与升级共用 SqlRunner。
            // 旧实现按 ";\n" 粗切后只处理含 CREATE TABLE / INSERT INTO 的片段，
            // 其余（SET/PREPARE 组、DELETE、INSERT IGNORE）被静默丢弃：33 个 install.sql 共 39 条。
            $install_sql = APP_PATH . '/' . $module['name'] . '/info/install.sql';
            if (file_exists($install_sql)) {
                $runner = new \app\common\lib\SqlRunner(\app\common\lib\SqlRunner::MODE_INSTALL, [
                    'default_prefix' => 'muucmf_',
                    'target_prefix'  => (string) config('database.connections.mysql.prefix'),
                    'context'        => $module['name'],
                ]);
                try {
                    $sqlResult = $runner->runFile($install_sql);
                } catch (\app\common\lib\SqlRunnerException $e) {
                    $done = isset($e->getResult()['executed']) ? (int) $e->getResult()['executed'] : 0;
                    throw new Exception($e->getMessage() . '（已成功执行 ' . $done . ' 条，安装中止）');
                }
                $log .= '&nbsp;&nbsp;>SQL 执行 ' . $sqlResult['executed'] . ' 条';
                if ($sqlResult['skipped'] > 0) {
                    $log .= '，幂等跳过 ' . $sqlResult['skipped'] . ' 条';
                }
                $log .= ';<br/>';
            }

            // 模块专属消息模板由模块自身 info/message_templates.sql 提供，安装时重放（幂等）
            try {
                \app\common\service\message\ModuleTemplateSeeder::replayApp($module['name']);
            } catch (\Throwable $e) {
                // 模板种子失败不影响模块安装
            }

            $module['is_setup'] = 1;
            // 写入数据库
            $rs = $this->update($module);
            if ($rs === false) {
                throw new Exception('应用数据修改失败');
            }
            // 回读校验：受影响 0 行时接口仍会返回成功，状态没真正落库就属「假成功」
            $setup = $this->where('id', $module['id'])->value('is_setup');
            if ((int) $setup !== 1) {
                throw new Exception('应用状态写入失败，安装未完成');
            }

            return true;
        } catch (\Throwable $e) {
            // 安装失败补偿：失败前可能已导入菜单/行为（is_setup 仍是 0，列表页显示未安装），
            // 不清掉会留下「看不见但生效」的菜单，重试还会再导一遍。表由 install.sql 的
            // IF NOT EXISTS 兜住，重试可直接补齐，所以这里只回退应用注册数据
            try {
                $this->cleanMenus($module['name']);
                $this->cleanAction($module['name']);
                $this->cleanActionLimit($module['name']);
            } catch (\Throwable $cleanError) {
                trace('[module.install] cleanup failed: ' . $cleanError->getMessage(), 'error');
            }
            throw $e;
        } finally {
            $this->releaseModuleLock($lock);
        }
    }

    /**
     * 把 guide.json 的段归一化为「可遍历的列表」
     *
     * 三种形态并存：JSON 字符串（33 个应用）、单个根节点数组（scrm，含 `_` 子级）、列表数组。
     * PHP 8.0.2 没有 array_is_list()，用键序列自行判断。
     */
    private function normalizeGuideList($value)
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }
        if (!is_array($value) || empty($value)) {
            return [];
        }
        return $this->isSequentialArray($value) ? $value : [$value];
    }

    private function isSequentialArray(array $arr)
    {
        $i = 0;
        foreach ($arr as $k => $v) {
            if ($k !== $i++) {
                return false;
            }
        }
        return true;
    }

    /**
     * 取应用级互斥锁（同一应用的安装与卸载共用）
     *
     * @return resource|false|null false=已被占用，null=锁文件不可创建，resource=成功
     */
    private function acquireModuleLock($name)
    {
        $dir = root_path() . 'data' . DIRECTORY_SEPARATOR . 'upgrade' . DIRECTORY_SEPARATOR . 'locks';
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return null;
        }
        $safe = preg_replace('/[^A-Za-z0-9_\-]/', '', (string) $name);
        $file = $dir . DIRECTORY_SEPARATOR . 'module_' . $safe . '.lock';
        $fp = @fopen($file, 'c');
        if (!$fp) {
            return null;
        }
        if (!@flock($fp, LOCK_EX | LOCK_NB)) {
            @fclose($fp);
            return false;
        }
        return $fp;
    }

    private function releaseModuleLock($fp)
    {
        if (is_resource($fp)) {
            @flock($fp, LOCK_UN);
            @fclose($fp);
        }
    }

    /**
     * 卸载模块
     * @param $id 模块ID
     * @param int $withoutData 0.保留数据 1.删除数据
     * @return bool
     */
    public function uninstall($id, $withoutData = 0)
    {
        $module = $this->find($id);
        if (!$module) {
            $this->error = '应用不存在';
            return false;
        }
        if ($module['is_setup'] == 0) {
            $this->error = '应用未安装';
            return false;
        }
        $module = $module->toArray();

        // 模块卸载前置校验：业务方在 app\{模块}\service\Uninstall::check() 中返回阻断原因
        // （非空字符串即阻断）。必须在开启卸载事务前执行，避免表已被清理后无法判断。
        $check_class = 'app\\' . $module['name'] . '\\service\\Uninstall';
        if (class_exists($check_class) && method_exists($check_class, 'check')) {
            $reason = $check_class::check($module);
            if (!empty($reason)) {
                $this->error = $reason;
                return false;
            }
        }

        $lock = $this->acquireModuleLock($module['name']);
        if ($lock === false) {
            $this->error = '该应用正在安装或卸载，请稍后重试';
            return false;
        }
        if ($lock === null) {
            $this->error = '无法创建安装锁，请检查 data 目录是否可写';
            return false;
        }

        try {
            // 卸载 SQL 里含 DDL（DROP TABLE / DELETE），MySQL 遇到 DDL 会隐式提交，
            // 用事务包住整段只会造成「失败可回滚」的假象。这里改为顺序执行：
            // 任一步失败立即中止并提示重试——菜单清理与 uninstall.sql 本身都是幂等的
            $this->cleanMenus($module['name']);
            $this->cleanAuthRules($module['name']);
            $this->cleanAction($module['name']);
            $this->cleanActionLimit($module['name']);

            if ($withoutData == 1) {
                //删除数据：执行 uninstall.sql 清理数据表与框架注册
                $uninstall_file = APP_PATH . $module['name'] . '/info/uninstall.sql';
                if (file_exists($uninstall_file)) {
                    // 旧实现按 ";\n" 粗切、只对 DROP TABLE 的首个表名做前缀改写，
                    // DELETE FROM muucmf_crontab / muucmf_menu / muucmf_message_template* 一律原样执行，
                    // 换前缀部署会打错表。改用统一执行器，所有 DML/DDL 的标识符都按前缀改写。
                    $runner = new \app\common\lib\SqlRunner(\app\common\lib\SqlRunner::MODE_UNINSTALL, [
                        'default_prefix' => 'muucmf_',
                        'target_prefix'  => (string) config('database.connections.mysql.prefix'),
                        'context'        => $module['name'],
                    ]);
                    $sqlResult = $runner->runFile($uninstall_file);
                    if ($sqlResult['failed'] > 0) {
                        $first = $sqlResult['errors'][0];
                        throw new Exception(
                            '卸载 SQL 失败 ' . $sqlResult['failed'] . ' 条：' . mb_substr((string) $first['msg'], 0, 200)
                            . '（脚本幂等，修正后可重试）'
                        );
                    }
                    if ($sqlResult['skipped'] > 0) {
                        \think\facade\Log::warning('[module.uninstall] ' . $module['name']
                            . ' 跳过 ' . $sqlResult['skipped'] . ' 条：' . (string) ($sqlResult['skips'][0]['reason'] ?? ''));
                    }
                }
            }
            if ($withoutData == 1) {
                // 模块专属消息模板与渠道行由装配器按 app 清理，避免卸载残留
                \app\common\service\message\ModuleTemplateSeeder::purge($module['name']);
            }

            // 应用记录删除并入同一把锁：旧实现在控制器里删记录，模型成功但请求中断时
            // 会留下「菜单已清、is_setup 仍为 1」的半卸载态，列表页仍显示已安装
            $this->where('id', $id)->delete();

            return true;
        } catch (\Throwable $e) {
            $this->error = '卸载模块失败：' . $e->getMessage();
            return false;
        } finally {
            $this->releaseModuleLock($lock);
        }
    }

    /**
     * 更新本地应用
     */
    public function localUpgrade($name) {}

    /**
     * 通过name来获取应用
     * @param $name 应用名
     * @param string $field 查询字段
     * @param bool $resolveSource 是否按云端发布状态纠正来源标记
     * @return array|mixed
     */
    public function getModule($name, $field = '*', $resolveSource = true)
    {
        if ($name == 'admin' || $name == 'common' || $name == 'channel' || $name == 'ucenter') {
            return false;
        }

        $info = $this->where('name', $name)->field($field)->find();
        if ($info) {
            $info = $info->toArray();
            // 全局强制云端来源：库内 source 可能因 allapp 同步失败、历史数据或
            // 本地目录重建停留在 local，这里以云端是否已发布为准纠正，
            // 避免版本检测、安装拦截、运行时授权等入口按旧标记漏判。
            if ($resolveSource && array_key_exists('source', $info) && (string) $info['source'] !== 'cloud') {
                if (CloudAppSource::isCloud($name)) {
                    $info['source'] = 'cloud';
                }
            }
            if (empty($info['icon'])) {
                //图标所在位置为模块静态目录下（推荐）
                if (defined('PUBLIC_PATH') && file_exists(PUBLIC_PATH . '/static/' . $name . '/images/icon.png')) {
                    $info['icon_100'] = $info['icon_200'] = $info['icon_300'] = $info['icon_400'] = '/static/' . $name . '/images/icon.png';
                } else {
                    $info['icon_100'] = $info['icon_200'] = $info['icon_300'] = $info['icon_400'] = '/static/admin/images/module_default_icon.png';
                }
            } elseif (!defined('PUBLIC_PATH')) {
                // CLI/计划任务/队列等非 Web 入口：PUBLIC_PATH 未定义，
                // 缩略图生成（get_thumb_image）与 file_exists 均依赖该常量，
                // 直接使用默认图标，避免抛异常导致 checkInstalled 误判模块未安装、折扣读路径静默降级。
                $info['icon_100'] = $info['icon_200'] = $info['icon_300'] = $info['icon_400'] = '/static/admin/images/module_default_icon.png';
            } else {
                $width = 100;
                $height = 100;
                $info['icon_100'] = get_thumb_image($info['icon'], intval($width), intval($height));
                $info['icon_200'] = get_thumb_image($info['icon'], intval($width * 2), intval($height * 2));
                $info['icon_300'] = get_thumb_image($info['icon'], intval($width * 3), intval($height * 3));
                $info['icon_400'] = get_thumb_image($info['icon'], intval($width * 4), intval($height * 4));

                if (strpos($info['icon'], 'https://') !== false && file_exists(PUBLIC_PATH . '/static/' . $info['name'] . '/images/icon.png')) {
                    //图标所在位置为模块静态目录下（推荐）
                    $info['icon_100'] = $info['icon_200'] = $info['icon_300'] = $info['icon_400'] = request()->domain() . '/static/' . $info['name'] . '/images/icon.png';
                }
            }
        }

        return $info;
    }

    /**
     * 检查模块是否已经安装
     * @param $name
     * @return bool
     */
    public function checkInstalled($name)
    {
        if (
            $name == 'admin'
            || $name == 'api'
            || $name == 'common'
            || $name == 'channel'
            || $name == 'ucenter'
            || $name == 'index'
        ) {
            return true;
        }

        // 安装态只认库内 is_setup，不走 getModule() 的来源纠正：
        // 前台渲染（initMicroConfig）、模板函数 is_module_installed() 都会高频调用本方法，
        // 走 getModule() 默认口径会在 source != cloud 时请求云端 app/versions，
        // 拖慢页面并反复刷新云端「请求记录」。这里只做一次轻量字段查询。
        $is_setup = $this->where('name', '=', $name)->value('is_setup');
        return $is_setup !== null && (int) $is_setup === 1;
    }

    private function addAction($action)
    {
        foreach ($action as $v) {
            unset($v['id']);
            Db::name('Action')->insert($v);
        }
        return true;
    }

    private function addActionLimit($action)
    {
        foreach ($action as $v) {
            unset($v['id']);
            Db::name('ActionLimit')->insert($v);
        }
        return true;
    }

    private function cleanActionLimit($module_name)
    {
        $db_prefix = config('database.connections.mysql.prefix');
        $sql = "DELETE FROM `{$db_prefix}action_limit` where `module` = '" . $module_name . "'";
        Db::execute($sql);
    }

    /**
     * 清理应用行为
     */
    private function cleanAction($module_name)
    {
        $db_prefix = config('database.connections.mysql.prefix');
        $sql = "DELETE FROM `{$db_prefix}action` where `module` = '" . $module_name . "'";
        Db::execute($sql);
    }

    /**
     * 清理应用权限
     */
    private function cleanAuthRules($module_name)
    {
        $db_prefix = config('database.connections.mysql.prefix');
        $sql = "DELETE FROM `{$db_prefix}auth_rule` where `module` = '" . $module_name . "'";
        Db::execute($sql);
    }

    /**
     * 清理应用菜单
     */
    private function cleanMenus($module_name)
    {
        $db_prefix = config('database.connections.mysql.prefix');
        $sql = "DELETE FROM `{$db_prefix}menu` where `module` = '" . $module_name . "'";
        Db::execute($sql);
    }

    /**
     * 写入模块菜单
     * @param [type] $menu [description]
     */
    private function addMenus($menu)
    {
        Db::name('Menu')->strict(false)->insert($menu);

        if (!empty($menu['_']))
            foreach ($menu['_'] as $v) {
                $this->addMenus($v);
            }
        return true;
    }

    /**
     * 获取应用配置信息
     * @param  [type] $name [description]
     * @return [type]       [description]
     */
    private function getInfo($name)
    {
        // 严格验证模块名，防止目录遍历
        if (empty($name) || $name == '.' || $name == '..' || strpos($name, '/') !== false || strpos($name, '\\') !== false || strpos($name, '.') !== false) {
            return [];
        }
        
        $modulePath = APP_PATH . '/' . $name . '/info/info.php';
        if (file_exists($modulePath)) {
            $module = require($modulePath);
            return $module;
        } else {
            return [];
        }
    }
}
