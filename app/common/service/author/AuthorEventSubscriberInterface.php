<?php

namespace app\common\service\author;

/**
 * 角色用户变更订阅者契约（框架层，不感知任何业务模块）
 *
 * 业务模块需要响应 muucmf_author 的状态变更 / 删除时，在自身目录放
 * `app/{module}/service/AuthorEventSubscriber.php` 实现本接口即可；
 * 由 {@see AuthorEventDispatcher} 按已安装模块约定发现并广播。
 */
interface AuthorEventSubscriberInterface
{
    /**
     * 角色用户创建 / 编辑 / 状态变更后（用于缓存失效等）
     *
     * @param array $payload shopid / author_ids / status
     */
    public function onAuthorChanged(array $payload): void;

    /**
     * 角色用户删除后（用于清理模块自有扩展数据）
     *
     * @param array $payload shopid / author_ids
     */
    public function onAuthorDeleted(array $payload): void;
}
