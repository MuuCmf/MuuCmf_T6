<?php

namespace app\common\service;

use think\facade\Db;

/**
 * 角色用户建档并发与会员归属保护
 *
 * 背景（见 docs/排查-角色用户唯一键-20261224.md）：
 * muucmf_author 不能加 UNIQUE(shopid, uid)——uid=0（未绑定会员的外部专家）与
 * 驳回/删除后可重新建档（status in [0,1,-1] 部分唯一）都是合法设计，
 * MySQL 5.6/5.7 又不支持部分索引。因此并发建档由应用层保证：
 * 1) 事务内先按 (shopid, uid, status) 做 lock(true) 当前读预检，把并发请求串行化；
 * 2) uid>0 时必须对应真实会员，避免建出无法关注 / 归属悬空的档案。
 */
class AuthorGuard
{
    /**
     * 校验 uid 对应的会员存在（uid=0 表示未绑定会员的外部角色，放行）
     *
     * @throws \think\Exception
     */
    public static function assertUidExists(int $uid): void
    {
        if ($uid <= 0) {
            return;
        }
        $exists = Db::name('member')->where('uid', $uid)->value('uid');
        if (!$exists) {
            throw new \think\Exception('绑定的会员不存在：' . $uid);
        }
    }

    /**
     * 事务内锁定并预检「同一会员在本店是否已有有效档案」
     *
     * 调用方必须已经处于 Db::transaction 中，保证行锁持续到事务提交。
     * 与 app/common/validate/Author.php::checkUidUnique 的有效状态集合保持一致。
     *
     * @throws \think\Exception 已有有效档案时抛出，避免双写两份档案导致关注/内容归属分裂
     */
    public static function lockUid(int $uid, int $shopid, int $excludeAuthorId = 0): void
    {
        if ($uid <= 0) {
            return;
        }
        $query = Db::name('author')
            ->where('uid', $uid)
            ->where('status', 'in', [AuthorStatus::ONLINE, AuthorStatus::DISABLED, AuthorStatus::PENDING]);
        if ($shopid > 0) {
            $query->where('shopid', $shopid);
        }
        if ($excludeAuthorId > 0) {
            $query->where('id', '<>', $excludeAuthorId);
        }
        $row = $query->lock(true)->field('id')->find();
        if (!empty($row)) {
            throw new \think\Exception('该用户已经绑定了其他角色用户');
        }
    }
}
