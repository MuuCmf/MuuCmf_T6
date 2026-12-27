<?php

namespace app\common\service;

use app\common\model\Author as AuthorModel;
use app\common\model\AuthorGroup as AuthorGroupModel;
use app\common\model\AuthorGroupRelation as RelationModel;
use think\facade\Db;

/**
 * 角色用户-角色类型绑定服务
 *
 * 设计约定（详见 docs/角色用户多角色类型绑定方案-20261223.md）：
 * 1. 关联表 `author_group_relation` 是唯一事实源，`author.group_id` 只是派生出来的主类型；
 * 2. 所有写入口（后台角色编辑、角色用户入驻、角色用户后台编辑）都必须调用 {@see sync()}，
 *    禁止各自拼 update，避免两处数据打架；
 * 3. 列表页统一调用 {@see attach()} 批量注入 group_ids / groups / group，
 *    原来 `logic\Author::formatData()` 每行查一次标题的 N+1 由此消除。
 */
class AuthorGroupBinder
{
    /** 单个角色用户可绑定的角色类型上限 */
    public const MAX_GROUPS = 5;

    /**
     * 归一化类型 ID：兼容数组 / 逗号分隔字符串 / 单值，去重后只保留正整数
     *
     * @param mixed $value 原始入参
     * @return int[]
     */
    public static function normalizeIds($value): array
    {
        if (is_string($value)) {
            $value = explode(',', $value);
        }
        if (!is_array($value)) {
            return [];
        }

        $ids = [];
        foreach ($value as $item) {
            if (!is_scalar($item)) {
                continue;
            }
            $id = (int)$item;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }

    /**
     * 按「系统配置里已勾选的可选范围」收窄一次提交的类型清单
     *
     * 业务规则：界面上的角色类型只能从「系统配置 → 服务人员角色」里已勾选的那些中挑。
     * 但历史数据可能带着配置外的绑定（管理员后来把某个类型从配置里取消勾选了），
     * 这部分本人/运营都不能再挑，也不该因为一次保存被静默剔除，所以单独作为 preserved 带回去。
     *
     * @param mixed $chosen  本次提交的类型 ID（数组 / 逗号串 / 单值）
     * @param mixed $allowed 系统配置里已勾选的类型 ID；为空表示「不限」，此时不做收窄
     * @param mixed $owned   对象当前已绑定的类型 ID（用于区分「原本就有」与「新挑的」）
     * @return array{chosen: int[], preserved: int[], blocked: int[]}
     *         chosen=收窄后本次可落的；preserved=配置外但原本就有、需原样保留的；
     *         blocked=新挑的配置外类型（调用方据此报错）
     */
    public static function splitByScope($chosen, $allowed, $owned = []): array
    {
        $chosen = self::normalizeIds($chosen);
        $allowed = self::normalizeIds($allowed);
        $owned = self::normalizeIds($owned);

        // 配置为空 = 不限可选范围，用户可完全自主
        if (empty($allowed)) {
            return ['chosen' => $chosen, 'preserved' => [], 'blocked' => []];
        }

        return [
            'chosen'    => array_values(array_intersect($chosen, $allowed)),
            'preserved' => array_values(array_diff($owned, $allowed)),
            'blocked'   => array_values(array_diff($chosen, $allowed, $owned)),
        ];
    }

    /**
     * 校验「将要绑定的类型清单」是否可选，只读不写
     *
     * 供表单入口在落库前先把关：不合法直接回错误，避免先存了主类型再回滚，
     * 也让 {@see sync()} 与调用方共用同一套规则。
     *
     * @param mixed $groupIds      类型 ID（数组 / 逗号串 / 单值）
     * @param array $allowInactive 允许保留的已停用类型（原本就绑定着的），只能「留着」，不能借它新增
     * @return int[] 归一化后的类型 ID（顺序保持入参顺序）
     * @throws \think\Exception 数量为 0、超过上限、类型不存在或已停用时抛出
     */
    public function checkSelection($groupIds, array $allowInactive = []): array
    {
        $groupIds = self::normalizeIds($groupIds);
        if (empty($groupIds)) {
            throw new \think\Exception('请至少选择一个角色类型');
        }
        if (count($groupIds) > self::MAX_GROUPS) {
            throw new \think\Exception('最多选择 ' . self::MAX_GROUPS . ' 个角色类型');
        }

        // 存在性：类型被物理删除时一律拒绝，历史绑定也不该再写回去
        $existingIds = array_map('intval', (new AuthorGroupModel())
            ->where('id', 'in', $groupIds)
            ->column('id'));
        $missingIds = array_diff($groupIds, $existingIds);
        if (!empty($missingIds)) {
            throw new \think\Exception('角色类型不存在：' . implode(',', $missingIds));
        }

        // 可用性：停用类型只能保留既有绑定，不能新增
        $enabledIds = array_map('intval', (new AuthorGroupModel())
            ->where('id', 'in', $groupIds)
            ->where('status', 1)
            ->column('id'));
        $allowInactive = array_map('intval', $allowInactive);
        $stoppedIds = array_diff($groupIds, $enabledIds);
        $blockedIds = array_diff($stoppedIds, $allowInactive);
        if (!empty($blockedIds)) {
            throw new \think\Exception('角色类型已停用：' . implode(',', $blockedIds));
        }

        return $groupIds;
    }

    /**
     * 覆盖写入某角色用户的全部角色类型，并同步主类型
     *
     * @param int   $authorId       角色用户 ID
     * @param array $groupIds       角色类型 ID 列表
     * @param int   $primaryGroupId 主角色类型 ID（不在列表内时回落到第一个）
     * @param array $allowInactive  允许保留的已停用类型（原本就绑定着的）
     * @return array{group_ids: int[], primary_group_id: int}
     * @throws \think\Exception 参数不合法或类型不可用时抛出
     */
    public function sync(int $authorId, array $groupIds, int $primaryGroupId = 0, array $allowInactive = []): array
    {
        if ($authorId <= 0) {
            throw new \think\Exception('角色用户不存在');
        }

        $groupIds = $this->checkSelection($groupIds, $allowInactive);

        $primaryGroupId = in_array($primaryGroupId, $groupIds, true) ? $primaryGroupId : $groupIds[0];

        Db::transaction(function () use ($authorId, $groupIds, $primaryGroupId) {
            // 覆盖式写入：先清空再插入，避免逐条 diff 的并发残留
            (new RelationModel())->where('author_id', $authorId)->delete();

            $now = time();
            $rows = [];
            foreach ($groupIds as $groupId) {
                $rows[] = [
                    'author_id'   => $authorId,
                    'group_id'    => $groupId,
                    'create_time' => $now,
                ];
            }
            (new RelationModel())->insertAll($rows);

            // 主类型同步回 author.group_id，旧逻辑（详情、预约、分账）继续可用
            (new AuthorModel())->where('id', $authorId)->update(['group_id' => $primaryGroupId]);
        });

        return [
            'group_ids'         => $groupIds,
            'primary_group_id'  => $primaryGroupId,
        ];
    }

    /**
     * 确保某角色用户包含指定类型（追加，不覆盖已有类型）
     *
     * 用于只有单个类型字段的旧入口（创作者入驻、服务人员入驻/后台编辑）：
     * 这些表单只提交一个 group_id，如果直接 sync 会把管理员在角色用户页配的
     * 附加类型全部冲掉，因此这里只做「追加 + 主类型回写」。
     *
     * @param int $authorId       角色用户 ID
     * @param int $groupId        主类型 ID
     * @throws \think\Exception
     */
    public function ensure(int $authorId, int $groupId): void
    {
        if ($authorId <= 0 || $groupId <= 0) {
            return;
        }

        $existing = $this->getGroupIds($authorId);
        if (in_array($groupId, $existing, true)) {
            // 类型已存在：只同步主类型，避免无谓重建关联
            (new AuthorModel())->where('id', $authorId)->update(['group_id' => $groupId]);
            return;
        }

        $existing[] = $groupId;
        // 既有类型（可能含已停用的）原样保留，不能被追加动作顺手清掉
        $this->sync($authorId, $existing, $groupId, $existing);
    }

    /**
     * 读取单个角色用户的类型 ID
     *
     * @param int $authorId 角色用户 ID
     * @return int[]
     */
    public function getGroupIds(int $authorId): array
    {
        if ($authorId <= 0) {
            return [];
        }

        $ids = (new RelationModel())->where('author_id', $authorId)->column('group_id');

        return array_values(array_map('intval', $ids));
    }

    /**
     * 批量读取类型 ID，列表页一次查询完成
     *
     * @param array $authorIds 角色用户 ID 列表
     * @return array<int, int[]> authorId => groupIds
     */
    public function getGroupIdsBatch(array $authorIds): array
    {
        $authorIds = array_values(array_unique(array_filter(
            array_map('intval', $authorIds),
            static fn ($id) => $id > 0
        )));
        if (empty($authorIds)) {
            return [];
        }

        $rows = (new RelationModel())
            ->whereIn('author_id', $authorIds)
            ->field('author_id,group_id')
            ->select()
            ->toArray();

        $map = [];
        foreach ($rows as $row) {
            $map[(int)$row['author_id']][] = (int)$row['group_id'];
        }

        return $map;
    }

    /**
     * 给 author 查询追加「任一角色类型命中」条件
     *
     * 查询主体必须是 author 表本身（不带别名），用于列表筛选与服务人员资格判定。
     * 配置为空时不做限制，由调用方决定是否调用。
     *
     * 默认**只认关联表**（`author_group_relation`），这是全局角色用户列表的口径，
     * 不要改默认值：全局清单要不要回落主分组是另一个决定（见 reservation CHANGELOG 1.3.57）。
     * 需要「关联行缺失时回落 author.group_id」的场景，显式传 `$legacyFallback = true`——
     * 典型是 talent 档案列表：它的展示层（{@see attach()}）本来就回落主分组，
     * 筛选若只认关联表，就会出现「行上显示某类型，按该类型却筛不到它」。
     *
     * @param mixed $query          Author 模型查询（think\db\Query）
     * @param array $groupIds       允许的角色类型 ID
     * @param bool  $legacyFallback 关联行缺失时是否回落 author.group_id
     */
    public function applyGroupScope($query, array $groupIds, bool $legacyFallback = false): void
    {
        $groupIds = self::normalizeIds($groupIds);
        if (empty($groupIds)) {
            return;
        }

        $placeholders = implode(',', array_fill(0, count($groupIds), '?'));
        $authorTable = (new AuthorModel())->getTable();
        $relationTable = (new RelationModel())->getTable();

        if ($legacyFallback) {
            $query->whereRaw(
                '(EXISTS (SELECT 1 FROM `' . $relationTable . '` `r`'
                . ' WHERE `r`.`author_id` = `' . $authorTable . '`.`id`'
                . ' AND `r`.`group_id` IN (' . $placeholders . '))'
                . ' OR (`' . $authorTable . '`.`group_id` IN (' . $placeholders . ')'
                . ' AND NOT EXISTS (SELECT 1 FROM `' . $relationTable . '` `r2`'
                . ' WHERE `r2`.`author_id` = `' . $authorTable . '`.`id`)))',
                array_merge($groupIds, $groupIds)
            );

            return;
        }

        $query->whereRaw(
            'EXISTS (SELECT 1 FROM `' . $relationTable . '` `r`'
            . ' WHERE `r`.`author_id` = `' . $authorTable . '`.`id`'
            . ' AND `r`.`group_id` IN (' . $placeholders . '))',
            $groupIds
        );
    }

    /**
     * 判断角色用户是否命中给定类型中的任意一个
     *
     * 关联缺失（历史数据 / 旧入口）时回落 author.group_id，避免误判为「不在分组内」。
     *
     * @param int   $authorId        角色用户 ID
     * @param array $groupIds        允许的角色类型 ID
     * @param int   $fallbackGroupId 关联为空时使用的主类型
     * @return bool
     */
    public function hasAnyGroup(int $authorId, array $groupIds, int $fallbackGroupId = 0): bool
    {
        $groupIds = self::normalizeIds($groupIds);
        if ($authorId <= 0 || empty($groupIds)) {
            return false;
        }

        $owned = $this->getGroupIds($authorId);
        if (empty($owned) && $fallbackGroupId > 0) {
            $owned = [$fallbackGroupId];
        }

        return !empty(array_intersect($groupIds, $owned));
    }

    /**
     * 批量注入多类型字段（就地修改）
     *
     * 为每行补充：
     * - group_ids：int[]，全部类型 ID；
     * - groups：array<{id,title,status}>，按绑定顺序；
     * - group：主类型标题（兼容旧前端只读单值的场景）。
     *
     * 历史数据（未回填关联）自动按 author.group_id 兜底，不会出现空白。
     *
     * @param array $rows 列表行（引用传入）
     */
    public function attach(array &$rows): void
    {
        if (empty($rows)) {
            return;
        }

        $authorIds = [];
        $primaryMap = [];
        foreach ($rows as $row) {
            $authorId = (int)($row['id'] ?? 0);
            if ($authorId <= 0) {
                continue;
            }
            $authorIds[] = $authorId;
            $primaryMap[$authorId] = (int)($row['group_id'] ?? 0);
        }
        if (empty($authorIds)) {
            return;
        }

        $relationMap = $this->getGroupIdsBatch($authorIds);

        // 未回填关联的历史数据：按主类型兜底，保证列表不出现空标签
        $allGroupIds = [];
        foreach ($authorIds as $authorId) {
            if (empty($relationMap[$authorId]) && $primaryMap[$authorId] > 0) {
                $relationMap[$authorId] = [$primaryMap[$authorId]];
            }
            if (!empty($relationMap[$authorId])) {
                $allGroupIds = array_merge($allGroupIds, $relationMap[$authorId]);
            }
        }
        $allGroupIds = array_values(array_unique($allGroupIds));

        $groupMap = [];
        if (!empty($allGroupIds)) {
            $groupRows = (new AuthorGroupModel())
                ->whereIn('id', $allGroupIds)
                ->field('id,title,status')
                ->select()
                ->toArray();
            foreach ($groupRows as $group) {
                $groupMap[(int)$group['id']] = [
                    'id'     => (int)$group['id'],
                    'title'  => (string)$group['title'],
                    'status' => (int)$group['status'],
                ];
            }
        }

        foreach ($rows as &$row) {
            $authorId = (int)($row['id'] ?? 0);
            $groupIds = $relationMap[$authorId] ?? [];

            $groups = [];
            foreach ($groupIds as $groupId) {
                // 类型被物理删除时仍保留占位，避免历史绑定凭空消失
                $groups[] = $groupMap[$groupId] ?? [
                    'id'     => $groupId,
                    'title'  => '已删除',
                    'status' => -1,
                ];
            }

            $row['group_ids'] = array_map(static fn ($group) => $group['id'], $groups);
            $row['groups'] = $groups;

            // 主类型标题优先取 author.group_id，取不到时回落第一个绑定类型
            $primaryId = $primaryMap[$authorId] ?? 0;
            if ($primaryId > 0 && isset($groupMap[$primaryId])) {
                $row['group'] = $groupMap[$primaryId]['title'];
            } elseif (!empty($groups)) {
                $row['group'] = $groups[0]['title'];
            } else {
                $row['group'] = '';
            }
        }
        unset($row);
    }
}
