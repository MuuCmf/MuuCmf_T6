<?php

namespace app\admin\controller;

use think\facade\Db;
use think\facade\Log;
use think\facade\Queue as QueueFacade;

/**
 * 队列监控控制器
 *
 * 说明：队列本身由 think-queue + Redis 提供，后台只做运行态监控与失败任务处置，
 *      不再提供“新增 / 启停 / 删除队列”等无法真实生效的 CRUD 操作。
 */
class Queue extends Admin
{
    /** 在线判定窗口（秒），超过该时间未更新心跳视为离线 */
    protected const HEARTBEAT_TIMEOUT = 90;

    /** 支持查询的队列任务状态 */
    protected const JOB_STATES = ['pending', 'delayed', 'reserved'];

    /** 单次失败任务批量操作上限 */
    protected const FAILED_BATCH_LIMIT = 200;

    /** 待处理任务数预警阈值默认值 */
    protected const BACKLOG_WARNING_DEFAULT = 1000;

    /** 近 24 小时失败数预警阈值默认值 */
    protected const FAILED_WARNING_DEFAULT = 50;

    /**
     * 获取队列运行状态
     *
     * @return \think\Response
     */
    public function status()
    {
        try {
            $redis = $this->connRedis();
            $queueName = $this->queueName();
            $now = time();

            $pending = (int)$redis->llen($this->queueKey($queueName));
            $delayed = (int)$redis->zCard($this->queueKey($queueName) . ':delayed');
            $reserved = (int)$redis->zCard($this->queueKey($queueName) . ':reserved');

            $workerInfo = $this->readWorkers($redis, $queueName, $now);
            $failedCounts = $this->failedCounts();
            $backlog = $pending + $delayed;

            $lastProcessed = $redis->get('queue:last_processed:' . $queueName);

            return $this->success('success', [
                'queue' => $queueName,
                'time' => date('Y-m-d H:i:s', $now),
                'workers' => $workerInfo,
                'backlog' => [
                    'pending' => $pending,
                    'delayed' => $delayed,
                    'reserved' => $reserved,
                ],
                'failed' => [
                    'total' => $failedCounts[0],
                    'last_24h' => $failedCounts[1],
                ],
                'throughput_5m' => $this->throughput($redis, $queueName, $now),
                'last_processed_at' => $lastProcessed ? date('Y-m-d H:i:s', (int)$lastProcessed) : null,
                'health' => $this->buildHealth($workerInfo['online'], $backlog, $failedCounts[1]),
            ]);
        } catch (\Throwable $e) {
            return $this->error('队列状态读取失败：' . $e->getMessage());
        }
    }

    /**
     * 兼容旧入口：默认返回待处理任务
     *
     * @return \think\Response
     */
    public function list()
    {
        return $this->jobs();
    }

    /**
     * 分页读取队列任务
     *
     * @return \think\Response
     */
    public function jobs()
    {
        $state = strtolower(trim((string)input('state', 'pending', 'trim')));
        if (!in_array($state, self::JOB_STATES, true)) {
            return $this->error('不支持的队列状态');
        }

        $page = max(1, (int)input('page', 1, 'intval'));
        $rows = min(100, max(1, (int)input('rows', 20, 'intval')));
        $start = ($page - 1) * $rows;
        $end = $start + $rows - 1;

        try {
            $redis = $this->connRedis();
            $key = $this->queueKey($this->queueName());
            $items = [];

            if ($state === 'pending') {
                $total = (int)$redis->llen($key);
                $rawList = $redis->lRange($key, $start, $end);
                foreach ((is_array($rawList) ? $rawList : []) as $raw) {
                    $items[] = $this->formatJob((string)$raw, $state, 0);
                }
            } else {
                $zKey = $key . ':' . $state;
                $total = (int)$redis->zCard($zKey);
                $rawList = $redis->zRange($zKey, $start, $end, true);
                $entries = $this->normalizeZsetResult(is_array($rawList) ? $rawList : []);
                foreach ($entries as $raw => $scoreTs) {
                    $items[] = $this->formatJob((string)$raw, $state, (int)$scoreTs);
                }
            }

            return $this->success('success', [
                'data' => $items,
                'total' => $total,
                'page' => $page,
                'rows' => $rows,
                'state' => $state,
            ]);
        } catch (\Throwable $e) {
            return $this->error('队列任务读取失败：' . $e->getMessage());
        }
    }

