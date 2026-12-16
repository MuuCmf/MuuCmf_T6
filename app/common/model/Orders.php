<?php

namespace app\common\model;

class Orders extends Base
{
    //自动写入创建和更新的时间戳字段
    protected $autoWriteTimestamp = true;

    /**
     * 新增/更新订单：卡项订单强制归属 svip
     *
     * 卡项（vipcard）订单可能在任意应用模块内产生：用户在各应用的商品页开会员，
     * 或运营在各应用后台代客开单。若沿用「当前应用」写 app，同一类订单会散落在
     * 各应用的订单列表里（各应用列表都是按 app = 当前应用 过滤），退款、补发、
     * 统计口径全不一致。统一写 svip，由 SVIP 订单页集中管理。
     *
     * @param array $data
     * @return int|string|false
     */
    public function edit($data)
    {
        if (isset($data['order_info_type']) && (string)$data['order_info_type'] === 'vipcard') {
            $data['app'] = 'svip';
        }

        return parent::edit($data);
    }

    /**
     * Gets the data by order no.
     *
     * @param      <type>  $order_no  The order no
     *
     * @return     <type>  The data by order no.
     */
    public function getDataByOrderNo($order_no, $field = '*')
    {
        $map[] = ['order_no', '=', $order_no];
        $data = $this->where($map)->field($field)->find();
        if ($data) {
            $data = $data->toArray();
            return $data;
        }

        return null;
    }

    /**
     * 判断是否已购买并在有效期内
     * @param  [type]  $id   [description]
     * @param  [type]  $uid  [description]
     * @param  [type]  $type [description]
     * @param  integer $paid [description]
     * @return [type]        [description]
     */
    public function yesSale($shopid, $app, $uid, $id, $type)
    {
        // 已取消(0)/已删除(-1) 的订单不再视为「已购买」：后台取消、关闭或用户取消后
        // 必须同步失效学习/观看权益，避免「已付款 + 已取消 + 仍可学习」的状态不一致。
        // status 1-5 为订单有效态（待付款/待发货/待收货/待评价/已完成）。
        $where = 'shopid = :shopid AND app = :app AND order_info_id = :id AND order_info_type = :type AND paid = 1 AND uid = :uid AND status IN (1,2,3,4,5) AND (end_time > :time OR end_time = 0)';

        //判断内容是否购买
        $res = $this->whereRaw(
            $where,
            ['shopid' => intval($shopid), 'app' => $app, 'id' => intval($id), 'type' => $type, 'uid' => intval($uid), 'time' => intval(time())]
        )->findOrEmpty();

        if (!$res->isEmpty()) {
            return $res;
        }

        return false;
    }

    /**
     * 统计订单销售金额数据
     */
    public function total($shopid = 'all', $app = '', $order_info_type = '')
    {
        //累计收入
        if ($shopid != 'all') {
            $total_all_map[] = ['shopid', '=', $shopid];
        }
        $total_all_map[] = ['pay_channel', 'not in', ['score', 'password']];
        //已支付
        $total_all_map[] = ['paid', '=', 1];
        //关联应用
        if(!empty($app)){
            $total_all_map[] = ['app', '=', $app];
        }
        if(!empty($order_info_type)){
            $total_all_map[] = ['order_info_type', '=', $order_info_type];
        }
        $total_all_sum = $this->where($total_all_map)->sum('paid_fee');
        $total_all_sum = sprintf("%.2f", $total_all_sum / 100);

        //本月收入
        $total_month_map = [
            ['pay_channel', 'not in', ['score', 'password']],
            ['paid', '=', 1],
            ['paid_time', 'between', [monthTime()[0], monthTime()[1]]],
        ];
        if(!empty($app)){
            $total_month_map[] = ['app', '=', $app];
        }
        if(!empty($order_info_type)){
            $total_month_map[] = ['order_info_type', '=', $order_info_type];
        }
        if ($shopid != 'all') {
            $total_month_map[] = ['shopid', '=', $shopid];
        }
        $total_month_sum = $this->where($total_month_map)->sum('paid_fee');
        $total_month_sum = sprintf("%.2f", $total_month_sum / 100);

        //本周收入
        $total_week_map = [
            ['pay_channel', 'not in', ['score', 'password']],
            ['paid', '=', 1],
            ['paid_time', 'between', [weekTime()[0], weekTime()[1]]],
        ];
        if ($shopid != 'all') {
            $total_week_map[] = ['shopid', '=', $shopid];
        }
        if(!empty($app)){
            $total_week_map[] = ['app', '=', $app];
        }
        if(!empty($order_info_type)){
            $total_week_map[] = ['order_info_type', '=', $order_info_type];
        }
        $total_week_sum = $this->where($total_week_map)->sum('paid_fee');
        $total_week_sum = sprintf("%.2f", $total_week_sum / 100);

        //本日收入
        $total_today_map = [
            ['pay_channel', 'not in', ['score', 'password']],
            ['paid', '=', 1],
            ['paid_time', 'between', [dayTime()[0], dayTime()[1]]],
        ];
        if ($shopid != 'all') {
            $total_today_map[] = ['shopid', '=', $shopid];
        }
        if(!empty($app)){
            $total_today_map[] = ['app', '=', $app];
        }
        if(!empty($order_info_type)){
            $total_today_map[] = ['order_info_type', '=', $order_info_type];
        }
        $total_today_sum = $this->where($total_today_map)->sum('paid_fee');
        $total_today_sum = sprintf("%.2f", $total_today_sum / 100);

        return [
            'all_sum' => $total_all_sum,
            'month_sum' => $total_month_sum,
            'week_sum' => $total_week_sum,
            'day_sum' => $total_today_sum
        ];
    }

