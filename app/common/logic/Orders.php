<?php

namespace app\common\logic;

use app\common\logic\Channel;
use app\common\model\Evaluate as EvaluateModel;
use app\common\service\Discount as DiscountFacade;
use app\common\service\logistics\Support\ShipperCatalog;

class Orders extends Base
{
    public $shipper = ShipperCatalog::MAP;

    /**
     * 订单通用状态
     * @var array
     */
    public $_status = [
        1 => '待付款',
        2 => '待发货',
        3 => '待收货',
        4 => '待评价', //确认收货
        5 => '已完成', //已完成评价
        0 => '已取消',
        -1 => '已删除'
    ];

    /**
     * 支付状态
     * @var string[]
     */
    protected $_paid = [
        0 => '未支付',
        1 => '已支付'
    ];

    /**
     * 退款状态
     * @var string[]
     */
    public $_refund = [
        -1 => '拒绝退款',
        0 => '未申请退款',
        1 => '退款申请中',
        2 => '退货中',
        3 => '已退货',
        4 => '退款完成',
        //5 => '已完成',
    ];

    /**
     * 支付渠道
     * @var [type]
     */
    public $_pay_channel = [
        'weixin' => '微信',
        'alipay' => '支付宝',
        'douyin' => '抖音',
        'baidu'  => '百度',
        'offline' => '线下支付',
        'balance' => '余额支付',
        'score' => '积分',
        'convert' => '兑换码',
        'password' => '密码',
        'gender_free' => '性别价免费',
        'admin' => '后台手动设置',
        '' => '未知'
    ];

    /**
     * 格式化数据
     */
    public function formatData($data)
    {
        if (empty($data)) {
            return $data;
        }
        // 统一将模型对象转为数组，确保后续清洗与字段补齐基于数组进行
        if (is_object($data) && method_exists($data, 'toArray')) {
            $data = $data->toArray();
        }
        if (($data['app'] ?? '') == 'vip' || ($data['order_info_type'] ?? '') == 'vipcard') {
            $order_namespace = "app\\common\\logic\\Orders";
            if (class_exists($order_namespace)) {
                $appOrdersLogic = new $order_namespace;
                $data = $appOrdersLogic->vipFormatData($data);
            }
        }else{
            // 应用名白名单校验，防止实例化任意类
            $app_name = isset($data['app']) ? (string)$data['app'] : '';
            if (preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $app_name)) {
                $order_namespace = "app\\{$app_name}\\logic\\Orders";
                if (class_exists($order_namespace)) {
                    $appOrdersLogic = new $order_namespace;
                    $data = $appOrdersLogic->formatData($data);
                }
            }
        }

        // 统一补齐商品字段，避免应用未提供对应字段时模板读取报错
        if (isset($data['products'])) {
            $products = $data['products'];
            if (is_string($products)) {
                $products = json_decode($products, true);
            }
            if (is_array($products)) {
                // 补齐封面缩略图
                if (!isset($products['cover_100'])) {
                    $cover = isset($products['cover']) ? $products['cover'] : '';
                    $products['cover_100'] = get_thumb_image($cover, 100, 100);
                    $products['cover_200'] = get_thumb_image($cover, 200, 200);
                    $products['cover_300'] = get_thumb_image($cover, 300, 300);
                    $products['cover_400'] = get_thumb_image($cover, 400, 400);
                    $products['cover_800'] = get_thumb_image($cover, 800, 800);
                }
                // 补齐模板会直接读取的字段
                $defaults = [
                    'title' => '',
                    'description' => '',
                    'quantity' => 0,
                    'sku' => '',
                    'express' => 0,
                ];
                foreach ($defaults as $key => $value) {
                    if (!isset($products[$key])) {
                        $products[$key] = $value;
                    }
                }
                $data['products'] = $products;
            }
        }

        // 优惠券快照兜底：历史/异常订单独立列 coupon_title/coupon_rule 缺失时，
        // 从 metadata.coupon_snapshot 回退（新订单独立列已完整写入；防御列加入前创建的老订单或异常数据）
        if ((empty($data['coupon_title']) || empty($data['coupon_rule'])) && !empty($data['metadata'])) {
            $metaArr = is_array($data['metadata']) ? $data['metadata'] : json_decode((string)$data['metadata'], true);
            if (is_array($metaArr)) {
                $snap = $metaArr['coupon_snapshot'] ?? [];
                if (empty($data['coupon_title']) && !empty($snap['coupon_title'])) {
                    $data['coupon_title'] = (string)$snap['coupon_title'];
                }
                if (empty($data['coupon_rule']) && !empty($snap['coupon_rule'])) {
                    $data['coupon_rule'] = (string)$snap['coupon_rule'];
                }
            }
        }

