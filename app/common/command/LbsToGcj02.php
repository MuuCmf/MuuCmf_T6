<?php

namespace app\common\command;

use think\console\Command;
use think\console\Input;
use think\console\Output;
use think\console\input\Option;
use think\facade\Db;
use app\common\service\lbs\CoordAudit;
use app\common\service\lbs\GeoCoord;

/**
 * 存量坐标迁移：把 activity / local / reservation 的 `point` 统一成 GCJ02
 *
 * 背景：三个模块此前的约定是「`point` 恒 BD09 + `lat/lng` 恒 GCJ02 派生」，
 * 现已统一为「`point` 恒 GCJ02、`lat/lng` 是它的派生列」。老库里 `point` 存的是百度
 * 选点的 BD09，直接按新口径读会偏 600~950m，必须先迁一次。
 *
 * 判定一条记录要不要换算（三种证据，从强到弱）：
 *   1) reservation：`point_coord='bd09'` —— 当年写入时就记下的来源，最可靠；
 *      `point_coord='gcj02'` 直接跳过；空串（改造前的老数据）无证据，需 --assume-legacy。
 *   2) activity / local：`CoordAudit::inspect()` 判定 `coord_system`（point 与 lat/lng
 *      相差 600~950m）—— `lat/lng` 是当年按 GCJ02 算的，对不上就说明 point 是 BD09。
 *   3) `--assume-legacy`：整批断言"这个模块的 point 全是老 BD09"。只有确认过数据来源
 *      （例如整站一直用百度选点、或 dev 库样例数据）才能用；**猜错会偏 600~950m**。
 *
 * 幂等：换算结果会把 point 与 lat/lng 写成同源，重跑时第 2 条证据自然消失；但
 * `--assume-legacy` 是无证据断言，重跑会把正确数据再换算一次，所以每次带
 * `--assume-legacy` 的写入都会在 `muucmf_lbs_migration_log` 留痕，第二次直接拒绝
 * （确需重跑加 --force）。
 *
 * 用法：
 *   php think lbs:to-gcj02                                  # 只体检，打印各模块待迁移条数
 *   php think lbs:to-gcj02 --module=activity --show 20
 *   php think lbs:to-gcj02 --fix --backup                   # 迁移（先建备份表）
 *   php think lbs:to-gcj02 --module=reservation --assume-legacy --fix --backup
 *
 * 迁移完记得：activity / local 再跑各自的 `lbs-backfill` 补 city_code；
 * reservation 执行 `info/upgrade.sql` 第 11 段删掉 point_coord 列。
 */
class LbsToGcj02 extends Command
{
    /** 迁移留痕表（--assume-legacy 的防重跑依据） */
    const LOG_TABLE = 'lbs_migration_log';

    /**
     * 各模块的坐标列差异
     *
     * has_latlng：是否有 lat/lng 派生列（reservation 没有，坐标只在 point 里）
     * coord_col ：是否有坐标系标记列（只有 reservation 有，且本次迁移后会被删除）
     */
    const MODULES = [
        'activity'    => ['table' => 'activity_activity', 'has_latlng' => true,  'coord_col' => false, 'live' => '`status` <> -3'],
        'local'       => ['table' => 'local_store',       'has_latlng' => true,  'coord_col' => false, 'live' => '`status` <> -1'],
        'reservation' => ['table' => 'reservation_store', 'has_latlng' => false, 'coord_col' => true,  'live' => '1 = 1'],
        // classroom 历史只接过百度选点且此前没有 lat/lng 派生列，存量 point 可判定为老 BD09
        'classroom'   => ['table' => 'classroom_offline', 'has_latlng' => true,  'coord_col' => false, 'live' => '`delete_time` = 0 AND `status` <> -3', 'legacy_default' => true],
    ];

