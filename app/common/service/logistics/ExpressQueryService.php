<?php

namespace app\common\service\logistics;

use app\common\service\logistics\Contract\ExpressProviderInterface;
use app\common\service\logistics\Provider\KdniaoProvider;
use think\facade\Cache;
use think\facade\Log;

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
        // 统一大写并做格式校验，避免小写/非法编码消耗第三方额度（目录外合法编码放行）
        $shipperCode = strtoupper(trim((string)($logistic['ShipperCode'] ?? '')));
        $logisticCode = trim((string)($logistic['LogisticCode'] ?? ''));

        if ($shipperCode === '' || $logisticCode === '') {
            return $this->failure('missing_waybill', '该订单暂无物流信息');
        }
        if (!$this->provider->supportsShipper($shipperCode)) {
            return $this->failure('invalid_shipper', '快递公司编码无效，请核对发货信息');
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
                // 缓存按运单共享，订单号属于当前订单，命中后必须刷新
                if (!empty($cached['Success'])) {
                    $cached['OrderCode'] = (string)($order['order_no'] ?? '');
                }
                return $cached;
            }
        }

        // 先校验额度：额度耗尽时不写节流锁，避免误提示“查询过于频繁”
        $quotaKey = null;
        $quotaTtl = max(60, strtotime('tomorrow') - time());
        if ($requestType === '1002') {
            $quotaKey = 'logistics_quota_' . $accountKey . '_' . date('Ymd');
            // 当日键首次创建即带过期时间，避免后续自增把键变成永久键
            $used = Cache::get($quotaKey);
            if ($used === null) {
                Cache::set($quotaKey, 0, $quotaTtl);
                $used = 0;
            }
            if ((int)$used >= self::DAILY_LIMIT) {
                return $this->failure('quota_exceeded', '今日物流查询次数已达上限，请明日再试');
            }
        }

        $lockKey = 'logistics_lock_' . ($force ? 'force_' : '') . $accountKey . '_' . $waybillKey;
        if (Cache::get($lockKey)) {
            return $this->failure('throttled', '查询过于频繁，请稍后再试');
        }
        Cache::set($lockKey, 1, $force ? self::FORCE_THROTTLE_SECONDS : self::THROTTLE_SECONDS);

        if ($quotaKey !== null) {
            // 原子自增，避免并发下「读取-写回」丢计数导致超额请求第三方
            $used = Cache::store()->inc($quotaKey);
            if ($used === false) {
                // 驱动不支持自增时回退（软限额，仅极小并发窗口存在误差）
                $used = (int)Cache::get($quotaKey, 0) + 1;
                Cache::set($quotaKey, $used, $quotaTtl);
            }
            if ((int)$used > self::DAILY_LIMIT) {
                // 并发窗口内越过上限：移除本次节流锁，让后续请求按「额度耗尽」提示而非「查询过于频繁」
                Cache::delete($lockKey);
                return $this->failure('quota_exceeded', '今日物流查询次数已达上限，请明日再试');
            }
        }

        $address = $this->toArray($order['address_info'] ?? []);
        try {
            $result = $this->provider->query($credentials, [
                'shipper_code'  => $shipperCode,
                'logistic_code' => $logisticCode,
            ], [
                'shopid'   => $order['shopid'] ?? 0,
                'order_no' => $order['order_no'] ?? '',
                'phone'    => $address['phone'] ?? ($order['phone'] ?? ''),
            ]);
        } catch (\Throwable $e) {
            // 服务商实现异常兜底：转为类型化失败，避免接口层 500 且丢失可读原因
            Log::error('logistics provider exception ' . (json_encode([
                'shopid'        => $order['shopid'] ?? 0,
                'order_no'      => $order['order_no'] ?? '',
                'shipper'       => $shipperCode,
                'logistic_code' => $logisticCode,
                'request_type'  => $requestType,
                'error'         => $e->getMessage(),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}'));
            $result = [
                'success'    => false,
                'error_type' => 'network_error',
                'reason'     => '物流查询服务异常，请稍后重试',
            ];
        }

        $success = !empty($result['success']);
        $data = $success
            ? $this->formatSuccess($order, $logistic, $shipperCode, $logisticCode, $result)
            : $this->failure((string)($result['error_type'] ?? 'provider_failed'), (string)($result['reason'] ?? '暂无物流信息'));

        if ($success) {
            $ttl = !empty($result['traces']) ? self::CACHE_TTL : self::EMPTY_TTL;
        } elseif (($data['error_type'] ?? '') === 'no_trace') {
            // 空态（已发货但暂无轨迹）与成功无轨迹同口径缓存，避免短时间内反复请求第三方
            $ttl = self::EMPTY_TTL;
        } else {
            $ttl = self::FAIL_TTL;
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

    private function formatSuccess(array $order, array $logistic, string $shipperCode, string $logisticCode, array $result): array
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

        // 目录外编码没有本地名称时，回退发货时写入的名称（如 ERP 回传的物流公司名）
        $shipperName = $this->provider->shipperName($shipperCode);
        if ($shipperName === '') {
            $shipperName = trim((string)($logistic['ShipperName'] ?? ''));
        }

        return [
            'Success'      => true,
            'State'        => $result['state'] ?? '',
            'Traces'       => $traces,
            'Reason'       => '',
            'OrderCode'    => (string)($order['order_no'] ?? ''),
            'ShipperCode'  => $shipperCode,
            'ShipperName'  => $shipperName,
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
