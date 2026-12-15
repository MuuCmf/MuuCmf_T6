<?php

namespace app\common\service\evaluate;

/**
 * 评价准入校验接口
 *
 * 约定模块内实现路径：app\{app}\service\EvaluateGuard
 * 未实现的模块由 CommonGuard 兜底，不会退化为「不校验」。
 */
interface EvaluateGuardInterface
{
    /** 提交评价前校验，抛异常即拒绝 */
    public function validate(array $order): void;

    /** 已存在评价记录时的重复提交校验，抛异常即拒绝 */
    public function validateSubmit(array $order, array $evaluate): void;

    /** 评价成功后需同步到订单的字段（不含主键 id） */
    public function orderUpdate(array $order): array;

    /**
     * 是否允许定时任务自动补默认评价
     *
     * 默认允许；模块可覆盖为 false（例如本地生活要求必须实际核销过），
     * 不满足的订单会被标记为「无需自动评价」，既不写假好评，也不会反复占用扫描名额。
     */
    public function autoEvaluable(array $order): bool;
}