    protected function configure()
    {
        $this->setName('lbs:to-gcj02')
            ->addOption('module', null, Option::VALUE_REQUIRED, '只处理指定模块：activity / local / reservation / classroom / all', 'all')
            ->addOption('shopid', null, Option::VALUE_REQUIRED, '只处理指定店铺（0 表示所有店铺）', 0)
            ->addOption('limit', null, Option::VALUE_REQUIRED, '每个模块最多扫描多少条，0 表示不限', 0)
            ->addOption('threshold', null, Option::VALUE_REQUIRED, 'point 与 lat/lng 的自洽阈值（米）', CoordAudit::DEFAULT_THRESHOLD)
            ->addOption('show', null, Option::VALUE_REQUIRED, '每个模块最多打印多少条明细', 10)
            ->addOption('fix', null, Option::VALUE_NONE, '真正写库（默认只体检）')
            ->addOption('backup', null, Option::VALUE_NONE, '写库前把原 point / lat / lng 备份到 <表名>_geo_bak_<时间>')
            ->addOption('assume-legacy', null, Option::VALUE_NONE, '无证据时也把 point 当老 BD09 换算（整批断言，慎用）')
            ->addOption('force', null, Option::VALUE_NONE, '允许 --assume-legacy 在同一模块上重跑（会二次换算）')
            ->setDescription('把 activity / local / reservation / classroom 的存量 point 从 BD09 迁移为 GCJ02');
    }

    protected function execute(Input $input, Output $output)
    {
        $module = strtolower(trim((string) $input->getOption('module')));
        $modules = $module === '' || $module === 'all' ? array_keys(self::MODULES) : [$module];
        foreach ($modules as $name) {
            if (!isset(self::MODULES[$name])) {
                $output->writeln('<error>未知模块：' . $name . '（可选 activity / local / reservation / classroom / all）</error>');

                return 1;
            }
        }

        $fix          = (bool) $input->getOption('fix');
        $backup       = (bool) $input->getOption('backup');
        $assumeLegacy = (bool) $input->getOption('assume-legacy');
        $force        = (bool) $input->getOption('force');
        $shopid       = max(0, (int) $input->getOption('shopid'));
        $limit        = max(0, (int) $input->getOption('limit'));
        $show         = max(0, (int) $input->getOption('show'));
        $threshold    = (float) $input->getOption('threshold');
        if ($threshold < 0) {
            $threshold = CoordAudit::DEFAULT_THRESHOLD;
        }

        $output->writeln('<info>[lbs:to-gcj02]</info> 目标口径：point 恒 GCJ02'
            . ($fix ? '（--fix：会写库' . ($backup ? '，先建备份表' : '，未开 --backup') . '）' : '（只体检，不改库）')
            . ($assumeLegacy ? ' · --assume-legacy 已开启' : ''));

        if ($assumeLegacy && $fix && !$force) {
            try {
                $done = Db::name(self::LOG_TABLE)
                    ->where('action', 'assume_legacy')
                    ->where('module', 'in', $modules)
                    ->column('module');
            } catch (\Throwable $e) {
                $done = [];
            }
            $done = array_values(array_unique(array_map('strval', $done)));
            if ($done) {
                $output->writeln('<error>' . implode(' / ', $done) . ' 已经用 --assume-legacy 迁移过一次：'
                    . '这批 point 现在已是 GCJ02，再换算一次会偏 600~950m。确需重跑请加 --force</error>');

                return 1;
            }
        }

        if ($assumeLegacy && !$fix) {
            $output->writeln('<comment>注意：--assume-legacy 只在 --fix 时生效，本次体检按"有证据才换算"统计</comment>');
        }

        $failed = 0;
        foreach ($modules as $name) {
            $failed += $this->runModule($name, [
                'fix'          => $fix,
                'backup'       => $backup,
                'assumeLegacy' => $assumeLegacy && $fix,
                'shopid'       => $shopid,
                'limit'        => $limit,
                'show'         => $show,
                'threshold'    => $threshold,
            ], $output);
            $output->writeln('');
        }

        // 收尾提醒按库的真实状态拼：列已经删掉就别再让人"去执行第 11 段"
        $tail = '<comment>提醒：坐标为「无坐标 / 非法坐标」的记录本命令不动（没有可信位置）。'
            . 'activity 与 local 迁移后请再跑各自的 lbs-backfill 补 city_code';
        try {
            $rsvTable  = Db::name('reservation_store')->getTable();
            $rsvHasCol = $this->tableExists($rsvTable) && $this->columnExists($rsvTable, 'point_coord');
        } catch (\Throwable $e) {
            $rsvHasCol = false;
        }
        $tail .= $rsvHasCol
            ? '；reservation 请执行 info/upgrade.sql 第 11 段删除 point_coord 列。</comment>'
            : '；reservation 的 point_coord 列已删除（≥1.3.0），无需再执行删列脚本。</comment>';
        $output->writeln($tail);

        return $failed > 0 ? 1 : 0;
    }

