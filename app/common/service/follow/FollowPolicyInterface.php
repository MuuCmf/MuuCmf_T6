<?php

namespace app\common\service\follow;

/**
 * 关注策略契约（框架层，不引用任何业务模块）
 *
 * 业务模块需要接管「新增关注」的判定时（例：人才库的「允许关注」开关），
 * 在自身目录放 `app/{module}/service/FollowPolicy.php` 实现本接口即可，
 * 框架侧由 {@see FollowPolicyRegistry} 统一解析，`AuthorFollow` 只认契约、不认模块。
 */
interface FollowPolicyInterface
{
    /**
     * 是否允许新增关注
     *
     * @param array $context 上下文：shopid / uid / author_id
     * @return bool|null true 允许；false 拒绝；null 不表态（交给后续策略或默认放行）
     */
    public function allows(array $context = []): ?bool;

    /**
     * 拒绝时的用户可见提示
     */
    public function blockMessage(): string;
}
