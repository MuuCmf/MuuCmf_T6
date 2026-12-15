<?php

namespace app\common\queue;

use app\common\service\DbKeepAlive;

/**
 * 队列 Worker 兼容实现
 *
 * 1. vendor 自带的 think\queue\Worker 仅用 extension_loaded('pcntl') 判断信号能力，
 *    线上常通过 disable_functions 禁用 pcntl_* 函数，这里改为以函数是否真实可调用来判断；
 * 2. 每轮轮询写入 worker 心跳，空闲进程也能被后台队列监控识别；
 * 3. 每处理一个任务累加分钟级吞吐计数，供后台展示 5 分钟处理量；
 * 4. 每个任务前后做数据库连接保活，避免常驻进程复用已被 MySQL 断开的连接（错误码 2006）。
 */
class Worker extends \think\queue\Worker
{
    /** 心跳过期时间（秒） */
    protected const HEARTBEAT_TTL = 90;

    /** 吞吐计数过期时间（秒） */
    protected const PROCESS_COUNTER_TTL = 600;

    /** @var \Redis|null 心跳复用的 Redis 连接 */
    protected $heartbeatRedis = null;

    /** @var string 心跳连接名，连接变化时重建 Redis 连接 */
    protected $heartbeatConnection = '';

    /**
     * 判断是否支持异步信号
     *
     * @return bool 是否支持
     */
    protected function supportsAsyncSignals()
    {
        return extension_loaded('pcntl')
            && function_exists('pcntl_signal')
            && function_exists('pcntl_alarm')
            && function_exists('pcntl_async_signals');
    }

    /**
     * 获取下一个任务
     *
     * @description 无论 queue:work 以常驻模式还是 --once 模式运行，都会经过这里，
     *              因此把心跳写入口放在该方法，空闲进程也能持续上报存活状态。
     * @param \think\queue\Connector $connector 队列连接
     * @param string $queue 队列名，支持逗号分隔多个
     * @return \think\queue\Job|null 队列任务
     */
    protected function getNextJob($connector, $queue)
    {
        $connection = '';
        if (is_object($connector) && method_exists($connector, 'getConnection')) {
            $connection = (string)$connector->getConnection();
        }

        $queues = $this->normalizeQueueNames((string)$queue, $connection);
        foreach ($queues as $queueName) {
            $this->writeHeartbeat($connection, $queueName);
        }

        return parent::getNextJob($connector, $queue);
    }

    /**
     * 执行任务
     *
     * @param string $connection 连接名
     * @param \think\queue\Job $job 队列任务
     * @param int $maxTries 最大尝试次数
     * @param int $delay 延迟秒数
     * @return void
     */
    public function process($connection, $job, $maxTries = 0, $delay = 0)
    {
        // 任务开始前探活：worker 常驻会把 PDO 连接保留到 MySQL wait_timeout 之后
        DbKeepAlive::ensure();

        $queues = $this->normalizeQueueNames((string)$job->getQueue(), (string)$connection);
        $this->markProcessed((string)$connection, $queues[0]);

        try {
            parent::process($connection, $job, $maxTries, $delay);
        } catch (\Throwable $e) {
            // 失败多为连接被服务端断开（2006）：立即探测/重建，避免后续任务与状态回写继续失败
            DbKeepAlive::ensure(true);
            throw $e;
        }
    }

    /**
     * 规范化队列名
     *
     * @param string $queue 队列名，可能为逗号分隔
     * @param string $connection 连接名
     * @return string[] 队列名集合
     */
    protected function normalizeQueueNames(string $queue, string $connection): array
    {
        $names = [];
        foreach (explode(',', $queue) as $name) {
            $name = trim($name);
            if ($name !== '') {
                $names[] = $name;
            }
        }

        if (empty($names)) {
            $connection = $connection !== '' ? $connection : (string)config('queue.default', 'redis');
            $default = (string)config('queue.connections.' . $connection . '.queue', 'default');
            $names[] = $default !== '' ? $default : 'default';
        }

        return array_values(array_unique($names));
    }

    /**
     * 写入当前进程心跳
     *
     * @param string $connection 连接名
     * @param string $queue 队列名
     * @return void
     */
    protected function writeHeartbeat(string $connection, string $queue): void
    {
        try {
            $redis = $this->getHeartbeatRedis($connection);
            if (!$redis) {
                return;
            }

            $host = (string)gethostname();
            $pid = (int)getmypid();
            $key = 'queue:heartbeat:' . $queue . ':' . $host . ':' . $pid;
            $payload = json_encode([
                'host' => $host,
                'pid' => $pid,
                'queue' => $queue,
                'time' => time(),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            if ($payload !== false) {
                $redis->set($key, $payload, self::HEARTBEAT_TTL);
            }
        } catch (\Throwable $e) {
            // 心跳失败不影响任务执行，同时丢弃连接以便下一轮重连
            $this->heartbeatRedis = null;
            $this->heartbeatConnection = '';
        }
    }

    /**
     * 记录任务处理时间与分钟级吞吐
     *
     * @param string $connection 连接名
     * @param string $queue 队列名
     * @return void
     */
    protected function markProcessed(string $connection, string $queue): void
    {
        try {
            $redis = $this->getHeartbeatRedis($connection);
            if (!$redis) {
                return;
            }

            $now = time();
            $counterKey = 'queue:processed:' . $queue . ':' . date('YmdHi', $now);
            $redis->incr($counterKey);
            $redis->expire($counterKey, self::PROCESS_COUNTER_TTL);
            $redis->set('queue:last_processed:' . $queue, (string)$now);
        } catch (\Throwable $e) {
            // 计数失败不影响任务执行，同时丢弃连接以便下一轮重连
            $this->heartbeatRedis = null;
            $this->heartbeatConnection = '';
        }
    }

    /**
     * 获取心跳 Redis 连接
     *
     * @param string $connection 连接名
     * @return \Redis|null Redis 连接，非 Redis 队列返回 null
     */
    protected function getHeartbeatRedis(string $connection)
    {
        $connection = $connection !== '' ? $connection : (string)config('queue.default', 'redis');
        $config = config('queue.connections.' . $connection);
        if (!is_array($config) || ($config['type'] ?? '') !== 'redis') {
            return null;
        }

        if ($this->heartbeatRedis instanceof \Redis && $this->heartbeatConnection === $connection) {
            return $this->heartbeatRedis;
        }

        try {
            $func = !empty($config['persistent']) ? 'pconnect' : 'connect';
            $redis = new \Redis();
            $redis->$func(
                (string)($config['host'] ?? '127.0.0.1'),
                (int)($config['port'] ?? 6379),
                (float)($config['timeout'] ?? 0)
            );

            if (!empty($config['password'])) {
                $redis->auth((string)$config['password']);
            }
            if (!empty($config['select'])) {
                $redis->select((int)$config['select']);
            }

            $this->heartbeatRedis = $redis;
            $this->heartbeatConnection = $connection;

            return $redis;
        } catch (\Throwable $e) {
            $this->heartbeatRedis = null;
            $this->heartbeatConnection = '';
            return null;
        }
    }
}
