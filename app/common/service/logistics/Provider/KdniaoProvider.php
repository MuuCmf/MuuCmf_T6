<?php

namespace app\common\service\logistics\Provider;

use app\common\service\logistics\Contract\ExpressProviderInterface;
use app\common\service\logistics\Contract\HttpClientInterface;
use app\common\service\logistics\Support\CurlHttpClient;
use app\common\service\logistics\Support\ShipperCatalog;
use think\facade\Log;

/**
 * 快递鸟即时查询（1002/8001）实现。
 *
 * 仅负责协议细节：接口地址、签名、参数字段、响应映射；
 * 缓存、限流、额度、日志上下文由 ExpressQueryService 统一处理。
 */
final class KdniaoProvider implements ExpressProviderInterface
{
    private const DEFAULT_API_URL = 'https://api.kdniao.com/api/dist';

    /** 官方文档：CustomerName 仅这些快递必填（收件人手机号后四位） */
    private const CUSTOMER_NAME_REQUIRED = ['SF', 'ZTO', 'KYSY'];

    private HttpClientInterface $http;

    public function __construct(?HttpClientInterface $http = null)
    {
        $this->http = $http ?: new CurlHttpClient();
    }

    public function name(): string
    {
        return 'kdniao';
    }

    public function accountKey(array $credentials): string
    {
        return md5((string)($credentials['ebusiness_id'] ?? ''));
    }

    public function shipperName(string $shipperCode): string
    {
        return ShipperCatalog::name($shipperCode);
    }

    public function supportsShipper(string $shipperCode): bool
    {
        // 只做格式校验：目录外编码可能仍被快递鸟支持（如 ERP 回传），不能按本地目录硬拦截
        return ShipperCatalog::isWellFormed($shipperCode);
    }

    /**
     * 签名：MD5(请求内容未编码 + APIKey) 后 Base64，URL 编码由表单提交完成一次。
     */
    public static function sign(string $requestData, string $apiKey): string
    {
        return base64_encode(md5($requestData . $apiKey));
    }

    public function query(array $credentials, array $package, array $context = []): array
    {
        $shipperCode = (string)($package['shipper_code'] ?? '');
        $logisticCode = (string)($package['logistic_code'] ?? '');
        $requestType = (string)($credentials['request_type'] ?? '1002');
        $ebusinessId = (string)($credentials['ebusiness_id'] ?? '');
        $apiKey = (string)($credentials['api_key'] ?? '');
        $apiUrl = $this->resolveApiUrl($credentials);

        $customerName = '';
        if (in_array($shipperCode, self::CUSTOMER_NAME_REQUIRED, true)) {
            $customerName = substr((string)($context['phone'] ?? ''), -4);
        }

        $requestData = json_encode([
            'OrderCode'    => (string)($context['order_no'] ?? ''),
            'CustomerName' => $customerName,
            'ShipperCode'  => $shipperCode,
            'LogisticCode' => $logisticCode,
        ], JSON_UNESCAPED_UNICODE) ?: '{}';

        $logContext = [
            'shopid'        => $context['shopid'] ?? 0,
            'order_no'      => $context['order_no'] ?? '',
            'shipper'       => $shipperCode,
            'logistic_code' => $logisticCode,
            'request_type'  => $requestType,
            'api_url'       => $apiUrl,
        ];

        $response = $this->http->postForm($apiUrl, [
            'EBusinessID' => $ebusinessId,
            'RequestType' => $requestType,
            'RequestData' => $requestData,
            'DataType'    => '2',
            'DataSign'    => self::sign($requestData, $apiKey),
        ], true);

        if (empty($response['ok'])) {
            Log::error('kdniao logistic request failed ' . $this->encodeLog(
                $logContext + ['error' => (string)($response['error'] ?? '')]
            ));
            return $this->failure('network_error', '物流查询服务异常，请稍后重试');
        }

        $raw = (string)($response['body'] ?? '');
        $json = json_decode($raw, true);
        if (!is_array($json)) {
            Log::error('kdniao logistic response invalid ' . $this->encodeLog(
                $logContext + ['response' => substr($raw, 0, 200)]
            ));
            return $this->failure('invalid_response', '物流查询服务返回异常，请稍后重试');
        }

        if (empty($json['Success'])) {
            $reason = trim((string)($json['Reason'] ?? ''));
            // 快递鸟对「已发货但尚无轨迹」返回 Success=false 且 Reason 为 null/空，
            // 也可能返回「暂无轨迹信息」等提示，属于空态而非服务故障，需与真实失败区分。
            $isNoTrace = empty($json['Traces'])
                && ($reason === '' || preg_match('/暂无|无轨迹|无物流|没有轨迹/u', $reason) === 1);
            if ($isNoTrace) {
                Log::info('kdniao logistic no trace ' . $this->encodeLog($logContext));
                return $this->failure('no_trace', '暂无物流信息');
            }

            Log::warning('kdniao logistic query failed ' . $this->encodeLog(
                $logContext + ['reason' => $reason]
            ));
            return $this->failure('provider_failed', $reason !== '' ? $reason : '暂无物流信息');
        }

        $traces = [];
        foreach ((array)($json['Traces'] ?? []) as $trace) {
            if (!is_array($trace)) {
                continue;
            }
            $traces[] = [
                'time'    => (string)($trace['AcceptTime'] ?? ''),
                'station' => (string)($trace['AcceptStation'] ?? ''),
                'remark'  => (string)($trace['Remark'] ?? ''),
            ];
        }

        return [
            'success'    => true,
            'state'      => $json['State'] ?? '',
            'traces'     => $traces,
            'reason'     => '',
            'error_type' => '',
        ];
    }

    /**
     * 仅允许 https + 快递鸟域名，避免配置成任意地址造成 SSRF。
     */
    private function resolveApiUrl(array $credentials): string
    {
        $url = trim((string)($credentials['api_url'] ?? ''));
        if ($url === '') {
            return self::DEFAULT_API_URL;
        }

        $parts = parse_url($url);
        if (!is_array($parts)) {
            Log::warning('kdniao invalid api_url ignored: ' . $url);
            return self::DEFAULT_API_URL;
        }

        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = strtolower((string)($parts['host'] ?? ''));
        $allowedHost = $host === 'api.kdniao.com'
            || str_ends_with($host, '.kdniao.com')
            || str_ends_with($host, '.kdniao.cn');

        if ($scheme !== 'https' || !$allowedHost) {
            Log::warning('kdniao invalid api_url ignored: ' . $url);
            return self::DEFAULT_API_URL;
        }

        return $url;
    }

    private function failure(string $errorType, string $reason): array
    {
        return [
            'success'    => false,
            'state'      => '',
            'traces'     => [],
            'reason'     => $reason,
            'error_type' => $errorType,
        ];
    }

    private function encodeLog(array $context): string
    {
        return json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
