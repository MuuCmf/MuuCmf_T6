<?php

namespace app\common\logic;

use app\common\model\Author as AuthorModel;
use app\common\model\Follow as FollowModel;
use app\common\service\AuthorGroupBinder;
use app\common\service\AuthorStatus;
use app\common\service\follow\FollowPolicyRegistry;
/*
 * 关注角色用户数据逻辑层
 */

class AuthorFollow extends Base
{

     protected array $__status = [
        0 => '未关注',
        1 => '已关注',
    ];

    /**
     * 关注、取消关注
     *
     * 关注对象为作者绑定的用户，唯一键：shopid + who_follow + follow_who。
     *
     * @param int $shopid   店铺ID
     * @param int $uid      关注者UID
     * @param int $authorId 关注来源作者ID
     * @return array{success: bool, msg: string, status?: int}
     */
    public function toggleFollow($shopid, $uid, $authorId)
    {
        $author = (new AuthorModel())->where('id', $authorId)->field('id,uid,status')->find();
        if (empty($author)) {
            return ['success' => false, 'msg' => '用户不存在'];
        }
        if (empty($author['uid'])) {
            return ['success' => false, 'msg' => '该角色用户未绑定用户，暂不支持关注'];
        }
        if ($author['uid'] == $uid) {
            return ['success' => false, 'msg' => '不能关注自己'];
        }

        $followModel = new FollowModel();
        $follow = $followModel->where([
            ['shopid', '=', $shopid],
            ['who_follow', '=', $uid],
            ['follow_who', '=', $author['uid']],
        ])->find();

        if ($follow) {
            $status = $follow['status'] == 1 ? 0 : 1;
            $data = ['id' => $follow['id'], 'status' => $status];
            if ($status == 1) {
                $data['author_id'] = $authorId;
            }
        } else {
            $status = 1;
            $data = [
                'shopid'     => $shopid,
                'who_follow' => $uid,
                'follow_who' => $author['uid'],
                'author_id'  => $authorId,
                'status'     => 1,
            ];
        }

        // 已下架 / 待审 / 驳回 / 删除的档案不允许新增关注：前台列表与详情都只出 status=1，
        // 直接打接口关注一条不可见档案没有业务意义。取关（$status=0）不拦，避免作者下架后
        // 老粉丝被困在关注列表里无法取消。
        if ($status == 1 && isset($author['status']) && (int)$author['status'] !== 1) {
            return ['success' => false, 'msg' => $this->followBlockedMessage((int)$author['status'])];
        }

        // 关注开关由各模块的「关注策略」接管（app/common/service/follow）：
        // 人才库启用后按其 allow_follow 判定；模块未安装/未启用时策略不表态，行为一字不变。
        // 框架层只认契约，不再出现任何模块类名。取关（$status=0）不拦，避免已关注的用户无法取消。
        if ($status == 1) {
            $decision = FollowPolicyRegistry::decide([
                'shopid'    => (int)$shopid,
                'uid'       => (int)$uid,
                'author_id' => (int)$authorId,
            ]);
            if (!$decision['allowed']) {
                return ['success' => false, 'msg' => $decision['message']];
            }
        }

        if ($followModel->edit($data) === false) {
            return ['success' => false, 'msg' => '发生错误'];
        }

        return ['success' => true, 'msg' => $status ? '已关注' : '已取消', 'status' => $status];
    }

    /**
     * 档案不可关注时的提示语，按审核状态区分，便于用户/客服判断
     *
     * @param int $status author.status：1 上架、-1 待审、-2 驳回、0 禁用、-3 删除
     * @return string
     */
    private function followBlockedMessage($status)
    {
        $map = [
            AuthorStatus::PENDING  => '该角色用户尚未通过审核，暂不支持关注',
            AuthorStatus::REJECTED => '该角色用户已被驳回，暂不支持关注',
            AuthorStatus::DISABLED => '该角色用户已被禁用，暂不支持关注',
            AuthorStatus::DELETED  => '该角色用户已下架，暂不支持关注',
        ];

        return $map[(int)$status] ?? '该角色用户已下架，暂不支持关注';
    }

    /**
     * 是否已关注
     *
     * @param int $shopid   店铺ID
     * @param int $uid      关注者UID
     * @param int $authorId 被关注作者ID
     * @return bool
     */
    public function isFollow($shopid, $uid, $authorId)
    {
        if (empty($uid) || empty($authorId)) {
            return false;
        }

        $followWho = (new AuthorModel())->where('id', $authorId)->value('uid');
        if (empty($followWho)) {
            return false;
        }

        return (bool)(new FollowModel())->where([
            ['shopid', '=', $shopid],
            ['who_follow', '=', $uid],
            ['follow_who', '=', $followWho],
            ['status', '=', 1],
        ])->find();
    }

    /**
     * 格式化数据
     */
    public function formatData($data)
    {
        if (empty($data)) {
            return $data;
        }

        // 关注者：新表为 who_follow，兼容旧数据中的 uid
        $followerUid = $data['who_follow'] ?? ($data['uid'] ?? 0);
        if (!empty($followerUid)) {
            $data['user_info'] = query_user($followerUid);
        }
        $data['uid'] = $followerUid;

        // 被关注作者：优先按 author_id 取，取不到再按绑定用户反查
        $author = null;
        if (!empty($data['author_id'])) {
            $author = (new AuthorModel())->where('id', $data['author_id'])
                ->field('id,group_id,name,cover,description')
                ->find();
        }
        if (empty($author) && !empty($data['follow_who'])) {
            $map = [['uid', '=', $data['follow_who']]];
            if (!empty($data['shopid'])) {
                $map[] = ['shopid', '=', $data['shopid']];
            }
            $author = (new AuthorModel())->where($map)
                ->field('id,group_id,name,cover,description')
                ->find();
        }

        if (!empty($author)) {
            $author = $author->toArray();
            //处理缩微图
            $width = 100;
            $height = 100;
            $author['cover_100'] = get_thumb_image($author['cover'], intval($width), intval($height));
            $author['cover_200'] = get_thumb_image($author['cover'], intval($width * 2), intval($height * 2));
            $author['cover_300'] = get_thumb_image($author['cover'], intval($width * 3), intval($height * 3));
            $author['cover_400'] = get_thumb_image($author['cover'], intval($width * 4), intval($height * 4));
            $author['cover_800'] = get_thumb_image($author['cover'], intval($width * 8), intval($height * 8));

            // 角色类型：getGroupIdsBatch 一次查询取多值，group 回落主类型（历史数据由 attach 兜底）
            $rows = [$author];
            (new AuthorGroupBinder())->attach($rows);
            $author = $rows[0];

            $data['author'] = $author;
            if (empty($data['author_id'])) {
                $data['author_id'] = $author['id'];
            }
        }

        // 状态描述
        if (isset($data['status'])) {
            $data['status_str'] = $this->__status[$data['status']] ?? '';
        }
        // 时间处理
        if (!empty($data['create_time'])) {
            $data['create_time_str'] = time_format($data['create_time']);
            $data['create_time_friendly_str'] = friendly_date($data['create_time']);
        }

        if (!empty($data['update_time'])) {
            $data['update_time_str'] = time_format($data['update_time']);
            $data['update_time_friendly_str'] = friendly_date($data['update_time']);
        }

        return $data;
    }
}
