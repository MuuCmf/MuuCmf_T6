<?php

namespace app\common\service\talent;

/**
 * 角色档案消费者契约（框架层，不依赖 talent 模块）
 *
 * 接入方式：在模块内放 `app/{module}/service/TalentConsumer.php`，
 * 实现本接口即可被 {@see TalentRegistry} 自动发现。
 *
 * 约定：注册键 = 模块名（不是接口里另写的 key），这样「应用标识」只有一处来源，
 * 不会出现配置里的 key 与模块目录名各说各话的情况。
 */
interface TalentConsumerInterface
{
    /** 应用名称（后台展示） */
    public function title(): string;

    /** 应用说明（后台展示，一句话） */
    public function description(): string;

    /**
     * 拉取数据
     *
     * 消费者实现方**不要直接调用本方法**：读取入口在 `TalentReader::pull()`，
     * 内部实现请覆写 `TalentConsumerBase::fetch()`。
     *
     * @param array $authorIds 角色用户ID列表
     * @return array author_id => 该应用关心的数据结构
     */
    public function pull(array $authorIds): array;
}