    /**
     * 统计VIP订单销售金额数据
     */
    public function vipTotal($shopid = 'all')
    {
        //累计收入
        if ($shopid != 'all') {
            $total_all_map[] = ['shopid', '=', $shopid];
        }
        $total_all_map[] = ['pay_channel', 'not in', ['score', 'password']];
        //已支付
        $total_all_map[] = ['paid', '=', 1];
        //关联应用
        $total_all_map[] = ['order_info_type', '=', 'vipcard'];
        $total_all_sum = $this->where($total_all_map)->sum('paid_fee');
        $total_all_sum = sprintf("%.2f", $total_all_sum / 100);

        //本月收入
        $total_month_map = [
            ['order_info_type', '=', 'vipcard'],
            ['pay_channel', 'not in', ['score', 'password']],
            ['paid', '=', 1],
            ['paid_time', 'between', [monthTime()[0], monthTime()[1]]],
        ];
        if ($shopid != 'all') {
            $total_month_map[] = ['shopid', '=', $shopid];
        }
        $total_month_sum = $this->where($total_month_map)->sum('paid_fee');
        $total_month_sum = sprintf("%.2f", $total_month_sum / 100);

        //本周收入
        $total_week_map = [
            ['order_info_type', '=', 'vipcard'],
            ['pay_channel', 'not in', ['score', 'password']],
            ['paid', '=', 1],
            ['paid_time', 'between', [weekTime()[0], weekTime()[1]]],
        ];
        if ($shopid != 'all') {
            $total_week_map[] = ['shopid', '=', $shopid];
        }
        $total_week_sum = $this->where($total_week_map)->sum('paid_fee');
        $total_week_sum = sprintf("%.2f", $total_week_sum / 100);

        //本日收入
        $total_today_map = [
            ['order_info_type', '=', 'vipcard'],
            ['pay_channel', 'not in', ['score', 'password']],
            ['paid', '=', 1],
            ['paid_time', 'between', [dayTime()[0], dayTime()[1]]],
        ];
        if ($shopid != 'all') {
            $total_today_map[] = ['shopid', '=', $shopid];
        }
        $total_today_sum = $this->where($total_today_map)->sum('paid_fee');
        $total_today_sum = sprintf("%.2f", $total_today_sum / 100);

        return [
            'all_sum' => $total_all_sum,
            'month_sum' => $total_month_sum,
            'week_sum' => $total_week_sum,
            'day_sum' => $total_today_sum
        ];
    }

    /**
     * 获取今天订单数量
     */
    public function getTodayOrdersCount($shopid = 0, $app = '', $order_info_type = '')
    {
        $today_time = dayTime();
        $map = [
            ['shopid', '=', $shopid],
            ['paid', '=', 1],
            ['paid_time', 'between', [$today_time[0], $today_time[1]]]
        ];
        if (!empty($app)) {
            $map[] = ['app', '=', $app];
        }
        if (!empty($order_info_type)) {
            $map[] = ['order_info_type', '=', $order_info_type];
        }
        
        $count = $this->where($map)->count();
        return $count;
    }

