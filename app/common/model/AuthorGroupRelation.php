<?php

namespace app\common\model;

/**
 * 角色用户-角色类型关联
 *
 * 一个角色用户（author）可以绑定多个角色类型（author_group）。
 * 关联表是唯一事实源，`author.group_id` 只保留「主角色类型」。
 */
class AuthorGroupRelation extends Base
{
    /**
     * 关联表只有 create_time，没有 update_time：
     * 关闭自动时间戳，避免 TP 写入不存在的 update_time 字段。
     */
    protected $autoWriteTimestamp = false;
}