    /**
     * 分页读取失败任务
     *
     * @return \think\Response
     */
    public function failed()
    {
        $page = max(1, (int)input('page', 1, 'intval'));
        $rows = min(100, max(1, (int)input('rows', 20, 'intval')));
        $queue = trim((string)input('queue', '', 'trim'));
        $keyword = trim((string)input('keyword', '', 'trim'));
        $startTime = $this->normalizeDate((string)input('start_time', '', 'trim'));
        $endTime = $this->normalizeDate((string)input('end_time', '', 'trim'));

        try {
            $query = Db::name('failed_jobs');
            if ($queue !== '') {
                $query->where('queue', $queue);
            }
            if ($keyword !== '') {
                $query->where(function ($sub) use ($keyword) {
                    $sub->where('exception', 'like', '%' . $keyword . '%')
                        ->whereOr('payload', 'like', '%' . $keyword . '%');
                });
            }
            if ($startTime !== '') {
                $query->where('fail_time', '>=', $startTime . ' 00:00:00');
            }
            if ($endTime !== '') {
                $query->where('fail_time', '<=', $endTime . ' 23:59:59');
            }

            $total = (int)(clone $query)->count();
            $list = $query->order('id desc')->page($page, $rows)->select()->toArray();

            $data = [];
            foreach ($list as $row) {
                $payload = $this->decodePayload((string)($row['payload'] ?? ''));
                $exception = (string)($row['exception'] ?? '');
                $exceptionShort = $this->truncateText($exception, 200);
                $exceptionText = $this->truncateText($exception, 8000);
                $dataPreview = $this->truncateText($this->stringifyData($payload['data'] ?? ''), 200);
                $job = (string)($payload['job'] ?? '');

                $data[] = [
                    'id' => (int)$row['id'],
                    'connection' => (string)($row['connection'] ?? ''),
                    'queue' => (string)($row['queue'] ?? ''),
                    'job' => $job,
                    'job_name' => $this->resolveJobName($job, $payload),
                    'data_preview' => $dataPreview[0],
                    'exception_short' => $exceptionShort[0],
                    'exception' => $exceptionText[0],
                    'exception_truncated' => $exceptionText[1],
                    'fail_time' => (string)($row['fail_time'] ?? ''),
                ];
            }

            $queues = Db::name('failed_jobs')
                ->distinct(true)
                ->order('queue asc')
                ->column('queue');

            return $this->success('success', [
                'data' => $data,
                'total' => $total,
                'page' => $page,
                'rows' => $rows,
                'queues' => array_values(array_filter(array_map('strval', $queues))),
            ]);
        } catch (\Throwable $e) {
            return $this->error('失败任务读取失败：' . $e->getMessage());
        }
    }

