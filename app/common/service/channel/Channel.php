<?php

namespace app\common\service\channel;

use app\common\model\WechatConfig;
use app\common\model\WechatMpConfig;
use app\common\model\WechatWorkConfig;
use app\common\model\DouyinMpConfig;
use think\Exception;

class Channel
{
    /**
     * 获取渠道配置信息
     * @return WechatMpConfig|WechatConfig|array
     */
    public function config(string $channel, $shopid = 0)
    {
        switch ($channel) {
            //微信公众号
            case 'h5':
                $data = (new WechatConfig())->getWechatConfigByShopId($shopid);
                if (empty($data)) {
                    throw  new Exception('微信公众号配置文件不存在');
                }
                break;
            case 'weixin_h5':
                $data = (new WechatConfig())->getWechatConfigByShopId($shopid);
                if (empty($data)) {
                    throw  new Exception('微信公众号配置文件不存在');
                }
                break;
            case 'pc':
                $data = (new WechatConfig())->getWechatConfigByShopId($shopid);
                if (empty($data)) {
                    throw  new Exception('微信公众号配置文件不存在');
                }
                break;
            //微信小程序
            case 'weixin_mp':
                //获取配置信息
                $map = [
                    ['shopid', '=', $shopid],
                ];
                $data = (new WechatMpConfig())->where($map)->find();
                if (empty($data)) {
                    throw  new Exception('微信小程序配置信息不存在');
                }
                break;
            //企业微信
            case 'weixin_work':
                //获取配置信息
                $data = (new WechatWorkConfig())->getConfigByShopId($shopid);
                if (empty($data)) {
                    throw  new Exception('企业微信配置信息不存在');
                }
                break;
            case 'douyin_mp':
                //获取配置信息
                $map = [
                    ['shopid', '=', $shopid],
                ];
                $data = (new DouyinMpConfig())->where($map)->find();
                if (empty($data)) {
                    throw  new Exception('抖音小程序配置信息不存在');
                }
                break;
            // APP 支付（安卓/iOS/鸿蒙）：必须使用开放平台移动应用 appid；
            // 公众号 appid 不能用于微信 APP 支付，缺失时直接报配置错误。
            case 'app_android':
            case 'app_ios':
            case 'app_harmony':
                $data = (new WechatConfig())->getWechatConfigByShopId($shopid);
                if (empty($data)) {
                    throw  new Exception('微信公众号配置文件不存在，请先配置公众号信息');
                }
                $appAppid = trim((string)config('extend.WX_APP_APPID', ''));
                if ($appAppid === '') {
                    throw new Exception('APP支付未配置微信开放平台移动应用AppID，请先在支付配置中填写');
                }
                $data['appid'] = $appAppid;
                break;

            default:
                $data = [];
        }

        return $data;
    }
}
