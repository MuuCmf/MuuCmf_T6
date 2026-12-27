<?php

namespace app\api\controller;

use app\common\service\OrderParser;
use app\common\service\AuthorGroupBinder;

use app\common\controller\Api;
use app\common\model\Author as AuthorModel;
use app\common\logic\Author as AuthorLogic;
use app\common\model\Follow as FollowModel;
use app\common\logic\AuthorFollow as AuthorFollowLogic;

/**
 * 作者控制器，逐渐废弃，逐步迁移至Role控制器
 *
 * @deprecated 前台角色接口已统一收敛至 api/controller/Role.php（方法集为其超集）；
 *             本控制器仅保留兼容直至调用方全部迁移，不再新增能力。
 *             2026-12-26 已完成调用方迁移：后台选创作者弹窗、移动端达人列表/详情/关注/我的关注、
 *             微页 DIY 配置下发全部改用 api/role/*；本控制器仅为已发布旧客户端保留兼容。
 */
class Author extends Api
{
    protected AuthorModel $AuthorModel;
    protected AuthorLogic $AuthorLogic;
    
    protected $middleware = [
        'app\\common\\middleware\\CheckAuth' => ['only' => ['follow', 'isfollow']]
    ];
    
    /**
     * 构造方法
     * @access public
     */
    public function __construct()
    {
        parent::__construct();
        $this->_initialize();
    }

    public function _initialize()
    {
        $this->AuthorModel   = new AuthorModel();  //模型
        $this->AuthorLogic   = new AuthorLogic();  //逻辑
    }

    /**
     * 作者列表
     */
    public function lists()
    {
        $rows = input('rows', 20, 'intval');
        $rows = max($rows, 100);
        $keyword = input('keyword', '', 'text');
        $order_field = input('order_field', 'id', 'text');
        $order_type = input('order_type', 'desc', 'text');
        // 定义允许排序的字段白名单
        $allowed_fields = ['id', 'create_time', 'update_time'];
        $allowed_types = ['asc', 'desc'];
        // 白名单验证
        $order_field = in_array($order_field, $allowed_fields) ? $order_field : 'create_time';
        $order_type = in_array($order_type, $allowed_types) ? $order_type : 'desc';
        // 作者置顶 sort 恒前置，其余字段按 author 表结构校验
        $order = OrderParser::sql('author', $order_field, $order_type, [], 'id', '`sort` DESC', '', true);

        // 查询条件
        $map = $this->AuthorLogic->getMap($this->shopid, $keyword, 1);
        $fields = '*';
        $lists = $this->AuthorModel->getListByPage($map, $order, $fields, $rows);
        $lists = $lists->toArray();
        // 批量注入多角色类型（groups），移动端据此展示多标签
        (new AuthorGroupBinder())->attach($lists['data']);
        foreach ($lists['data'] as &$val) {
            $val = $this->AuthorLogic->formatData($val);
        }
        unset($val);
        // ajax请求返回数据
        return $this->success('success', $lists);
    }

    /**
     * 详情
     * @access public
     * @param      integer  $id     The identifier
     * @return     json
    */
    public function detail()
    {
        $id = input('id', 0, 'intval');
        if ($id <= 0) {
            return $this->error('缺少参数');
        }

        // 口径与 lists() / api/role/detail 一致：同店 + 已上架。
        // 旧实现按主键裸取（getDataById）后再拼一份从没用过的 $map，导致不登录也能按自增 id
        // 遍历读到待审(-1)/驳回(-2)/禁用(0)/已删除(-3)档案，并带回 avatar_card、certificate、auth、reason。
        $author = $this->AuthorModel->getDataByMap([
            ['id', '=', $id],
            ['shopid', '=', $this->shopid],
            ['status', '=', 1],
        ]);
        if (empty($author)) {
            return $this->error('error');
        }

        // 转数组后注入多角色类型，formatData 见到 group 即跳过单值查询
        $rows = [$author->toArray()];
        (new AuthorGroupBinder())->attach($rows);

        return $this->success('success', $this->AuthorLogic->formatData($rows[0]));
    }

    /**
     * 关注、取消关注
     */
    public function follow()
    {
        $author_id = input('author_id', 0, 'intval');
        $uid = get_uid();

        if (empty($author_id)) {
            return $this->error('缺少参数');
        }

        $result = (new AuthorFollowLogic())->toggleFollow($this->shopid, $uid, $author_id);
        if (empty($result['success'])) {
            return $this->error($result['msg']);
        }

        return $this->success($result['msg']);
    }

    /**
     * 是否已关注
     */
    public function isfollow()
    {
        $author_id = input('author_id', 0, 'intval');
        $uid = get_uid();

        if ((new AuthorFollowLogic())->isFollow($this->shopid, $uid, $author_id)) {
            return $this->success('已关注');
        }

        return $this->error('未关注或缺少参数');
    }

    /**
     * 关注角色用户列表
     */
    public function followList()
    {
        $uid = get_uid();
        $rows = input('rows', 20, 'intval');
        $order_field = input('order_field', 'id', 'text');
        $order_type = input('order_type', 'desc', 'text');
        // 定义允许排序的字段白名单
        $allowed_fields = ['id', 'create_time', 'update_time'];
        $allowed_types = ['asc', 'desc'];
        // 白名单验证
        $order_field = in_array($order_field, $allowed_fields) ? $order_field : 'create_time';
        $order_type = in_array($order_type, $allowed_types) ? $order_type : 'desc';
        // 排序
        $order = OrderParser::sql('follow', $order_field, $order_type);

        // 查询条件
        $map = [
            ['shopid', '=', $this->shopid],
            ['who_follow', '=', $uid],
            ['status', '=', 1]
        ];
        $fields = '*';
        $lists = (new FollowModel())->getListByPage($map, $order, $fields, $rows);
        $lists = $lists->toArray();
        foreach ($lists['data'] as &$val) {
            $val = (new AuthorFollowLogic())->formatData($val);
        }
        unset($val);
        // ajax请求返回数据
        return $this->success('success', $lists);
    }
}
