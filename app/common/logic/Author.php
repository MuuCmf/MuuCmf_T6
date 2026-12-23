<?php

namespace app\common\logic;

use app\common\model\AuthorGroup;
/*
 * 作者数据逻辑层
 */

class Author extends Base
{

     protected array $__status = [
        0 => '已禁用',
        1 => '已启用',
        -1 => '未审核',
        -2 => '审核未通过',
        -3 => '已删除',
    ];

    /**
     * 条件查询
     * @param  string $keyword       [description]
     * @param  string $status        状态：all:所有 （不包括已删除）1：已上架 0：已下架 -1：未审核 -2：审核未通过 -3：已删除
     * @return array                [description]
     */
    public function getMap($shopid, $keyword = '', $status = 'all')
    {
        //初始化查询条件
        $map = [];

        if (!empty($shopid)) {
            $map[] = ['shopid', '=', $shopid];
        }

        if ($status == 'all') {
            $map[] = ['status', '>=', -2];
        } elseif ($status == 0) {
            $map[] = ['status', '>=', $status];
        } else {
            $map[] = ['status', '=', $status];
        }

        if (!empty($keyword)) {
            $map[] = ['name', 'like', '%' . $keyword . '%'];
        }

        return $map;
    }

    /**
     * 格式化数据
     */
    public function formatData($data)
    {
        if (!empty($data)) {
            $data = $this->setCoverAttr($data, '1:1');
            if(!empty($data['content'])){
                $data['content'] = htmlspecialchars_decode($data['content']);
            }
            
            // 绑定用户的创造者获取用户数据
            if (!empty($data['uid'])) {
                $data['user_info'] = query_user($data['uid']);
            }

            // 批量接口已通过 AuthorGroupBinder::attach() 注入 group（含多类型），这里跳过单行查询
            // 注意调用方可能传模型对象，array_key_exists 只接受数组，需分支判断
            $hasGroup = is_array($data)
                ? array_key_exists('group', $data)
                : (isset($data['group']) && $data['group'] !== null);
            if (!$hasGroup) {
                $data['group'] = !empty($data['group_id'])
                    ? (new AuthorGroup())->where('id', $data['group_id'])->value('title')
                    : '';
            }

            // 状态描述
            $data['status_str'] = $this->__status[$data['status']];
            // 时间处理
            if (!empty($data['create_time'])) {
                $data['create_time_str'] = time_format($data['create_time']);
                $data['create_time_friendly_str'] = friendly_date($data['create_time']);
            }

            if (!empty($data['update_time'])) {
                $data['update_time_str'] = time_format($data['update_time']);
                $data['update_time_friendly_str'] = friendly_date($data['update_time']);
            }

            if (!empty($data['start_time'])) {
                $data['start_time_str'] = time_format($data['start_time']);
            }
        }


        return $data;
    }
}
