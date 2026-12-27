<?php

namespace app\admin\controller;

use app\common\service\OrderParser;
use app\common\service\AuthorGroupBinder;
use app\common\service\AuthorGuard;
use app\common\service\AuthorStatus;
use app\common\service\author\AuthorEventDispatcher;

use think\exception\ValidateException;
use think\facade\Db;
use app\common\validate\Author as AuthorValidate;
use app\common\model\Author as AuthorModel;
use app\common\logic\Author as AuthorLogic;
use app\common\model\AuthorGroup as AuthorGroupModel;
use app\common\model\AuthorGroupRelation as AuthorGroupRelationModel;

class Role extends Admin
{
    protected AuthorModel $AuthorModel;
    protected AuthorLogic $AuthorLogic;
    protected AuthorGroupModel $AuthorGroupModel;

    public function __construct()
    {
        parent::__construct();
        $this->AuthorModel = new AuthorModel();
        $this->AuthorLogic = new AuthorLogic();
        $this->AuthorGroupModel = new AuthorGroupModel();
    }

    /**
     * 角色用户列表
     */
    public function list()
    {
        $map = [];
        $keyword = input('keyword', '', 'text');
        if (!empty($keyword)) {
            $map[] = ['name', 'like', '%' . $keyword . '%'];
        }

        $status = input('status', 'all');
        if ($status === 'all') {
            $map[] = ['status', '>', -3];
        } else {
            if (intval($status) == 1) {
                $map[] = ['status', '=', 1];
            }
            if (intval($status) == 0 && $status != 'all') {
                $map[] = ['status', '=', 0];
            }
            if (intval($status) == -1) {
                $map[] = ['status', '=', -1];
            }
            if (intval($status) == -2) {
                $map[] = ['status', '=', -2];
            }
            if (intval($status) == -3) {
                $map[] = ['status', '=', -3];
            }
        }

        $rows = input('rows', 20, 'intval');
        // rows限制
        $rows = min($rows, 10);
        // 排序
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

        // 角色类型筛选：命中主类型或任一附加类型（走关联表 EXISTS，可命中 group_id 索引）
        $group_id = input('group_id', 0, 'intval');
        $query = $this->AuthorModel->where($map);
        if ($group_id > 0) {
            (new AuthorGroupBinder())->applyGroupScope($query, [$group_id]);
        }

        // 获取分页列表
        $lists = $query->field('*')
            ->order($order)
            ->paginate(['list_rows' => $rows, 'query' => request()->param()], false);

        // 格式化数据
        $lists = $lists->toArray();
        // 批量注入多类型字段，formatData 会据此跳过逐行查标题
        (new AuthorGroupBinder())->attach($lists['data']);
        foreach ($lists['data'] as &$val) {
            $val = $this->AuthorLogic->formatData($val);
        }
        unset($val);

        // json response
        return $this->success('success', $lists);
    }

    /**
     * 编辑/添加
     */
    public function edit()
    {
        $id = input('id', 0, 'intval');
        $title = $id ? "编辑" : "新建";

        if (request()->isPost()) {
            $data = input();
            $data['shopid'] = $this->shopid;

            // 角色类型：兼容 group_ids[] 数组与旧的单值 group_id
            $groupIds = AuthorGroupBinder::normalizeIds($data['group_ids'] ?? $data['group_id'] ?? []);
            if (empty($groupIds)) {
                return $this->error('请至少选择一个角色类型');
            }
            if (count($groupIds) > AuthorGroupBinder::MAX_GROUPS) {
                return $this->error('最多选择 ' . AuthorGroupBinder::MAX_GROUPS . ' 个角色类型');
            }
            // 主类型必须属于已选类型，未指定或越界时回落到第一个
            $primaryGroupId = (int)($data['primary_group_id'] ?? 0);
            if (!in_array($primaryGroupId, $groupIds, true)) {
                $primaryGroupId = $groupIds[0];
            }
            // 验证器仍按主类型校验 group_id；数组字段不能直接写库，先剔除
            $data['group_id'] = $primaryGroupId;
            unset($data['group_ids'], $data['primary_group_id']);

            // 数据验证
            try {
                validate(AuthorValidate::class)->scene('edit')->check($data);
                AuthorGuard::assertUidExists((int)($data['uid'] ?? 0));
            } catch (ValidateException $e) {
                // 验证失败 输出错误信息
                return $this->error($e->getError());
            } catch (\think\Exception $e) {
                return $this->error($e->getMessage());
            }

            $binder = new AuthorGroupBinder();
            $ownedGroupIds = !empty($data['id']) ? $binder->getGroupIds((int)$data['id']) : [];

            // 角色档案与关联表必须同一事务，避免只写成功一半
            try {
                $res = Db::transaction(function () use ($data, $groupIds, $primaryGroupId, $ownedGroupIds, $binder) {
                    AuthorGuard::lockUid((int)($data['uid'] ?? 0), (int)$this->shopid, (int)($data['id'] ?? 0));
                    $authorId = $this->AuthorModel->edit($data);
                    if (!$authorId) {
                        throw new \think\Exception(!empty($data['id']) ? '保存失败' : '新建失败');
                    }
                    $binder->sync((int)$authorId, $groupIds, $primaryGroupId, $ownedGroupIds);
                    return $authorId;
                });
            } catch (\Throwable $e) {
                return $this->error($e->getMessage() ?: '保存失败');
            }

            if ($res) {
                AuthorEventDispatcher::changed([(int)$res], (int)$this->shopid, AuthorStatus::ONLINE);
                return $this->success($title . '成功', [
                    'id'                => $res,
                    'group_ids'         => $groupIds,
                    'primary_group_id'  => $primaryGroupId,
                ], cookie('__forward__'));
            } else {
                return $this->error($title . '失败');
            }
        }
    }

