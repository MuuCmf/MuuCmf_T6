<?php

namespace app\common\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Argument;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;

/**
 * 行为日志归档与清理
 *
 * 将超过保留期的日志迁移到归档表后从主表删除，避免 action_log 无限增长。
 * 用法：
 *   php think action:archive
 *   php think action:archive 30
 *   php think action:archive 30 --batch 500 --dry-run
 */
class ActionLogArchive extends Command
{
    /** 默认保留天数 */
    const DEFAULT_KEEP_DAYS = 90;

    /** 默认每批迁移条数 */
    const DEFAULT_BATCH = 1000;

    protected function configure()
    {
        $this->setName('action:archive')
            ->addArgument('days', Argument::OPTIONAL, '保留天数，默认 ' . self::DEFAULT_KEEP_DAYS . ' 天')
            ->addOption('batch', null, Option::VALUE_OPTIONAL, '每批迁移条数（默认 ' . self::DEFAULT_BATCH . '）')
            ->addOption('dry-run', null, Option::VALUE_NONE, '只统计待归档数量，不写库')
            ->setDescription('归档并清理过期的行为日志');
    }

    protected function execute(Input $input, Output $output)
    {
        $days = (int)($input->getArgument('days') ?? self::DEFAULT_KEEP_DAYS);
        if ($days < 1) {
            $output->error('保留天数必须大于 0');
            return 1;
        }

        $batch = max(100, (int)($input->getOption('batch') ?? self::DEFAULT_BATCH));
        $dryRun = (bool)$input->getOption('dry-run');
        // 按自然日计算截止时间，保留今天往前 days 天以内的日志
        $deadline = strtotime(date('Y-m-d')) - $days * 86400;

        $total = Db::name('action_log')->where('create_time', '<', $deadline)->count();
        $output->writeln(sprintf(
            '保留 %d 天，截止 %s，待归档 %d 条',
            $days,
            date('Y-m-d H:i:s', $deadline),
            $total
        ));

        if ($dryRun || $total === 0) {
            return 0;
        }

        $archived = 0;
        try {
            while (true) {
                $ids = Db::name('action_log')
                    ->where('create_time', '<', $deadline)
                    ->order('id', 'asc')
                    ->limit($batch)
                    ->column('id');
                if (empty($ids)) {
                    break;
                }

                // 同一事务内完成迁移与删除，避免中途失败导致日志重复或丢失
                Db::transaction(function () use ($ids) {
                    $rows = Db::name('action_log')->where('id', 'in', $ids)->select()->toArray();
                    if (!empty($rows)) {
                        Db::name('action_log_archive')->insertAll($rows, 500);
                    }
                    Db::name('action_log')->where('id', 'in', $ids)->delete();
                });

                $archived += count($ids);
                $output->writeln(sprintf('已归档 %d / %d 条', $archived, $total));

                if (count($ids) < $batch) {
                    break;
                }
            }
        } catch (\Throwable $e) {
            $output->error('归档失败（请确认已执行 data/upgrade.sql 创建 muucmf_action_log_archive 表）：' . $e->getMessage());
            return 1;
        }

        $output->info(sprintf('归档完成，共迁移 %d 条，主表剩余 %d 条', $archived, Db::name('action_log')->count()));

        return 0;
    }
}