    /**
     * 重新投递失败任务
     *
     * @return \think\Response
     */
    public function failedRetry()
    {
        $ids = $this->failedIds();
        if (empty($ids)) {
            return $this->error('请选择要重试的失败任务');
        }
        if (count($ids) > self::FAILED_BATCH_LIMIT) {
            return $this->error('单次最多重试 ' . self::FAILED_BATCH_LIMIT . ' 条');
        }

        try {
            $rows = Db::name('failed_jobs')->whereIn('id', $ids)->select()->toArray();
        } catch (\Throwable $e) {
            return $this->error('失败任务读取失败：' . $e->getMessage());
        }
        if (empty($rows)) {
            return $this->error('失败任务不存在或已被删除');
        }

        $retried = 0;
        $skipped = 0;
        foreach ($rows as $row) {
            $payload = $this->decodePayload((string)($row['payload'] ?? ''));
            if (empty($payload['job'])) {
                $skipped++;
                continue;
            }
            if (!isset($payload['data'])) {
                $payload['data'] = '';
            }
            // 重置尝试次数，避免重新投递后被 worker 立即判定超过最大尝试次数
            $payload['attempts'] = 0;
            // 清除已过期的执行截止时间，避免重投后立即被 worker 判定超时
            if (isset($payload['timeoutAt']) && (int)$payload['timeoutAt'] > 0 && (int)$payload['timeoutAt'] <= time()) {
                unset($payload['timeoutAt']);
            }
            // 补齐任务标识：Redis 连接器以载荷 id 判断 pushRaw 是否成功
            if (empty($payload['id'])) {
                $payload['id'] = md5(uniqid('', true));
            }

            $connection = trim((string)($row['connection'] ?? ''));
            if ($connection === '') {
                $connection = (string)config('queue.default', 'redis');
            }
            $queueName = trim((string)($row['queue'] ?? ''));
            if ($queueName === '') {
                $queueName = (string)config('queue.connections.' . $connection . '.queue', 'default');
            }

            try {
                $raw = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if ($raw === false) {
                    $skipped++;
                    continue;
                }
                $pushedId = QueueFacade::connection($connection)->pushRaw($raw, $queueName);
                if ($pushedId === null) {
                    $skipped++;
                    continue;
                }
                Db::name('failed_jobs')->where('id', (int)$row['id'])->delete();
                $retried++;
            } catch (\Throwable $e) {
                $skipped++;
                Log::error('[queue] retry failed job error: ' . $e->getMessage(), ['id' => $row['id']]);
            }
        }

        return $this->success('重试完成', [
            'retried' => $retried,
            'skipped' => $skipped,
        ]);
    }

    /**
     * 删除失败任务记录
     *
     * @return \think\Response
     */
    public function failedDelete()
    {
        $ids = $this->failedIds();
        if (empty($ids)) {
            return $this->error('请选择要删除的失败任务');
        }
        if (count($ids) > self::FAILED_BATCH_LIMIT) {
            return $this->error('单次最多删除 ' . self::FAILED_BATCH_LIMIT . ' 条');
        }

        try {
            $deleted = (int)Db::name('failed_jobs')->whereIn('id', $ids)->delete();
            return $this->success('删除成功', ['deleted' => $deleted]);
        } catch (\Throwable $e) {
            return $this->error('删除失败：' . $e->getMessage());
        }
    }

    /**
     * 读取在线 worker 心跳
     *
     * @param \Redis $redis Redis 连接
     * @param string $queueName 队列名
     * @param int $now 当前时间戳
     * @return array 在线进程信息
     */
    protected function readWorkers(\Redis $redis, string $queueName, int $now): array
    {
        $keys = $this->scanKeys($redis, 'queue:heartbeat:' . $queueName . ':*');
        $workers = [];

        foreach ($keys as $key) {
            $info = json_decode((string)$redis->get($key), true);
            if (!is_array($info)) {
                continue;
            }
            $time = (int)($info['time'] ?? 0);
            if ($time <= 0 || ($now - $time) > self::HEARTBEAT_TIMEOUT) {
                continue;
            }
            $workers[] = [
                'host' => (string)($info['host'] ?? ''),
                'pid' => (int)($info['pid'] ?? 0),
                'queue' => (string)($info['queue'] ?? $queueName),
                'time' => $time,
                'last_time' => date('Y-m-d H:i:s', $time),
                'ago' => max(0, $now - $time),
            ];
        }

        usort($workers, function (array $left, array $right): int {
            return $right['time'] <=> $left['time'];
        });

        return [
            'online' => count($workers),
            'total' => count($keys),
            'list' => $workers,
        ];
    }

    /**
     * 构造队列健康状态
     *
     * @param int $online 在线 worker 数
     * @param int $backlog 待处理 + 延迟任务数
     * @param int $failed24h 近 24 小时失败数
     * @return array 健康状态
     */
    protected function buildHealth(int $online, int $backlog, int $failed24h): array
    {
        $backlogWarning = max(1, (int)config('queue.monitor_backlog_warning', self::BACKLOG_WARNING_DEFAULT));
        $failedWarning = max(1, (int)config('queue.monitor_failed_warning', self::FAILED_WARNING_DEFAULT));

        if ($online <= 0) {
            return [
                'level' => 'critical',
                'message' => '未检测到在线的队列工作进程，任务可能不会被消费，请检查 queue:work 进程',
            ];
        }
        if ($backlog >= $backlogWarning) {
            return [
                'level' => 'warning',
                'message' => '当前待处理与延迟任务共 ' . $backlog . ' 条，已超过预警阈值 ' . $backlogWarning . ' 条',
            ];
        }
        if ($failed24h >= $failedWarning) {
            return [
                'level' => 'warning',
                'message' => '近 24 小时失败任务 ' . $failed24h . ' 条，已超过预警阈值 ' . $failedWarning . ' 条',
            ];
        }

        return [
            'level' => 'ok',
            'message' => '队列运行正常',
        ];
    }