    /**
     * 处理单个模块
     *
     * @param array<string, mixed> $opt
     * @return int 失败条数
     */
    protected function runModule(string $name, array $opt, Output $output): int
    {
        $conf  = self::MODULES[$name];
        $table = Db::name($conf['table'])->getTable();
        $label = '[' . $name . ']';
        $show  = (int) $opt['show'];

        try {
            if (!$this->tableExists($table)) {
                $output->writeln($label . ' <comment>表 ' . $table . ' 不存在，跳过（该模块未安装）</comment>');

                return 0;
            }
            // 未执行模块 upgrade.sql 时表里还没有 lat/lng，直接查会抛 SQL 错误，先给出明确指引
            if ($conf['has_latlng'] && (!$this->columnExists($table, 'lat') || !$this->columnExists($table, 'lng'))) {
                $output->writeln($label . ' <error>表 ' . $table . ' 缺少 lat/lng 列，请先执行该模块 info/upgrade.sql 后再迁移</error>');

                return 1;
            }
            $hasCoordCol = $conf['coord_col'] && $this->columnExists($table, 'point_coord');
            $rows = $this->query($conf, $table, $opt['shopid'], $opt['limit']);
        } catch (\Throwable $e) {
            $output->writeln($label . ' <error>读取失败：' . $e->getMessage() . '</error>');

            return 1;
        }

        if (!$rows) {
            $output->writeln($label . ' <comment>没有记录</comment>');

            return 0;
        }

        $plan     = [];   // id => 换算结果
        $evidence = 0;    // 有证据（坐标偏差 / 来源标记）
        $assumed  = 0;    // 靠 --assume-legacy 判定
        $kept     = 0;    // 已是 GCJ02
        $undecided = 0;   // 无任何证据可判（reservation 删列后即如此）
        $skipped  = [];   // 放弃原因 => 条数
        $printed  = 0;

        // legacy_default 模块是否已经用 --assume-legacy 迁移过（留痕即证据）：
        // 迁移过的库再跑例行体检时，自洽行就是真 GCJ02，不能每次都报「疑似仍是百度坐标」
        $migrated = false;
        if (!empty($conf['legacy_default'])) {
            try {
                $migrated = (bool) Db::name(self::LOG_TABLE)
                    ->where('action', 'assume_legacy')
                    ->where('module', $name)
                    ->count();
            } catch (\Throwable $e) {
                // 留痕表还没建（从没迁移过）时视为未迁移
                $migrated = false;
            }
        }

        foreach ($rows as $row) {
            $point = trim((string) ($row['point'] ?? ''));
            if ($point === '') {
                $skipped['无坐标'] = ($skipped['无坐标'] ?? 0) + 1;
                continue;
            }
            if (GeoCoord::normalizePoint($point) === '') {
                $skipped['非法坐标'] = ($skipped['非法坐标'] ?? 0) + 1;
                $this->trace($output, $label, $row, '非法坐标，需后台重新选点', $show, $printed);
                continue;
            }

            // ① 显式来源标记（reservation）：最可靠的证据
            if ($hasCoordCol) {
                $coord = strtolower(trim((string) ($row['point_coord'] ?? '')));
                if ($coord === 'gcj02') {
                    $kept++;
                    continue;
                }
                if ($coord === 'bd09') {
                    $plan[$row['id']] = CoordAudit::repairLegacyBd09($point);
                    $evidence++;
                    continue;
                }
                // 空串：改造前没记来源。有 lat/lng 可以按偏差判，没有就只能人工
                if (!$conf['has_latlng']) {
                    if ($opt['assumeLegacy']) {
                        $plan[$row['id']] = CoordAudit::repairLegacyBd09($point);
                        $assumed++;
                        continue;
                    }
                    $skipped['来源未知（无 lat/lng 可判）'] = ($skipped['来源未知（无 lat/lng 可判）'] ?? 0) + 1;
                    $this->trace($output, $label, $row, '无来源标记也无 lat/lng，无法判定坐标系', $show, $printed);
                    continue;
                }
            }

            // ② 坐标偏差证据（activity / local，或 reservation 的空标记但... 无 lat/lng，走不到这里）
            $verdict = CoordAudit::inspect($row, $opt['threshold']);
            if ($verdict['status'] === CoordAudit::COORD_SYSTEM) {
                $plan[$row['id']] = CoordAudit::repairLegacyBd09($point);
                $evidence++;
                continue;
            }
            if ($verdict['status'] === CoordAudit::OK || $verdict['status'] === CoordAudit::STALE_GEO
                || $verdict['status'] === CoordAudit::MISSING_GEO) {
                // 自洽 / 派生列过期都说明不了 point 的口径：可能是已 GCJ02，也可能是整批老 BD09
                if ($opt['assumeLegacy']) {
                    $plan[$row['id']] = CoordAudit::repairLegacyBd09($point);
                    $assumed++;
                    continue;
                }
                // 历史只接过百度选点的模块（classroom）：只要没有证据就不能当成「已是 GCJ02」。
                // 这类模块的存量 point 100% 是 BD09，而 lat/lng 一旦被后台编辑写入（按 point 回填）
                // 就会自洽成 OK，若把 OK 记成「已是 GCJ02」，输出会给人"检查过、没问题"的错觉，
                // 实际坐标仍然偏 500~900 米。所以未留痕前一律要求显式 --assume-legacy。
                if (!empty($conf['legacy_default']) && !$migrated) {
                    $skipped['疑似仍是百度坐标（需 --assume-legacy）'] = ($skipped['疑似仍是百度坐标（需 --assume-legacy）'] ?? 0) + 1;
                    $this->trace($output, $label, $row, '历史坐标来自百度选点，需 --assume-legacy 换算为 GCJ02', $show, $printed);
                    continue;
                }
                // reservation 没有 lat/lng，标记列删掉之后连"自洽"都无从谈起：
                // 这种行不能记成「已是 GCJ02」，否则输出会给人"检查过、没问题"的错觉
                if (!$conf['has_latlng']) {
                    $undecided++;
                    $this->trace($output, $label, $row, '无来源标记列也无 lat/lng，无法判定坐标系', $show, $printed);
                    continue;
                }
                $kept++;
                continue;
            }

            $skipped[CoordAudit::label($verdict['status'])] = ($skipped[CoordAudit::label($verdict['status'])] ?? 0) + 1;
        }

        $total   = count($plan);
        $converted = 0;
        $failed  = 0;
        $bakTable = '';

        if ($total > 0 && $opt['fix']) {
            if ($opt['backup']) {
                try {
                    $bakTable = $this->backup($table, $conf);
                    $output->writeln($label . ' 备份表：<info>' . $bakTable . '</info>');
                } catch (\Throwable $e) {
                    $output->writeln($label . ' <error>建备份表失败，已中止本模块：' . $e->getMessage() . '</error>');

                    return 1;
                }
            }

            foreach ($plan as $id => $repair) {
                if ($repair === null) {
                    $skipped['换算失败（坐标非法）'] = ($skipped['换算失败（坐标非法）'] ?? 0) + 1;
                    continue;
                }
                $data = ['point' => $repair['point']];
                if ($conf['has_latlng']) {
                    $data['lat'] = $repair['lat'];
                    $data['lng'] = $repair['lng'];
                }
                if ($hasCoordCol) {
                    // 换算完就把来源改成 gcj02：这样 upgrade.sql 删列前的兜底清零不会误伤
                    $data['point_coord'] = 'gcj02';
                }
                try {
                    Db::name($conf['table'])->where('id', $id)->update($data);
                    $converted++;
                } catch (\Throwable $e) {
                    $failed++;
                    $output->writeln($label . ' <error>  #' . $id . ' 写库失败：' . $e->getMessage() . '</error>');
                }
            }

            if ($converted > 0) {
                $this->writeLog($name, $opt['assumeLegacy'] ? 'assume_legacy' : 'evidence', $converted);
            }
        }

        $summary = '扫描 ' . count($rows) . ' 条：待换算 ' . $total
            . '（证据 ' . $evidence . ($assumed > 0 ? ' + 断言 ' . $assumed : '') . '）'
            . ' · 已是 GCJ02 ' . $kept;
        if ($undecided > 0) {
            $summary .= ' · 无法判定 ' . $undecided;
        }
        foreach ($skipped as $reason => $count) {
            $summary .= ' · ' . $reason . ' ' . $count;
        }
        if ($opt['fix']) {
            $summary .= ' → 已换算 ' . $converted . ' 条';
            if ($failed > 0) {
                $summary .= '，失败 ' . $failed . ' 条';
            }
        }
        $output->writeln($label . ' ' . $summary);

        if ($total > 0 && !$opt['fix']) {
            $output->writeln($label . ' <comment>加 --fix 执行迁移（建议同时 --backup）</comment>');
        }
        if ($total === 0 && $kept > 0 && !$opt['assumeLegacy']) {
            $output->writeln($label . ' <comment>没有可判定的老口径记录。若确认整批 point 来自百度选点'
                . '（自洽但整体偏 600~950m），加 --assume-legacy 强制换算</comment>');
        }
        if ($undecided > 0) {
            $output->writeln($label . ' <comment>有 ' . $undecided . ' 条「无法判定」：这个模块既没有 `point_coord` 标记列、'
                . '也没有 `lat/lng` 可对照，命令无从判断口径（reservation 自 1.3.0 起删列后即如此）。'
                . '确认整批来自百度时代就加 --assume-legacy；更稳妥的做法是后台「按地址校准定位」逐店重取</comment>');
        }
        if ($bakTable !== '') {
            // 回滚语句按模块真实列拼：reservation 没有 lat/lng，套用活动那版会直接语法错
            $setSql = 't.point = b.point';
            if ($conf['has_latlng']) {
                $setSql .= ', t.lat = b.lat, t.lng = b.lng';
            }
            $output->writeln($label . ' <comment>回滚：UPDATE ' . $table . ' t JOIN ' . $bakTable
                . ' b ON b.id = t.id SET ' . $setSql . ';</comment>');
        }

        return $failed;
    }

