<?php
declare (strict_types = 1);

namespace app\articles\service;

use app\articles\model\ArticlesCategory as CategoryModel;

/**
 * 文章分类级联
 *
 * 后台禁用父级时，把同一店铺下的所有后代节点一起禁用，避免出现
 * “父级已禁用、子级仍启用”的孤儿数据。启用父级不反向恢复子级。
 */
final class TaxonomyCascade
{
    public static function category(int $shopid, array $ids): array
    {
        $all = array_values(array_unique(array_filter(
            array_map('intval', $ids),
            static function (int $id): bool { return $id > 0; }
        )));
        if (empty($all)) {
            return [];
        }

        $frontier = $all;
        for ($depth = 0; $depth < 20 && !empty($frontier); $depth++) {
            $children = (new CategoryModel())->where('shopid', $shopid)
                ->whereIn('pid', $frontier)
                ->column('id');
            $children = array_values(array_unique(array_filter(
                array_map('intval', $children),
                static function (int $id) use ($all): bool {
                    return $id > 0 && !in_array($id, $all, true);
                }
            )));
            if (empty($children)) {
                break;
            }
            $all = array_merge($all, $children);
            $frontier = $children;
        }

        return array_values(array_unique($all));
    }
}