<?php

namespace app\common\queue;

/**
 * 队列 Worker 兼容实现
 *
 * vendor 自带的 think\queue\Worker 仅用 extension_loaded('pcntl') 判断信号能力，
 * 但线上环境常通过 disable_functions 禁用 pcntl_* 函数（扩展仍处于加载状态），
 * 此时会误判为可用并调用不存在的函数，抛出：
 *   Call to undefined function think\queue\pcntl_signal()
 * 这里改为以函数是否真实可调用来判断，缺失时退化为无信号/无超时的普通轮询模式。
 */
class Worker extends \think\queue\Worker
{
    protected function supportsAsyncSignals()
    {
        return extension_loaded('pcntl')
            && function_exists('pcntl_signal')
            && function_exists('pcntl_alarm')
            && function_exists('pcntl_async_signals');
    }
}
