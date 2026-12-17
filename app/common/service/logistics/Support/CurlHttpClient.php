<?php

namespace app\common\service\logistics\Support;

use app\common\service\http\Transport;
use app\common\service\logistics\Contract\HttpClientInterface;

/**
 * 基于统一传输层的表单 POST 客户端，返回结构化结果便于区分网络/HTTP 错误。
 */
final class CurlHttpClient implements HttpClientInterface
{
    public function postForm(string $url, array $data, bool $verifySsl = true): array
    {
        $http = Transport::send([
            'url' => $url,
            'method' => 'POST',
            'body' => http_build_query($data),
            'connect_timeout' => 5,
            'timeout' => 10,
            'follow_redirects' => true,
            'max_redirects' => 3,
            'https_only' => true,
            'ipv4_only' => true,
            'user_agent' => 'MuuCmf-Logistics/1.0',
            'verify_ssl' => $verifySsl,
        ]);

        if ($http->errno !== 0 || $http->status === 0) {
            return [
                'ok' => false,
                'body' => '',
                'error' => $http->error !== '' ? $http->error : 'network error',
                'http_code' => $http->status,
            ];
        }
        if ($http->status >= 400) {
            return [
                'ok' => false,
                'body' => $http->body,
                'error' => 'HTTP ' . $http->status,
                'http_code' => $http->status,
            ];
        }

        return ['ok' => true, 'body' => $http->body, 'error' => '', 'http_code' => $http->status];
    }
}
