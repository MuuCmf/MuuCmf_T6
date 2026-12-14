<?php
declare (strict_types = 1);

namespace app\common\service;

use app\common\model\Search as SearchModel;
use think\facade\Log;

/**
 * 内容搜索索引同步。
 *
 * 统一口径：只有 status=1（已上架）才写入索引；下架、待审核、驳回、
 * 删除都必须移除索引，避免全局搜索命中不可访问内容。
 */
final class ContentSearchIndex
{
    public static function sync(
        int $shopid,
        string $app,
        int $infoId,
        string $infoType,
        int $status,
        string $title,
        string $description,
        string $cover = ''
    ): void {
        if ($shopid <= 0 || $infoId <= 0) {
            return;
        }

        try {
            $search = new SearchModel();
            if ($status === 1) {
                $search->add($shopid, $app, $infoId, $infoType, $title, $description, $cover);
                return;
            }
            $search->remove($shopid, $app, $infoId, $infoType);
        } catch (\Throwable $e) {
            // 索引失败不能影响主流程，记录后由重建脚本兜底
            Log::error(sprintf(
                '[search-index] sync failed app=%s type=%s id=%d status=%d: %s',
                $app,
                $infoType,
                $infoId,
                $status,
                $e->getMessage()
            ));
        }
    }

    /**
     * 批量同步一组内容行（需包含 id/title/description/cover）。
     */
    public static function syncRows(iterable $rows, int $shopid, string $app, string $type, int $status): void
    {
        foreach ($rows as $row) {
            if (is_object($row) && method_exists($row, 'toArray')) {
                $row = $row->toArray();
            } elseif (!is_array($row)) {
                $row = (array)$row;
            }
            self::sync(
                $shopid,
                $app,
                (int)($row['id'] ?? 0),
                $type,
                $status,
                (string)($row['title'] ?? ''),
                (string)($row['description'] ?? ''),
                (string)($row['cover'] ?? '')
            );
        }
    }
}