    /**
     * 获取今天总收入
     */
    public function getTodayPaidFeeSum($shopid = 0, $app = '', $order_info_type = '')
    {
        $today_time = dayTime();
        $map = [
            ['shopid', '=', $shopid],
            ['paid', '=', 1],
            ['pay_channel', 'not in', ['score', 'password']],
            ['paid_time', 'between', [$today_time[0], $today_time[1]]]
        ];
        if (!empty($app)) {
            $map[] = ['app', '=', $app];
        }
        if (!empty($order_info_type)) {
            $map[] = ['order_info_type', '=', $order_info_type];
        }
        $data = $this->where($map)->sum('paid_fee');
        $data = sprintf("%.2f", $data / 100);

        return $data;
    }

    /**
     * 获取本周订单总收入
     */
    public function getWeekPaidFeeSum($shopid = 0, $app = '', $order_info_type = '')
    {
        list($start, $end) = weekTime();
        $map = [];
        $map[] = ['paid_time', 'between', [$start, $end]];
        $map[] = ['paid', '=', 1];
        $map[] = ['shopid', '=', $shopid];
        $map[] = ['pay_channel', 'not in', ['score', 'password']];
        if (!empty($app)) {
            $map[] = ['app', '=', $app];
        }
        if (!empty($order_info_type)) {
            $map[] = ['order_info_type', '=', $order_info_type];
        }
        $data = $this->where($map)->sum('paid_fee');
        $data = sprintf("%.2f", $data / 100);

        return $data;
    }

    /**
     * 获取本月订单总收入
     */
    public function getMonthPaidFeeSum($shopid = 0, $app = '', $order_info_type = '')
    {
        list($start, $end) = monthTime();
        $map = [];
        $map[] = ['paid_time', 'between', [$start, $end]];
        $map[] = ['paid', '=', 1];
        $map[] = ['shopid', '=', $shopid];
        $map[] = ['pay_channel', 'not in', ['score', 'password']];
        if (!empty($app)) {
            $map[] = ['app', '=', $app];
        }
        if (!empty($order_info_type)) {
            $map[] = ['order_info_type', '=', $order_info_type];
        }
        $data = $this->where($map)->sum('paid_fee');
        $data = sprintf("%.2f", $data / 100);
        return $data;
    }

    /**
     * 获取总订单数量
     */
    public function getAllOrdersCount($shopid = 0, $app = '', $order_info_type = '')
    {
        $where = [
            ['shopid', '=', $shopid],
            ['paid', '=', 1],
        ];
        if (!empty($app)) {
            $where[] = ['app', '=', $app];
        }
        if (!empty($order_info_type)) {
            $where[] = ['order_info_type', '=', $order_info_type];
        }
        $count = $this->where($where)->count();
        return $count;
    }

    /**
     * 获取总订单总收入
     */
    public function getAllPaidFeeSum($shopid = 0, $app = '', $order_info_type = '')
    {
        $where = [
            ['shopid', '=', $shopid],
            ['paid', '=', 1],
            ['pay_channel', 'not in', ['score', 'password']]
        ];
        if (!empty($app)) {
            $where[] = ['app', '=', $app];
        }
        if (!empty($order_info_type)) {
            $where[] = ['order_info_type', '=', $order_info_type];
        }
        $data = $this->where($where)->sum('paid_fee');
        $data = sprintf("%.2f", $data / 100);
        return $data;
    }

    /**
     * 图表统计的公共条件
     */
    private function totalMap($shopid, $app, $order_info_type)
    {
        $map = [];
        $map[] = ['paid', '=', 1];
        $map[] = ['shopid', '=', $shopid];
        if (!empty($app)) {
            $map[] = ['app', '=', $app];
        }
        if (!empty($order_info_type)) {
            $map[] = ['order_info_type', '=', $order_info_type];
        }

        return $map;
    }

