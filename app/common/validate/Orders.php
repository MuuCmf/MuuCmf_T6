<?php
namespace app\common\validate;

use think\Validate;

/**
 * 订单验证器（通用下单入口 app\api\controller\Orders::create 使用）
 *
 * 说明：
 * - uid 由服务端 get_uid() 注入、shopid 由各应用自行决定，均不在此校验；
 * - app 采用格式约束（alphaDash）而非固定白名单：该入口被多个应用
 *   （classroom / live / exam / material / activity 等）共用，服务类是否存在
 *   由入口的 class_exists("app\\{$app}\\service\\Orders") 兜底；
 *   格式约束用于阻止空格、斜杠、点等字符，避免被 preg_replace 静默清洗后跨应用下单。
 */
class Orders extends Validate
{
    protected $rule = [
        'app'  =>  'require|alphaDash|max:30',
        'order_info_id'  =>  'require|egt:1',
        'order_info_type'  =>  'require|alphaDash|max:30',
        'channel'  =>  'require',
    ];

    protected $message  =   [
        'app.require' =>  '缺少应用标识参数',
        'app.alphaDash' =>  '应用标识不合法（仅允许字母、数字、下划线）',
        'app.max' =>  '应用标识过长',
        'order_info_id.require' => '缺少order_info_id参数',
        'order_info_id.egt' => '缺少order_info_id参数',
        'order_info_type.require' => '缺少order_info_type参数',
        'order_info_type.alphaDash' => '订单类型不合法',
        'order_info_type.max' => '订单类型过长',
        'channel.require' => '缺少来源渠道参数',
    ];

    protected $scene = [
        'edit'   =>  ['app','order_info_id','order_info_type','channel'],
    ];
}
