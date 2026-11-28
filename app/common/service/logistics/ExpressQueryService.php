<?php

namespace app\common\service\logistics;

use app\common\service\logistics\Contract\ExpressProviderInterface;
use app\common\service\logistics\Provider\KdniaoProvider;
use think\facade\Cache;

/**
 * 快递查询服务：统一处理缓存、节流、每日额度与结果格式化。
 *
 * 订单逻辑只负责取订单和店铺配置，服务商协议交给 Provider，
 * 新增服务商时无需改动缓存/限流逻辑。
 */
final class ExpressQueryService
{
    private const CACHE_TTL = 300;
    private const EMPTY_TTL = 60;
    private const FAIL_TTL = 30;
    private const THROTTLE_SECONDS = 15;
    private const FORCE_THROTTLE_SECONDS = 3;
    private const DAILY_LIMIT = 500;

    private ExpressProviderInterface $provider;

    public function __construct(?ExpressProviderInterface $provider = null)
    {
        $this->provider = $provider ?: new KdniaoProvider();
    }

    /**
     * @param array $order          已格式化的订单数据（需含 shopid/order_no/logistic/address_info）
     * @param array $logisticConfig 店铺物流配置（logistic_id/logistic_key/switch/api_url）
     * @param bool  $force          是否跳过结果缓存（后台人工刷新）
     * @return array 保持前端现有的快递鸟字段结构，附带 error_type 供接口层映射文案
     */
    public function query(array $order, array $logisticConfig, bool $force = false): array
    {
        $logistic = $this->toArray($order['logistic'] ?? []);
        $shipperCode = trim((string)($logistic['ShipperCode'] ?? ''));
        $logisticCode = trim((string)($logistic['LogisticCode'] ?? ''));

        if ($shipperCode === '' || $logisticCode === '') {
            return $this->failure('missing_waybill', '该订单暂无物流信息');
        }

        $credentials = $this->resolveCredentials($logisticConfig);
        if ($credentials === null) {
            return $this->failure('missing_credentials', '商家未配置物流查询服务');
        }

        $requestType = $credentials['request_type'];
        $accountKey = $this->provider->accountKey($credentials);
        $waybillKey = md5($shipperCode . '|' . $logisticCode);
        $cacheKey = 'logistics_' . $this->provider->name() . '_' . $accountKey . '_' . $requestType . '_' . $waybillKey;

        if (!$force) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                return $cached;
            }
        }

        $lockKey = 'logistics_lock_' . ($force ? 'force_' : '') . $accountKey . '_' . $waybillKey;
        if (Cache::get($lockKey)) {
            return $this->failure('throttled', '查询过于频繁，请稍后再试');
        }
        Cache::set($lockKey, 1, $force ? self::FORCE_THROTTLE_SECONDS : self::THROTTLE_SECONDS);

        if ($requestType === '1002') {
            $quotaKey = 'logistics_quota_' . $accountKey . '_' . date('Ymd');
            $used = (int)Cache::get($quotaKey, 0);
            if ($used >= self::DAILY_LIMIT) {
                return $this->failure('quota_exceeded', '今日物流查询次数已达上限，请明日再试');
            }
            Cache::set($quotaKey, $used + 1, max(60, strtotime('tomorrow') - time()));
        }

        $address = $this->toArray($order['address_info'] ?? []);
        $result = $this->provider->query($credentials, [
            'shipper_code'  => $shipperCode,
            'logistic_code' => $logisticCode,
        ], [
            'shopid'   => $order['shopid'] ?? 0,
            'order_no' => $order['order_no'] ?? '',
            'phone'    => $address['phone'] ?? ($order['phone'] ?? ''),
        ]);

        $success = !empty($result['success']);
        $data = $success
            ? $this->formatSuccess($order, $shipperCode, $logisticCode, $result)
            : $this->failure((string)($result['error_type'] ?? 'provider_failed'), (string)($result['reason'] ?? '暂无物流信息'));

        if (!$success) {
            $ttl = self::FAIL_TTL;
        } else {
            $ttl = !empty($result['traces']) ? self::CACHE_TTL : self::EMPTY_TTL;
        }
        Cache::set($cacheKey, $data, $ttl);

        return $data;
    }

    private function resolveCredentials(array $config): ?array
    {
        $ebusinessId = trim((string)($config['logistic_id'] ?? ''));
        $apiKey = trim((string)($config['logistic_key'] ?? ''));
        if ($ebusinessId === '' || $apiKey === '') {
            return null;
        }

        return [
            'ebusiness_id' => $ebusinessId,
            'api_key'      => $apiKey,
            'request_type' => ((int)($config['switch'] ?? 0) === 1) ? '8001' : '1002',
            'api_url'      => (string)($config['api_url'] ?? ''),
        ];
    }

    private function formatSuccess(array $order, string $shipperCode, string $logisticCode, array $result): array
    {
        $traces = [];
        $source = is_array($result['traces'] ?? null) ? $result['traces'] : [];
        foreach (array_reverse($source) as $trace) {
            $traces[] = [
                'AcceptTime'    => (string)($trace['time'] ?? ''),
                'AcceptStation' => (string)($trace['station'] ?? ''),
                'Remark'        => (string)($trace['remark'] ?? ''),
            ];
        }

        return [
            'Success'      => true,
            'State'        => $result['state'] ?? '',
            'Traces'       => $traces,
            'Reason'       => '',
            'OrderCode'    => (string)($order['order_no'] ?? ''),
            'ShipperCode'  => $shipperCode,
            'ShipperName'  => $this->provider->shipperName($shipperCode),
            'LogisticCode' => $logisticCode,
            'error_type'   => '',
        ];
    }

    private function failure(string $errorType, string $reason): array
    {
        return [
            'Success'    => false,
            'Reason'     => $reason,
            'error_type' => $errorType,
        ];
    }

    private function toArray($value): array
    {
        if (is_array($value)) {
            return $value;
        }
        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);
            return is_array($decoded) ? $decoded : [];
        }
        return [];
    }
}