    /**
     * 按时间槽聚合已支付订单量：一条 GROUP BY 取代逐槽 count()
     *
     * 原实现按小时/天/月逐个 count()，控制台首屏累计要发 74 次 COUNT 查询；
     * 这里改为一次聚合，槽位表达式由调用方给出，结果别名固定为 slot。
     *
     * @param array  $map       基础条件
     * @param string $slot_expr 槽位表达式，取值为从 0 开始的下标
     * @param int    $from      区间起（含）
     * @param int    $to        区间止（不含）
     * @return array 下标 => 数量
     */
    private function countBySlot(array $map, $slot_expr, $from, $to)
    {
        if ($to <= $from) {
            return [];
        }
        $rows = $this->where($map)
            ->whereRaw('paid_time >= :slot_from AND paid_time < :slot_to', [
                'slot_from' => intval($from),
                'slot_to' => intval($to),
            ])
            ->fieldRaw($slot_expr . ' AS slot')
            ->fieldRaw('COUNT(*) AS c')
            ->group('slot')
            ->select();

        $result = [];
        foreach ($rows as $row) {
            $row = is_object($row) && method_exists($row, 'toArray') ? $row->toArray() : (array)$row;
            $result[intval($row['slot'] ?? 0)] = intval($row['c'] ?? 0);
        }

        return $result;
    }

    /**
     * chart需要的今日24小时订单数据量结构
     */
    public function todayTotalJson($shopid = 0, $app = '', $order_info_type = '')
    {
        //今日订单数量（一条聚合查询出 24 个时段）
        list($start, $end) = dayTime();
        $start = intval($start);
        $counts = $this->countBySlot(
            $this->totalMap($shopid, $app, $order_info_type),
            'FLOOR((paid_time - ' . $start . ') / 3600)',
            $start,
            intval($end) + 1
        );

        $today_total = ['time' => [], 'count' => []];
        for ($i = 0; $i < 24; $i++) {
            $today_total['time'][$i] = ($i) . ':00-' . ($i + 1) . ':00';
            $today_total['count'][$i] = $counts[$i] ?? 0;
        }
        $today_total = json_encode($today_total); //今日24小时数据

        return $today_total;
    }

    /**
     * chart需要的本周每日订单数据量结构
     */
    public function weekTotalJson($shopid = 0, $app = '', $order_info_type = '')
    {
        //本周（一条聚合查询出 7 天）
        $start = intval(strtotime("this week monday"));
        $counts = $this->countBySlot(
            $this->totalMap($shopid, $app, $order_info_type),
            'FLOOR((paid_time - ' . $start . ') / 86400)',
            $start,
            $start + 7 * 86400
        );

        $week_total = ['time' => [], 'count' => []];
        for ($i = 0; $i < 7; $i++) {
            $week_total['time'][$i] = '周' . ($i + 1);
            $week_total['count'][$i] = $counts[$i] ?? 0;
        }
        $week_total = json_encode($week_total); //本周每日数据

        return $week_total;
    }

    /**
     * chart需要的本月每日订单数据量结构
     */
    public function monthTotalJson($shopid = 0, $app = '', $order_info_type = '')
    {
        //本月（一条聚合查询出当月天数；monthTime 返回的是本月 1 日与最后一日 0 点）
        list($start, $end) = monthTime();
        $start = intval($start);
        $days = max(1, intval(round(($end + 1 - $start) / 86400)));
        $counts = $this->countBySlot(
            $this->totalMap($shopid, $app, $order_info_type),
            'FLOOR((paid_time - ' . $start . ') / 86400)',
            $start,
            $start + $days * 86400
        );

        $month_total = ['time' => [], 'count' => []];
        for ($i = 0; $i < $days; $i++) {
            $month_total['time'][$i] = ($i + 1) . '日';
            $month_total['count'][$i] = $counts[$i] ?? 0;
        }
        $month_total = json_encode($month_total); //本月每日数据

        return $month_total;
    }

    /**
     * chart需要的本年每月订单数据量结构
     */
    public function yearTotalJson($shopid = 0, $app = '', $order_info_type = '')
    {
        //本年（一条聚合查询出 12 个月）
        $year = intval(date('Y'));
        $start = intval(strtotime($year . '-01-01'));
        $to = intval(strtotime(($year + 1) . '-01-01'));
        $counts = $this->countBySlot(
            $this->totalMap($shopid, $app, $order_info_type),
            'MONTH(FROM_UNIXTIME(paid_time)) - 1',
            $start,
            $to
        );

        $year_total = ['time' => [], 'count' => []];
        for ($i = 0; $i < 12; $i++) {
            $year_total['time'][$i] = ($i + 1) . '月';
            $year_total['count'][$i] = $counts[$i] ?? 0;
        }
        $year_total = json_encode($year_total); //本年每月数据

        return $year_total;
    }
}