    /**
     * 取待迁移记录
     *
     * @param array<string, mixed> $conf
     * @return array<int, array<string, mixed>>
     */
    protected function query(array $conf, string $table, int $shopid, int $limit): array
    {
        $fields = ['id', 'point'];
        if ($conf['has_latlng']) {
            $fields[] = 'lat';
            $fields[] = 'lng';
        }
        if ($conf['coord_col'] && $this->columnExists($table, 'point_coord')) {
            $fields[] = 'point_coord';
        }
        if ($this->columnExists($table, 'shopid')) {
            $fields[] = 'shopid';
        }

        $query = Db::name($conf['table'])->field(implode(',', $fields));
        if ($conf['live'] !== '') {
            $query->whereRaw($conf['live']);
        }
        if ($shopid > 0 && in_array('shopid', $fields, true)) {
            $query->where('shopid', $shopid);
        }
        if ($limit > 0) {
            $query->limit($limit);
        }

        return $query->order('id')->select()->toArray();
    }

    /**
     * 备份坐标列
     *
     * 只备份会改的三列（point / lat / lng）+ id：备份表是临时回滚手段，
     * 不复制整表，避免在大表上做一次全量拷贝。
     *
     * @param array<string, mixed> $conf
     */
    protected function backup(string $table, array $conf): string
    {
        $columns = ['id', 'point'];
        if ($conf['has_latlng']) {
            $columns[] = 'lat';
            $columns[] = 'lng';
        }
        // 有来源标记列的模块（reservation）把标记一起备下来：它是"这一行到底该不该换算"的唯一证据
        if ($conf['coord_col'] && $this->columnExists($table, 'point_coord')) {
            $columns[] = 'point_coord';
        }
        $bak = $table . '_geo_bak_' . date('YmdHis');
        Db::execute('CREATE TABLE `' . $bak . '` AS SELECT `' . implode('`,`', $columns) . '` FROM `' . $table . '`');

        return $bak;
    }