    /**
     * 设置内容状态
     *
     * 数值语义统一走 AuthorStatus：1 启用 / 0 禁用 / -1 待审核 / -2 审核未通过 / -3 已删除。
     * 旧实现把 -1 当「删除」且无状态白名单、无店铺隔离，会与审核队列和 talent 档案目录打架；
     * 旧后台只使用 0/1 启停，故修正语义不影响既有页面。
     */
    public function status()
    {
        $ids = input('ids');
        if (empty($ids)) {
            return $this->error('请选择要操作的数据');
        }
        !is_array($ids) && $ids = explode(',', (string)$ids);
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn ($id) => $id > 0)));
        if (empty($ids)) {
            return $this->error('请选择要操作的数据');
        }
        $status = input('status', 0, 'intval');
        if (!in_array($status, [
            AuthorStatus::ONLINE, AuthorStatus::DISABLED, AuthorStatus::PENDING,
            AuthorStatus::REJECTED, AuthorStatus::DELETED,
        ], true)) {
            return $this->error('状态参数错误');
        }
        $titles = [
            AuthorStatus::ONLINE   => '启用',
            AuthorStatus::DISABLED => '禁用',
            AuthorStatus::PENDING  => '重置为待审核',
            AuthorStatus::REJECTED => '审核未通过',
            AuthorStatus::DELETED  => '删除',
        ];
        $title = $titles[$status];

        $shopid = (int)$this->shopid;
        $owned  = $this->AuthorModel->where('id', 'in', $ids)->where('shopid', $shopid)->column('id');
        if (count($owned) !== count($ids)) {
            return $this->error('包含无权操作的数据');
        }

        $res = $this->AuthorModel->where('id', 'in', $ids)->where('shopid', $shopid)->update(['status' => $status]);
        if ($res !== false) {
            if ($status === AuthorStatus::DELETED) {
                AuthorEventDispatcher::deleted($owned, $shopid);
            } else {
                AuthorEventDispatcher::changed($owned, $shopid, $status);
            }
            return $this->success($title . '成功');
        }

        return $this->error($title . '失败');
    }

    /**
     * 真实删除
     * 
     * 根据传入的ID数组删除对应的作者记录
     * @access public
     * @param mixed $ids 要删除的作者ID，支持数组或逗号分隔的字符串
     * @return json 返回删除操作的结果信息
     */
    public function del()
    {
        $ids = input('ids');
        !is_array($ids) && $ids = explode(',', (string)$ids);
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn ($id) => $id > 0)));
        if (empty($ids)) {
            return $this->error('请选择要操作的数据');
        }
        $shopid = (int)$this->shopid;
        $owned  = $this->AuthorModel->where('id', 'in', $ids)->where('shopid', $shopid)->column('id');
        if (empty($owned)) {
            return $this->error('删除失败');
        }
        $res = $this->AuthorModel->where('id', 'in', $owned)->where('shopid', $shopid)->delete();
        if ($res) {
            AuthorEventDispatcher::deleted(array_map('intval', $owned), $shopid);
            return $this->success('删除成功');
        }

        return $this->error('删除失败');
    }

    /**
     * 检查角色用户绑定状态：一个用户只能有一份角色档案
     *
     * 多个角色类型通过 author_group_relation 绑定在同一份档案上，
     * 因此这里只拦截重复建档，不再限制类型数量。
     */
    public function checkBind()
    {
        $id = intval(input('id'));
        $uid = intval(input('uid'));

        $res = $this->AuthorModel->getDataByMap([
            ['shopid', '=', 0],
            ['uid', '=', $uid]
        ]);
        if ($res && $res['id'] != $id) {
            return $this->error('该用户已存在角色档案，请在该档案上添加角色类型');
        } else {
            return $this->success('验证成功，允许绑定角色');
        }
    }

    /**
     * 状态审核
     */
    public function verify()
    {
        $id = input('id', 0, 'intval');
        if (request()->isPost()) {
            $status = input('status', -1, 'intval');
            $reason = input('reason', '', 'text');
            $res = $this->AuthorModel->where('id', $id)->update([
                'status' => $status,
                'reason' => $reason
            ]);

            if ($res) {
                return $this->success('操作成功');
            } else {
                return $this->error('操作失败');
            }
        }
    }

    /**
     * 角色分组
     */
    public function group()
    {
        $rows = input('rows', 20, 'intval');
        $order_field = input('order_field', 'id', 'text');
        $order_type = input('order_type', 'desc', 'text');
        // 定义允许排序的字段白名单
        $allowed_fields = ['id', 'create_time', 'update_time'];
        $allowed_types = ['asc', 'desc'];
        // 白名单验证
        $order_field = in_array($order_field, $allowed_fields) ? $order_field : 'create_time';
        $order_type = in_array($order_type, $allowed_types) ? $order_type : 'desc';
        //拼接排序字段
        $order = OrderParser::sql('author_group', $order_field, $order_type);
        //读取数据
        $map = [];
        $map[] = ['status', '>', -1];
        // 名称模糊搜索：类型页搜索框一直有，但此前只把 keyword 传给前端没落到查询条件
        $keyword = input('keyword', '', 'text');
        if ($keyword !== '') {
            $map[] = ['title', 'like', '%' . $keyword . '%'];
        }
        $list = $this->AuthorGroupModel->getListByPage($map, $order, '*', $rows);
        $list = $list->toArray();

        // 引用角色用户数：与角色用户列表的类型筛选（applyGroupScope）同源，只认关联表，
        // 保证「点数字进去看到的条数」与数字一致；已删除档案（status = -3）不计。
        // 仅类型管理页（with_count=1）需要，下拉数据源（rows=100 的调用方）不带，避免无谓聚合。
        $withCount = input('with_count', 0, 'intval');
        $groupIds = array_map('intval', array_column($list['data'], 'id'));
        if ($withCount && $groupIds) {
            $relTable = (new AuthorGroupRelationModel())->getTable();
            $authorTable = $this->AuthorModel->getTable();
            // group_id 已 intval，直接内联，走 group_id + author_id 索引
            $inGroup = '(' . implode(',', $groupIds) . ')';
            $countSql = 'SELECT r.group_id AS group_id, COUNT(DISTINCT r.author_id) AS total FROM '
                . $relTable . ' r INNER JOIN ' . $authorTable . ' a ON a.id = r.author_id'
                . ' WHERE a.status > -3 AND r.group_id IN ' . $inGroup
                . ' GROUP BY r.group_id';
            $counts = [];
            foreach (Db::query($countSql) as $row) {
                $counts[(int)$row['group_id']] = (int)$row['total'];
            }
            foreach ($list['data'] as &$item) {
                $item['author_count'] = $counts[(int)$item['id']] ?? 0;
            }
            unset($item);
        }

        // json response
        return $this->success('success', $list);
    }

    /**
     * 编辑分组
     */
    public function groupEdit()
    {
        $id = input('id', 0, 'intval');
        if (request()->isPost()) {
            $data = input();
            if (!empty($id)) {
                $res = $this->AuthorGroupModel->edit($data);
            } else {
                if ($this->AuthorGroupModel->where('title', '=', $data['title'])->count() > 0) {
                    return $this->error('已经有同名分组，请使用其他分组名称！');
                }
                $res = $this->AuthorGroupModel->edit($data);
            }
            if ($res) {
                return $this->success(empty($id) ? '新增分组成功' : '编辑分组成功', $res, cookie('__forward__'));
            } else {
                return $this->error(empty($id) ? '新增分组失败' : '编辑分组失败');
            }
        }
    }

    /**
     * 设置分组状态
     */
    public function groupStatus()
    {
        $ids = input('ids');
        if (empty($ids)) {
            return $this->error('请选择要操作的数据');
        }
        !is_array($ids) && $ids = explode(',', $ids);

        $status = input('status', 0, 'intval');

        $rs = $this->AuthorGroupModel->where('id', 'in', $ids)->update(['status' => $status]);
        if ($rs) {
            return $this->success('设置成功', '', url('group'));
        } else {
            return $this->error('设置失败');
        }
    }
}
