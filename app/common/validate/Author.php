<?php

namespace app\common\validate;

use think\Validate;
use app\common\model\Author as AuthorModel;

/**
 * 角色用户验证器
 */
class Author extends Validate
{
    protected $rule = [
        'name'  =>  'require',
        'description'  =>  'require',
        'cover' => 'require',
        'professional'  =>  'require',
        'group_id' => 'require|gt:0',
        'uid' => 'require|checkUidUnique',
        'content'  =>  'require',
    ];

    protected $message  =   [
        'name.require' =>  '真实姓名不能为空',
        'description.require' => '简短描述不能为空',
        'cover.require' => '封面图还未上传',
        'professional.require' => '职称不能为空',
        'group_id.require' => '角色用户类型未选择',
        'group_id.gt' => '角色用户类型未选择',
        'uid.checkUidUnique' => '该用户已经绑定了其他角色用户',
        'content.require' => '详情描述不能为空',
    ];

    protected $scene = [
        'edit'   =>  ['name', 'description', 'cover', 'professional', 'group_id', 'uid'],
    ];

    protected function checkUidUnique($value, $rule, $data)
    {
        if ($value > 0) {
            $AuthorModel = new AuthorModel();
            $map = [];
            $map[] = ['uid', '=', $value];
            // 同一用户在不同店铺可以分别入驻，唯一性必须限定在当前店铺
            if (!empty($data['shopid'])) {
                $map[] = ['shopid', '=', $data['shopid']];
            }
            // 驳回(-2)/删除(-3) 不占用唯一名额，允许重新提交
            $map[] = ['status', 'in', [0, 1, -1]];
            if (!empty($data['id'])) {
                $map[] = ['id', '<>', $data['id']];
            }

            $count = $AuthorModel->where($map)->count();

            if ($count > 0) {
                return false;
            }
        }

        return true;
    }
}
