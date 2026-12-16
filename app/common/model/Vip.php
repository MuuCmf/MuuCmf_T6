<?php

namespace app\common\model;

/**
 * 付费会员模型
 */
class Vip extends Base
{
    protected $autoWriteTimestamp = true;

    public function getVipByCardId($shopid, $uid, $card_id)
    {
        $raw = "`uid` = :uid AND `shopid` = :shopid AND `card_id` = :card_id AND `status`=1 AND (`end_time` > :now_time OR `end_time` = :zero)";
        $raw_arr = [
            'uid' => $uid,
            'shopid' => $shopid,
            'card_id' => $card_id,
            'now_time' => time(),
            'zero' => 0
        ];

        // 同一卡项可能存在历史重复记录（人工开通与线上购买口径不一致时产生），
        // 优先取有效期最长的：永久(0) > 较晚的到期时间，避免展示旧到期时间
        $res = $this->whereRaw($raw, $raw_arr)
            ->orderRaw('CASE WHEN `end_time` = 0 THEN 1 ELSE 0 END DESC, `end_time` DESC')
            ->find();
        if ($res) {
            return $res;
        }

        return false;
    }
}
