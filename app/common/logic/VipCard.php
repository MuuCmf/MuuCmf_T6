<?php

namespace app\common\logic;

use app\common\model\Module;

class VipCard extends Base
{
    /**
     * 整理表单数据
     */
    public function queryData($data)
    {
        //组装config配置数据
        $title_color = $data['title_color'];
        $description_color = $data['description_color'];
        $card_bg_color = $data['card_bg_color'];
        $card_bg_image = $data['card_bg'];
        $config = [
            'title' => [
                'color' => $title_color,
            ],
            'description' => [
                'color' => $description_color,
            ],
            'bg' => [
                'color' => $card_bg_color,
                'image' => $card_bg_image
            ],
        ];

        //转为json数据
        $config = json_encode($config);
        //价格：表单单位是「元」，库里存「分」。必须 round 后再取整，
        //直接 intval(19.99*100) 会截断成 1998，导致保存后价格自动少 1 分
        $month_price = empty($data['month_price']) ? 0 : intval(round(floatval($data['month_price']) * 100));
        $quarter_price = empty($data['quarter_price']) ? 0 : intval(round(floatval($data['quarter_price']) * 100));
        $year_price = empty($data['year_price']) ? 0 : intval(round(floatval($data['year_price']) * 100));
        $year_two_price = empty($data['year_two_price']) ? 0 : intval(round(floatval($data['year_two_price']) * 100));
        $year_three_price = empty($data['year_three_price']) ? 0 : intval(round(floatval($data['year_three_price']) * 100));
        $year_five_price = empty($data['year_five_price']) ? 0 : intval(round(floatval($data['year_five_price']) * 100));
        $forever_price = empty($data['forever_price']) ? 0 : intval(round(floatval($data['forever_price']) * 100));
        //权益描述
        $content = '';
        if (!empty($data['content'])) $content = $data['content'];

        //权益分类
        $category_ids = '';
        if (!empty($data['category_ids']) && is_array($data['category_ids'])) {
            $category_ids = implode(',', $data['category_ids']);
        }
        if(!empty($data['app_category_ids'])){
            $category_ids = $data['app_category_ids'];
        }
        //应用处理
        $apps = get_module_name();
        if(!empty($data['app_name'])){
            $apps = implode(',', $data['app_name']);
        }

        //折扣：discount_free 是旧表单的「免费赠送」字段，传了就以它为准。
        //原实现把这个判断放在重建数组之后（此时 $data 已被覆盖），永远不成立，等于死代码。
        $discount = $data['discount'] ?? '';
        if (isset($data['discount_free']) && $data['discount_free'] !== '') {
            $discount = $data['discount_free'];
        }
        //统一成数值：空值按「未配置折扣 = 原价」入库。折扣 0 是合法的「免费赠送」，
        //空串/null 直接入库会让商品详情的会员价计算在 PHP 8 下抛 TypeError
        $discount = ($discount === '' || $discount === null) ? 10 : floatval($discount);

        //组装数据
        $data = [
            'id' => intval($data['id']),
            'app' => $apps,
            'shopid' => $data['shopid'],
            'title' => $data['title'],
            'description' => $data['description'],
            'cover' => $data['cover'],
            'month_price' => $month_price,
            'quarter_price' => $quarter_price,
            'year_price' => $year_price,
            'year_two_price' => $year_two_price,
            'year_three_price' => $year_three_price,
            'year_five_price' => $year_five_price,
            'forever_price' => $forever_price,
            'category_ids' => $category_ids,
            'content' => $content,
            'discount' => $discount,
            'config' => $config,
            'status' => intval($data['status']),
            'sort' => intval($data['sort']),
        ];

        //返回处理后数据
        return $data;
    }