    /**
     * 统计近 5 分钟处理量
     *
     * @param \Redis $redis Redis 连接
     * @param string $queueName 队列名
     * @param int $now 当前时间戳
     * @return int 处理量
     */
    protected function throughput(\Redis $redis, string $queueName, int $now): int
    {
        $keys = [];
        for ($i = 0; $i < 5; $i++) {
            $keys[] = 'queue:processed:' . $queueName . ':' . date('YmdHi', $now - $i * 60);
        }

        $total = 0;
        foreach ((array)$redis->mGet($keys) as $value) {
            $total += (int)$value;
        }

        return $total;
    }

    /**
     * 读取失败任务数量
     *
     * @return int[] [总数, 近 24 小时数量]
     */
    protected function failedCounts(): array
    {
        try {
            $total = (int)Db::name('failed_jobs')->count();
            $last24h = (int)Db::name('failed_jobs')
                ->where('fail_time', '>=', date('Y-m-d H:i:s', time() - 86400))
                ->count();
            return [$total, $last24h];
        } catch (\Throwable $e) {
            return [0, 0];
        }
    }

    /**
     * 格式化队列任务
     *
     * @param string $raw 原始载荷
     * @param string $state 任务状态
     * @param int $scoreTs 有序集合时间戳
     * @return array 任务信息
     */
    protected function formatJob(string $raw, string $state, int $scoreTs): array
    {
        $payload = $this->decodePayload($raw);
        $job = (string)($payload['job'] ?? '');
        $dataPreview = $this->truncateText($this->stringifyData($payload['data'] ?? ''), 200);
        $rawText = $this->truncateText($raw, 4000);

        return [
            'id' => (string)($payload['id'] ?? md5($raw)),
            'job' => $job,
            'job_name' => $this->resolveJobName($job, $payload),
            'data_preview' => $dataPreview[0],
            'attempts' => (int)($payload['attempts'] ?? 0),
            'max_tries' => $payload['maxTries'] ?? null,
            'state' => $state,
            'score_ts' => $scoreTs > 0 ? $scoreTs : null,
            'score_time' => $scoreTs > 0 ? date('Y-m-d H:i:s', $scoreTs) : null,
            'raw' => $rawText[0],
            'raw_truncated' => $rawText[1],
        ];
    }

    /**
     * 解析队列载荷
     *
     * @param string $raw 原始载荷
     * @return array 载荷数组
     */
    protected function decodePayload(string $raw): array
    {
        $payload = json_decode($raw, true);
        return is_array($payload) ? $payload : [];
    }

    /**
     * 提取任务类短名
     *
     * @param string $job 任务类
     * @param array $payload 队列载荷
     * @return string 任务短名
     */
    protected function resolveJobName(string $job, array $payload): string
    {
        if ($job === 'think\queue\CallQueuedHandler@call'
            && isset($payload['data'])
            && is_array($payload['data'])
            && !empty($payload['data']['commandName'])) {
            $job = (string)$payload['data']['commandName'];
        }

        $job = ltrim($job, '\\');
        $parts = explode('@', $job);
        $segments = explode('\\', $parts[0]);

        return (string)end($segments);
    }

    /**
     * 将任务参数转成字符串
     *
     * @param mixed $data 任务参数
     * @return string 字符串结果
     */
    protected function stringifyData($data): string
    {
        if (is_string($data)) {
            return $data;
        }
        if ($data === null) {
            return '';
        }

        $encoded = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $encoded === false ? '' : $encoded;
    }

