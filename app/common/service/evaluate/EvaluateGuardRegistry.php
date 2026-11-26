<?php

namespace app\common\service\evaluate;

/**
 * 评价校验注册表
 * 按订单所属应用解析实现，约定路径：app\{app}\service\EvaluateGuard
 */
class EvaluateGuardRegistry
{
    /**
     * 解析指定应用的评价校验实现
     * 应用未接入时返回通用实现，保证任何模块都不会跳过准入校验
     *
     * @throws \Exception
     */
    public static function resolve(string $app): EvaluateGuardInterface
    {
        // 应用标识只允许字母、数字与下划线；清洗后必须与原始值一致，
        // 避免「../local」等脏数据被静默纠正后解析到非预期模块
        $cleaned = preg_replace('/[^a-z0-9_]/i', '', $app);
        if ($cleaned === '' || $cleaned !== $app) {
            return new CommonGuard();
        }
        $class = 'app\\' . $cleaned . '\\service\\EvaluateGuard';
        if (class_exists($class)) {
            $guard = new $class();
            if (!$guard instanceof EvaluateGuardInterface) {
                throw new \Exception('评价校验实现不合法：' . $class);
            }
            return $guard;
        }
        return new CommonGuard();
    }
}