        return $this->cleanUtf8($data);
    }

    /**
     * 递归清洗非法 UTF-8 字节，避免订单数据 json_encode 时报 Malformed UTF-8 characters
     * @param mixed $value
     * @return mixed
     */
    protected function cleanUtf8($value)
    {
        if (is_array($value)) {
            foreach ($value as $k => $v) {
                $value[$k] = $this->cleanUtf8($v);
            }
            return $value;
        }
        if (is_object($value)) {
            $value = method_exists($value, 'toArray') ? $value->toArray() : (array) $value;
            return $this->cleanUtf8($value);
        }
        if (is_string($value)) {
            if (function_exists('iconv')) {
                $clean = iconv('UTF-8', 'UTF-8//IGNORE', $value);
                if ($clean !== false) {
                    return $clean;
                }
            }
            // iconv 不可用时的兜底：移除 ASCII 控制字符（无法处理多字节非法序列）
            return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);
        }
        return $value;
    }

    /**
     * 格式化VIP订单数据
     * 
     * 1. 转换对象为数组（如果输入是对象）
     * 2. 添加状态、退款状态、渠道等文字描述
     * 3. 格式化用户信息、价格和时间字段
     * 4. 处理商品信息（包括封面图、价格等）
     * 5. 检查评价状态并添加评价信息
     * 
     * @param array|object $data 原始订单数据
     * @return array 格式化后的订单数据
     */
    public function vipFormatData($data)
    {
        if (is_object($data)) {
            $data = $data->toArray();
        }
        //订单状态
        $data['status_str'] = $this->_status[$data['status']];
        //售后退款状态
        $data['refund_str'] = $this->_refund[$data['refund']];
        //来源渠道
        $data['channel_str'] = Channel::$_channel[$data['channel']];
        //支付渠道（未登记的渠道回落为「未知」，避免 PHP 8 未定义索引告警中断订单列表）
        $data['pay_channel_str'] = $this->_pay_channel[$data['pay_channel'] ?? ''] ?? '未知';
        //买家信息
        $data['user_info'] = query_user($data['uid'], ['nickname', 'avatar', 'mobile', 'email', 'create_time']);
        if (is_array($data['user_info'])) {
            //格式化用户注册时间
            $data['user_info'] = $this->setTimeAttr($data['user_info']);
        }
        //订单架构
        if(isset($data['price']) && $data['pay_channel'] != 'score' ){
            $data['price'] = sprintf("%.2f",$data['price']/100);
        }
        //实际支付金额
        if(isset($data['paid_fee']) && $data['pay_channel'] != 'score') {
            $data['paid_fee'] = sprintf("%.2f",$data['paid_fee']/100);
        }
        //支付状态
        $data['paid_str'] = $this->_paid[$data['paid']];
        //支付时间
        $data = $this->setTimeAttr($data);

        //商品信息
        $data['products'] = json_decode($data['products'], true);
        $data['products']['cover_100'] = get_thumb_image($data['products']['cover'], 100, 100);
        $data['products']['cover_200'] = get_thumb_image($data['products']['cover'], 200, 200);
        $data['products']['cover_300'] = get_thumb_image($data['products']['cover'], 300, 300);
        $data['products']['cover_400'] = get_thumb_image($data['products']['cover'], 400, 400);
        $data['products']['cover_800'] = get_thumb_image($data['products']['cover'], 800, 800);
        // 商品单价：非积分订单按「分→元」换算；积分订单（score）的单价单位是积分，保持原值（D-10 同款）
        if (($data['pay_channel'] ?? '') != 'score') {
            $data['products']['price'] = sprintf("%.2f", floatval($data['products']['price'] ?? 0) / 100);
        }
        if ($data['products']['type'] == 'vipcard') $data['products']['type_str'] = 'VIP卡';

        //是否已评价,已评价获取评价内容，未评价值为0
        if ($data['paid'] == 1) {
            $evaluate_map = [];
            $evaluate_map[] = ['uid', '=', $data['uid']];
            $evaluate_map[] = ['order_no', '=', $data['order_no']];
            $evaluate_map[] = ['shopid', '=', $data['shopid']];
            $evaluate = (new EvaluateModel)->getThisEvaluate($evaluate_map);
            if (!empty($evaluate)) {
                $data['evaluate'] = $evaluate;
            } else {
                $data['evaluate'] = 0;
            }
        } else {
            $data['evaluate'] = 0;
        }

        return $this->cleanUtf8($data);
    }

    /**
     * 导出数据格式化
     */
    public function exportParse($list, $header = array())
    {
        $keys = array_keys($header);
        $html = "\xEF\xBB\xBF";
        foreach ($header as $li) {
            $html .= $li . "\t ,";
        }
        $html .= "\n";
        // 无数据时也保留表头，避免用户下载到 0 字节文件无法判断是空数据还是导出失败
        if (empty($list)) {
            return $html;
        }

        $count = count($list);
        for ($offset = 0; $offset < $count; $offset += 5000) {
            // 不能覆盖 $list，否则第二页会从已截断的数据里继续切片导致丢行
            $pageList = array_slice($list, $offset, 5000);
            $size = (int)ceil(count($pageList) / 500);
            for ($i = 0; $i < $size; $i++) {
                $buffer = array_slice($pageList, $i * 500, 500);
                $column_data = array();
                foreach ($buffer as &$row) {
                    if (empty($row)) {
                        continue;
                    }
                    $paid = intval($row['paid'] ?? 0);
                    if ($paid === 1 && !empty($row['paid_time'])) {
                        $row['paid_time'] = date('Y-m-d H:i:s', intval($row['paid_time']));
                    } elseif ($paid === 1) {
                        $row['paid_time'] = '';
                    } else {
                        // 未支付订单不输出 1970-01-01
                        $row['paid_time'] = '';
                    }
                    $row['paid'] = $this->_paid[$paid] ?? '';
                    // 积分订单的 paid_fee 是积分数量，不能按人民币分除以 100
                    $isScoreOrder = (string)($row['pay_channel'] ?? '') === 'score'
                        || (string)($row['channel'] ?? '') === 'score';
                    if ($isScoreOrder) {
                        $row['paid_fee'] = intval($row['paid_fee'] ?? 0) . ' 积分';
                    } else {
                        $row['paid_fee'] = '￥' . sprintf("%.2f", intval($row['paid_fee'] ?? 0) / 100);
                    }
                    $row['create_time'] = !empty($row['create_time'])
                        ? date('Y-m-d H:i:s', intval($row['create_time']))
                        : '';
                    $row['products'] = is_array($row['products'] ?? null)
                        ? $row['products']
                        : (json_decode((string)($row['products'] ?? ''), true) ?: []);
                    $row['products_title'] = (string)($row['products']['title'] ?? '');
                    foreach ($keys as $key) {
                        $data[] = $this->escapeExportCell($row[$key] ?? '');
                    }
                    $column_data[] = implode("\t ,", $data) . "\t ,";
                    unset($data);
                }
                unset($row);
                $html .= implode("\n", $column_data) . "\n";
            }
        }

        return $html;
    }

    /**
     * 导出单元格防公式注入
     *
     * 以 = + - @ 或制表符/回车开头的值会被表格软件当作公式解析，
     * 统一前置单引号将其转义为纯文本。
     */
    protected function escapeExportCell($value)
    {
        if (!is_scalar($value)) {
            return $value;
        }
        $str = (string)$value;
        if ($str === '') {
            return $str;
        }
        if (in_array($str[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $str;
        }
        return $str;
    }

    /**
     * 解析限时折扣并按「取更低者、不叠加」返回成交单价
     *
     * 各模块在「会员折扣之后、计算 paid_fee 之前」调用：本方法以内容原价为基准解析限时折扣，
     * 由调用方与会员折扣价取更低者。business 模块缺失时安全降级为原价。
     *
     * @param int    $shopid   平台/店铺 ID
     * @param string $app      所属模块
     * @param int    $uid      用户 ID
     * @param int    $infoId   内容 ID
     * @param string $infoType 内容类型
     * @param int    $price    内容原价（分）
     * @param int    $quantity 购买数量（预留，单价解析不使用）
     * @return array ['price' => 成交单价(分), 'discount' => resolve 结果|null]
     */
    public function applyDiscount(int $shopid, string $app, int $uid, int $infoId, string $infoType, int $price, int $quantity = 1): array
    {
        $discount = DiscountFacade::resolve($shopid, $app, $uid, $infoId, $infoType, $price);
        if (empty($discount)) {
            return ['price' => $price, 'discount' => null];
        }

        $discountPrice = intval($discount['discount_price']);
        // 未产生实际优惠时视为未命中
        if ($discountPrice <= 0 || $discountPrice >= $price) {
            return ['price' => $price, 'discount' => null];
        }

        return ['price' => $discountPrice, 'discount' => $discount];
    }
}
