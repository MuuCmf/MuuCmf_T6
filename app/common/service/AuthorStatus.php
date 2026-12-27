<?php

namespace app\common\service;

/**
 * 角色用户状态字典（muucmf_author.status）
 *
 * 全站唯一一份「数值 → 语义」映射。历史上框架、creator、talent 各存一份文案字典，
 * 出现过 0/-1 对调的事故（运营按错误状态审核）。这里只固定数值语义，
 * 展示文案允许各模块按业务覆盖：`AuthorStatus::text(1, [1 => '已上架'])`。
 */
class AuthorStatus
{
    /** 已启用（前台可见） */
    const ONLINE = 1;

    /** 已禁用 */
    const DISABLED = 0;

    /** 待审核 */
    const PENDING = -1;

    /** 审核未通过 */
    const REJECTED = -2;

    /** 已删除 */
    const DELETED = -3;

    /** 默认文案（与框架既有口径一致，改文案要同步所有读这个字典的页面） */
    const TEXT = [
        self::ONLINE   => '已启用',
        self::DISABLED => '已禁用',
        self::PENDING  => '未审核',
        self::REJECTED => '审核未通过',
        self::DELETED  => '已删除',
    ];

    /**
     * 状态文案
     *
     * @param int   $status muucmf_author.status
     * @param array $labels 模块级文案覆盖，如 [self::ONLINE => '已上架']
     */
    public static function text(int $status, array $labels = []): string
    {
        $map = $labels ? array_merge(self::TEXT, $labels) : self::TEXT;

        return $map[$status] ?? '';
    }
}
