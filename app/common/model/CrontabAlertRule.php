<?php

namespace app\common\model;

/**
 * 计划任务告警规则
 */
class CrontabAlertRule extends Base
{
    protected $autoWriteTimestamp = true;

    public static function allForTask(int $shopid, int $cid): array
    {
        $rows = (new self())
            ->where(function ($query) use ($shopid, $cid) {
                $query->where('scope', 'global')
                    ->whereOr(function ($q) use ($shopid) {
                        $q->where('scope', 'shop')->where('shopid', $shopid);
                    })
                    ->whereOr(function ($q) use ($shopid, $cid) {
                        $q->where('scope', 'task')->where('shopid', $shopid)->where('cid', $cid);
                    });
            })
            ->order('scope', 'asc')
            ->select();

        return $rows ? $rows->toArray() : [];
    }

    public static function forTask(int $shopid, int $cid): array
    {
        $rows = (new self())
            ->where('status', 1)
            ->where(function ($query) use ($shopid, $cid) {
                $query->where('scope', 'global')
                    ->whereOr(function ($q) use ($shopid) {
                        $q->where('scope', 'shop')->where('shopid', $shopid);
                    })
                    ->whereOr(function ($q) use ($shopid, $cid) {
                        $q->where('scope', 'task')->where('shopid', $shopid)->where('cid', $cid);
                    });
            })
            ->select();

        return $rows ? $rows->toArray() : [];
    }

    public static function saveRule(array $data): int
    {
        $data['scope'] = in_array($data['scope'] ?? '', ['global', 'shop', 'task'], true) ? $data['scope'] : 'global';
        $data['shopid'] = intval($data['shopid'] ?? 0);
        $data['cid'] = intval($data['cid'] ?? 0);
        $data['status'] = intval($data['status'] ?? 1);
        foreach (['channels', 'receivers'] as $field) {
            if (isset($data[$field]) && is_array($data[$field])) {
                $data[$field] = json_encode($data[$field], JSON_UNESCAPED_UNICODE);
            }
        }
        $data['threshold'] = max(1, intval($data['threshold'] ?? 1));
        $data['window_minutes'] = max(1, intval($data['window_minutes'] ?? 30));
        $data['cooldown_minutes'] = max(1, intval($data['cooldown_minutes'] ?? 30));
        $id = intval($data['id'] ?? 0);
        unset($data['id']);

        if ($id > 0) {
            (new self())->where('id', $id)->where('shopid', $data['shopid'])->update($data);
            return $id;
        }

        return (int)(new self())->edit($data);
    }

    public static function bumpFailure(int $id): void
    {
        (new self())->where('id', $id)->inc('consecutive_failures')->update();
    }

    public static function markAlert(int $id): void
    {
        (new self())->where('id', $id)->update([
            'last_alert_at'       => time(),
            'consecutive_failures'=> 0,
            'update_time'         => time(),
        ]);
    }

    public static function markRecover(int $id): void
    {
        (new self())->where('id', $id)->update([
            'last_recover_at'      => time(),
            'consecutive_failures' => 0,
            'update_time'          => time(),
        ]);
    }
}
