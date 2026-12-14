<?php

namespace app\common\model;

class Search extends Base
{
    protected $autoWriteTimestamp = true;

    /**
     * 写入数据
     *
     * $extra 为可选的业务附加字段，合并进 content JSON（不新增表列，
     * 存量模块不传时行为不变），用于搜索结果渲染业务徽标等。
     */
    public function add($shopid, $app, $info_id, $info_type, $title, $description, $cover = '', array $extra = [])
    {
        // 查询是否已写入
        $map = [
            ['shopid', '=', $shopid],
            ['app', '=', $app],
            ['info_id', '=', $info_id],
            ['info_type', '=', $info_type],
        ];

        $has_data = $this->where($map)->find();

        // 初始化写入数据
        $data['shopid'] = $shopid;
        $data['app'] = $app;
        $data['info_id'] = $info_id;
        $data['info_type'] = $info_type;
        $content = [
            'title' => $title,
            'description' => $description,
            'cover' => $cover
        ];
        if (!empty($extra)) {
            $content = array_merge($content, $extra);
        }
        $content = json_encode($content, JSON_UNESCAPED_UNICODE);
        $data['content'] = $content;

        // 判断是写入或更新
        if (!empty($has_data)) {
            $data['id'] = $has_data['id'];
            $res = $this->update($data);
        } else {
            $res = $this->save($data);
        }
        if (!empty($this->id)) {
            return $this->id;
        } else {
            if (is_object($res)) return  $res->id;
            return $res;
        }
    }

    /**
     * 删除单条索引
     *
     * 资料/内容下架、删除、驳回时调用，避免全局搜索继续命中不可访问内容。
     */
    public function remove($shopid, $app, $info_id, $info_type)
    {
        return $this->where([
            ['shopid', '=', $shopid],
            ['app', '=', $app],
            ['info_id', '=', $info_id],
            ['info_type', '=', $info_type],
        ])->delete();
    }

    /**
     * 单条数据处理
     */
    public function handle($data)
    {
        $data['info_id'] = (string)$data['info_id'];

        if (!empty($data['content'])) {
            $data['content'] = json_decode($data['content'], true);
            $cover = $data['content']['cover'];
            if (!empty($cover)) {
                //处理缩微图
                $cover_arr['cover_200'] = get_thumb_image($cover, 200, 200);
                $cover_arr['cover_300'] = get_thumb_image($cover, 300, 300);
                $cover_arr['cover_400'] = get_thumb_image($cover, 400, 400);
                $cover_arr['cover_original'] = get_attachment_src($cover);

                $data['content'] = array_merge($data['content'], $cover_arr);
            }
        }
        if (!empty($data['create_time'])) {
            $data['create_time_str'] = time_format($data['create_time']);
            $data['create_time_friendly_str'] = friendly_date($data['create_time']);
        }
        if (!empty($data['update_time'])) {
            $data['update_time_str'] = time_format($data['update_time']);
            $data['update_time_friendly_str'] = friendly_date($data['update_time']);
        }

        return $data;
    }
}
