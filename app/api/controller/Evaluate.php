<?php

namespace app\api\controller;

use app\common\controller\Api;
use app\common\service\evaluate\EvaluateGuardRegistry;
use app\common\model\Evaluate as EvaluateModel;
use app\common\logic\Evaluate as EvaluateLogic;
use app\common\model\Orders as OrdersModel;
use \app\common\logic\Orders as OrdersLogic;

class Evaluate extends Api
{
    protected $EvaluateModel;
    protected $EvaluateLogic;
    protected $OrdersModel;
    protected $OrdersLogic;
    protected $middleware = [
        'app\\common\\middleware\\CheckAuth' => ['except' => ['lists', 'statistical']]
    ];
    function __construct()
    {
        parent::__construct();
        $this->EvaluateLogic = new EvaluateLogic();
        $this->EvaluateModel = new EvaluateModel();
        $this->OrdersModel = new OrdersModel();
        $this->OrdersLogic = new OrdersLogic();
    }

    public function statistical()
    {
        $shopid = $this->shopid;
        $app = input('app', '', 'text');
        $type = input('type', '', 'text');
        $type_id = intval(input('type_id', 0, 'intval'));
        $res = $this->EvaluateModel->getStatistical($shopid, $app, $type, $type_id);

        return $this->success('SUCCESS', $res);
    }

    public function lists()
    {
        $params = request()->param();
        if (empty($params['app']) || empty($params['type']) || empty($params['type_id'])) {
            return $this->error('缺少参数');
        }
        $lists = $this->EvaluateModel->getListByPageCustom($params);
        foreach ($lists as &$item) {
            $item = $this->EvaluateLogic->formatData($item);
        }
        unset($item);

        return $this->success('SUCCESS', $lists);
    }

    /**
     * 题交和修改评价
     */
    public function edit()
    {
        $order_no = input('order_no');
        $content = input('content', '', 'text');
        $images = input('images', '', 'text');
        $value = input('value');
        $uid = get_uid();
        $id = 0;
        if (empty($content)) {
            return $this->error('评价内容不能为空');
        }
        //获取订单数据
        $order_data = $this->OrdersModel->getDataByOrderNo($order_no);
        if (!$order_data) {
            return $this->error('订单不存在');
        }
        // 订单归属校验：仅允许订单本人评价，防止越权刷评价
        if ($order_data['uid'] != $uid) {
            return $this->error('非法操作，无法评价该订单');
        }
        // 店铺归属校验：避免把其它店铺的订单拿到当前店铺下评价（评价按 shopid 落库）
        if (intval($order_data['shopid'] ?? 0) !== intval($this->shopid)) {
            return $this->error('订单不存在');
        }
        // 评价准入按应用约定校验（app\{app}\service\EvaluateGuard）：
        // 评价会把订单直接置为已完成，因此任何模块未接入时都由通用规则兜底，不会跳过校验
        $guard = EvaluateGuardRegistry::resolve((string)($order_data['app'] ?? ''));
        try {
            $guard->validate($order_data);
        } catch (\Exception $e) {
            return $this->error($e->getMessage());
        }
        // 评价对象以订单数据为准（服务端取值），防止攻击者指定任意 type/type_id 刷评价
        $type = $order_data['order_info_type'];
        $type_id = intval($order_data['order_info_id']);
        // 评分范围限制 0.5-5，保留 0.5 分精度（与前端星级组件一致）
        $value = round(floatval($value) * 2) / 2;
        $value = min(5, max(0.5, $value));
        //检测是否已评论
        $evaluate_map = [];
        $evaluate_map[] = ['uid', '=', $uid];
        $evaluate_map[] = ['order_no', '=', $order_no];
        $evaluate_map[] = ['shopid', '=', $this->shopid];
        $is_have = $this->EvaluateModel->getDataByMap($evaluate_map);
        if ($is_have) {
            try {
                $guard->validateSubmit($order_data, $is_have);
            } catch (\Exception $e) {
                return $this->error($e->getMessage());
            }
            if (intval($is_have['status'] ?? 0) === 1) {
                if ($is_have['create_time'] != $is_have['update_time']) {
                    return $this->error('您已经评价过了');
                }
                $id = $is_have['id'];
            }
        }
        //处理评价图片
        $images = empty($images) ? [] : explode(',', $images);

        //提交
        $data = [
            'id' => $id,
            'shopid' => $this->shopid,
            'app' => $order_data['app'],
            'uid' => $uid,
            'type' => $type,
            'type_id' => $type_id,
            'order_no' => $order_no,
            'content' => html_entity_decode($content),
            'images' => json_encode($images),
            'value' => $value,
            'status' => 1
        ];
        $res = $this->EvaluateModel->edit($data);
        if ($res) {
            // 更改订单评价状态（各模块可能追加/撤销字段，如部分核销订单不置为已完成）
            $order_edit_data = array_merge(['id' => $order_data['id']], $guard->orderUpdate($order_data));
            $this->OrdersModel->edit($order_edit_data);
            return $this->success('提交成功', $res, 'refresh');
        }
        return $this->error('提交失败，请稍后再试');
    }

    public function detail()
    {
        $uid = request()->uid;
        $order_no = input('get.order_no');
        //获取评价数据
        $map = [
            ['shopid', '=', $this->shopid],
            ['order_no', '=', $order_no],
            ['uid', '=', $uid]
        ];
        $result = $this->EvaluateModel->getDataByMap($map);
        $result = $this->EvaluateLogic->formatData($result);
        return $this->success('SUCCESS', $result);
    }
}