    /**
     * 迁移留痕（--assume-legacy 的防重跑依据）
     */
    protected function writeLog(string $module, string $action, int $rows): void
    {
        try {
            $table = Db::name(self::LOG_TABLE)->getTable();
            if (!$this->tableExists($table)) {
                Db::execute('CREATE TABLE IF NOT EXISTS `' . $table . '` ('
                    . '`id` int(11) unsigned NOT NULL AUTO_INCREMENT,'
                    . '`module` varchar(32) NOT NULL DEFAULT \'\' COMMENT \'模块\','
                    . '`action` varchar(32) NOT NULL DEFAULT \'\' COMMENT \'迁移方式\','
                    . '`rows` int(11) unsigned NOT NULL DEFAULT \'0\' COMMENT \'迁移条数\','
                    . '`create_time` int(11) unsigned NOT NULL DEFAULT \'0\' COMMENT \'执行时间\','
                    . 'PRIMARY KEY (`id`),KEY `idx_module` (`module`)'
                    . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT=\'坐标口径迁移留痕\'');
            }
            Db::name(self::LOG_TABLE)->insert([
                'module'      => $module,
                'action'      => $action,
                'rows'        => $rows,
                'create_time' => time(),
            ]);
        } catch (\Throwable $e) {
            // 留痕失败不影响迁移结果，但要让操作者知道（下次 --assume-legacy 会失去防重跑保护）
            throw new \RuntimeException('迁移留痕写入失败，请手动记录本次结果：' . $e->getMessage());
        }
    }

    /**
     * 打印一条明细（按 --show 截断）
     *
     * @param array<string, mixed> $row
     */
    protected function trace(Output $output, string $label, array $row, string $hint, int $show, int &$printed): void
    {
        if ($printed >= $show) {
            return;
        }
        $printed++;
        $output->writeln($label . '   #' . $row['id'] . ' point=' . (string) ($row['point'] ?? '')
            . '（' . $hint . '）');
    }

    /**
     * 表是否存在
     */
    protected function tableExists(string $table): bool
    {
        return (int) Db::query(
            'SELECT COUNT(*) AS c FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            [$table]
        )[0]['c'] > 0;
    }

    /**
     * 列是否存在
     */
    protected function columnExists(string $table, string $column): bool
    {
        return (int) Db::query(
            'SELECT COUNT(*) AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$table, $column]
        )[0]['c'] > 0;
    }
}