    /**
     * @title 数据格式化
     * @param $data
     */
    public function formatData($data)
    {
        $data['app_arr'] = explode(',', $data['app']);
        
        if (!empty($data['month_price'])) {
            $data['month_price'] = sprintf("%.2f", floatval($data['month_price'] / 100));
        }
        if (!empty($data['quarter_price'])) {
            $data['quarter_price'] = sprintf("%.2f", floatval($data['quarter_price'] / 100));
        }
        if (!empty($data['year_price'])) {
            $data['year_price'] = sprintf("%.2f", floatval($data['year_price'] / 100));
        }
        if (!empty($data['year_two_price'])) {
            $data['year_two_price'] = sprintf("%.2f", floatval($data['year_two_price'] / 100));
        }
        if (!empty($data['year_three_price'])) {
            $data['year_three_price'] = sprintf("%.2f", floatval($data['year_three_price'] / 100));
        }
        if (!empty($data['year_five_price'])) {
            $data['year_five_price'] = sprintf("%.2f", floatval($data['year_five_price'] / 100));
        }
        if (!empty($data['forever_price'])) {
            $data['forever_price'] = sprintf("%.2f", floatval($data['forever_price'] / 100));
        }

        // 折扣：空值（历史数据未配置）按原价 10 折展示，避免出现「折」这种空文案
        $discount = ($data['discount'] === '' || $data['discount'] === null) ? 10 : floatval($data['discount']);
        $data['discount'] = $discount;
        if ($discount == 0) {
            $data['discount_str'] = '免费';
        } else {
            $data['discount_str'] = $discount . '折';
        }

        $data = $this->setStatusAttr($data, $this->_status);
        $data = $this->setTimeAttr($data);
        $data['content'] = htmlspecialchars_decode($data['content']);
        // 处理默认图标
        $micro_config_data = [];
        $is_install = (new Module())->checkInstalled('micro');
        if($is_install){
            $namespace = "\\app\\micro\\model\\MicroConfig";
            $MicroConfigModel = new $namespace;
            $micro_config_data = $MicroConfigModel->getConfig($data['shopid']);
        }

        if(empty($data['cover'])){
            if(!empty($micro_config_data['logo'])){
                $data['cover'] = $micro_config_data['logo'];
            }else{
                $data['cover'] = config()['system']['WEB_SITE_LOGO'];
            }
        }
        $data = $this->setImgAttr($data, '1:1');

        //获取卡项配置数据
        if (!empty($data['config'])) {
            $config = json_decode($data['config'], true);
            if (!empty($config['bg']['image'])) {
                $config['bg']['image_url'] = get_attachment_src($config['bg']['image']);
            } else {
                $config['bg']['image_url'] = '';
            }
            $data['config'] = $config;
        } else {
            //给默认数据
            $data['config'] = [];
            if (empty($data['config']['title']['color'])) {
                $data['config']['title'] = [];
                $data['config']['title']['color'] = '#d9b68b';
            }
            if (empty($data['config']['description']['color'])) {
                $data['config']['description'] = [];
                $data['config']['description']['color'] = '#d9b68b';
            }
            if (empty($data['config']['bg']['color'])) {
                $data['config']['bg'] = [];
                $data['config']['bg']['color'] = '#333333';
                $data['config']['bg']['image'] = '';
            }
        }

        // 单应用兼容数据
        $data['category_ids_arr'] = [];
        if(!is_json($data['category_ids'])){
            $data['category_ids_arr'] = explode(',', $data['category_ids']);
        }

        // 获取单应用数据（不做云端来源纠正：仅取展示字段，避免触发云端 app/versions）
        $app_info = (new Module())->getModule($data['app'], '*', false);
        $data['app_info'] = $app_info;

        // 获取多应用支持的应用列表
        $app_list = [];
        if(!empty($data['app'])){
            $app_array = explode(',', $data['app']);
            $app_array = array_unique($app_array);
            foreach ($app_array as $app) {
                $app_list[$app] = (new Module())->getModule($app, '*', false);
            }
            $data['app_list'] = $app_list;
        }

        $data['multi_app_category_ids'] = json_decode($data['category_ids'], true);
        // 老数据（category_ids 是 "1,2,3" 这种非 JSON 串）要还原成多应用结构，
        // 否则后台抽屉读不到勾选项、又强制「每个应用至少选一个分类」，无法保存
        if (!is_array($data['multi_app_category_ids']) && !empty($data['category_ids']) && !empty($data['app']) && count($data['app_arr']) === 1) {
            $legacy_ids = array_values(array_filter(explode(',', (string)$data['category_ids']), function ($v) {
                return $v !== '';
            }));
            if (!empty($legacy_ids)) {
                $data['multi_app_category_ids'] = [[
                    'app_name' => reset($data['app_arr']),
                    'category_ids' => $legacy_ids,
                ]];
            }
        }
        $data['multi_app_category_ids_json'] = $data['category_ids'];

        return $data;
    }
}