    /**
     * 截断长文本
     *
     * @param string $text 原始文本
     * @param int $limit 最大长度
     * @return array [截断后的文本, 是否截断]
     */
    protected function truncateText(string $text, int $limit): array
    {
        $limit = max(0, $limit);
        if (mb_strlen($text, 'utf-8') <= $limit) {
            return [$text, false];
        }

        return [mb_substr($text, 0, $limit, 'utf-8') . '…', true];
    }

    /**
     * 规范化日期参数
     *
     * @param string $value 日期字符串
     * @return string Y-m-d 格式日期，非法时返回空字符串
     */
    protected function normalizeDate(string $value): string
    {
        if ($value === '') {
            return '';
        }

        $time = strtotime($value);
        return $time === false ? '' : date('Y-m-d', $time);
    }

    /**
     * 读取失败任务 ID
     *
     * @return int[] 失败任务 ID 集合
     */
    protected function failedIds(): array
    {
        $ids = input('ids/a', []);
        if (empty($ids)) {
            $single = (int)input('id', 0, 'intval');
            if ($single > 0) {
                $ids = [$single];
            }
        }

        $ids = array_map('intval', (array)$ids);
        $ids = array_filter($ids, function (int $id): bool {
            return $id > 0;
        });

        return array_values(array_unique($ids));
    }

    /**
     * 扫描 Redis Key
     *
     * @param \Redis $redis Redis 连接
     * @param string $pattern 匹配模式
     * @return string[] Key 集合
     */
    protected function scanKeys(\Redis $redis, string $pattern): array
    {
        $keys = [];
        $iterator = null;

        do {
            $batch = $redis->scan($iterator, $pattern, 100);
            if (is_array($batch)) {
                foreach ($batch as $key) {
                    $keys[] = $key;
                }
            }
        } while ($batch !== false && (int)$iterator > 0);

        return array_values(array_unique($keys));
    }

    /**
     * 统一有序集合返回结构
     *
     * @param array $rawList 原始返回
     * @return array member => score
     */
    protected function normalizeZsetResult(array $rawList): array
    {
        if (empty($rawList)) {
            return [];
        }

        // 兼容部分扩展返回 [member, score, member, score] 的平铺结构
        if (array_key_exists(0, $rawList)) {
            $entries = [];
            $count = count($rawList);
            for ($i = 0; $i < $count; $i += 2) {
                $member = (string)($rawList[$i] ?? '');
                if ($member !== '') {
                    $entries[$member] = (int)($rawList[$i + 1] ?? 0);
                }
            }
            return $entries;
        }

        $entries = [];
        foreach ($rawList as $member => $score) {
            $member = (string)$member;
            if ($member !== '') {
                $entries[$member] = (int)$score;
            }
        }

        return $entries;
    }

    /**
     * 获取当前队列名
     *
     * @return string 队列名
     */
    protected function queueName(): string
    {
        $name = (string)config('queue.connections.redis.queue', 'default');
        return $name !== '' ? $name : 'default';
    }

    /**
     * 构造 Redis 队列 Key
     *
     * @param string $queueName 队列名
     * @return string 队列 Key
     */
    protected function queueKey(string $queueName): string
    {
        return '{queues:' . $queueName . '}';
    }

    /**
     * 连接 Redis
     *
     * @return \Redis Redis 连接
     * @throws \Exception 扩展或配置缺失时抛出
     */
    protected function connRedis(): \Redis
    {
        if (!class_exists('Redis')) {
            throw new \Exception('Redis 扩展未加载');
        }

        $config = config('queue.connections.redis');
        if (empty($config) || !is_array($config)) {
            throw new \Exception('Redis 队列配置缺失');
        }

        $func = !empty($config['persistent']) ? 'pconnect' : 'connect';
        $client = new \Redis();
        $client->$func(
            (string)($config['host'] ?? '127.0.0.1'),
            (int)($config['port'] ?? 6379),
            (float)($config['timeout'] ?? 0)
        );

        if (!empty($config['password'])) {
            $client->auth((string)$config['password']);
        }
        if (!empty($config['select'])) {
            $client->select((int)$config['select']);
        }

        return $client;
    }
}
