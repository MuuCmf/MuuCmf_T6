<?php

namespace app\common\service\logistics\Support;

use app\common\service\logistics\Contract\HttpClientInterface;
use app\common\service\SslCaResolver;
use think\facade\Log;

/**
 * 基于 curl 的表单 POST 客户端，返回结构化结果便于区分网络/HTTP 错误。
 */
final class CurlHttpClient implements HttpClientInterface
{
    public function postForm(string $url, array $data, bool $verifySsl = true): array
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($data),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_FOLLOWLOCATION  => true,
            CURLOPT_MAXREDIRS       => 3,
            CURLOPT_PROTOCOLS       => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_IPRESOLVE       => CURL_IPRESOLVE_V4,
            CURLOPT_USERAGENT       => 'MuuCmf-Logistics/1.0',
        ]);

        $this->applySslOptions($curl, $verifySsl);

        $body = curl_exec($curl);
        $errno = curl_errno($curl);
        $error = curl_error($curl);
        $httpCode = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        if ($errno || $body === false) {
            return ['ok' => false, 'body' => '', 'error' => $error ?: 'network error', 'http_code' => $httpCode];
        }
        if ($httpCode >= 400) {
            return ['ok' => false, 'body' => (string)$body, 'error' => 'HTTP ' . $httpCode, 'http_code' => $httpCode];
        }

        return ['ok' => true, 'body' => (string)$body, 'error' => '', 'http_code' => $httpCode];
    }

    /**
     * @param resource|\CurlHandle $curl
     */
    private function applySslOptions($curl, bool $verifySsl): void
    {
        if (!$verifySsl) {
            curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, false);
            return;
        }

        $caFile = (new SslCaResolver())->resolve();
        if ($caFile === '') {
            Log::warning('logistics curl ssl verify requested but CA bundle not found');
            curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, false);
            return;
        }

        curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($curl, CURLOPT_CAINFO, $caFile);
    }
}
