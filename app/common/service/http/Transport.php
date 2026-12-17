<?php

namespace app\common\service\http;

use app\common\service\SslCaResolver;

/**
 * cURL 传输层
 *
 * 统一外呼的基础口径：超时、CA 证书、重定向策略、状态码与错误归一。
 * 只负责"把请求发出去并拿回结果"，不做业务重试、不解析响应体、不打印业务日志。
 *
 * 支持的 options：
 *   method            GET / POST，默认 GET
 *   headers           string[]，形如 "Content-Type: application/json"
 *   body              string，POST 原始请求体（不做表单编码）
 *   timeout           总超时（秒），默认 10
 *   timeout_ms        毫秒级总超时，>0 时优先于 timeout
 *   connect_timeout   连接超时（秒），默认 min(5, timeout)
 *   connect_timeout_ms 毫秒级连接超时，>0 时优先于 connect_timeout
 *   verify_ssl        是否校验证书，默认 true
 *   ca_file           指定 CA 包；为空时走 SslCaResolver 统一解析
 *   follow_redirects  是否跟随跳转，默认 false（避免把签名头带到第三方地址）
 *   max_redirects     最大跳转次数，默认 3
 *   ipv4_only         是否强制 IPv4，默认 false
 *   https_only        是否只允许 https（初始地址与跳转都限制），默认 false
 *   user_agent        为空则不下发 User-Agent
 *   max_bytes         响应体字节上限，超限中止；结果 exceeded=true
 *   on_chunk          流式写入回调，设置后不收集响应体（SSE/大文件下载）
 *   on_header         响应头回调，用于流式场景实时读取状态码
 */
final class Transport
{
    /**
     * 发起请求
     *
     * @param array $options 请求选项
     * @return Result
     */
    public static function send(array $options): Result
    {
        $url = trim((string)($options['url'] ?? ''));
        if ($url === '') {
            return Result::failure(0, '', 'URL 不能为空', 0, 0.0);
        }
        if (!function_exists('curl_init')) {
            return Result::failure(0, '', '服务器未启用 cURL 扩展', 0, 0.0);
        }

        $method = strtoupper(trim((string)($options['method'] ?? 'GET')));
        $timeout = max(1, (int)($options['timeout'] ?? 10));
        $timeoutMs = max(0, (int)($options['timeout_ms'] ?? 0));
        $connectTimeout = max(1, (int)($options['connect_timeout'] ?? min(5, $timeout)));
        $connectTimeoutMs = max(0, (int)($options['connect_timeout_ms'] ?? 0));
        $followRedirects = (bool)($options['follow_redirects'] ?? false);

        $curl = curl_init();
        $set = [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => $followRedirects,
            // 任何情况下都只允许 http/https，避免被诱导读取本地文件
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ];

        // 毫秒超时优先：扫码、定位这类主链路只有百毫秒级预算。
        // 亚秒超时必须配合 NOSIGNAL，否则部分环境下 cURL 会按秒向上取整。
        if ($timeoutMs > 0) {
            $set[CURLOPT_TIMEOUT_MS] = $timeoutMs;
            $set[CURLOPT_NOSIGNAL] = true;
        } else {
            $set[CURLOPT_TIMEOUT] = $timeout;
        }
        if ($connectTimeoutMs > 0) {
            $set[CURLOPT_CONNECTTIMEOUT_MS] = $connectTimeoutMs;
            $set[CURLOPT_NOSIGNAL] = true;
        } else {
            $set[CURLOPT_CONNECTTIMEOUT] = $connectTimeout;
        }

        if ($followRedirects) {
            $set[CURLOPT_MAXREDIRS] = max(0, (int)($options['max_redirects'] ?? 3));
        }

        if (!empty($options['ipv4_only'])) {
            $set[CURLOPT_IPRESOLVE] = CURL_IPRESOLVE_V4;
        }

        $userAgent = trim((string)($options['user_agent'] ?? ''));
        if ($userAgent !== '') {
            $set[CURLOPT_USERAGENT] = $userAgent;
        }

        $headers = array_values((array)($options['headers'] ?? []));
        if ($headers !== []) {
            $set[CURLOPT_HTTPHEADER] = $headers;
        }

        if ($method === 'HEAD') {
            $set[CURLOPT_NOBODY] = true;
        } elseif ($method === 'POST') {
            $set[CURLOPT_POST] = true;
            $set[CURLOPT_POSTFIELDS] = self::normalizeBody($options['body'] ?? '');
        } elseif ($method !== 'GET') {
            $set[CURLOPT_CUSTOMREQUEST] = $method;
            if (array_key_exists('body', $options)) {
                $set[CURLOPT_POSTFIELDS] = self::normalizeBody($options['body']);
            }
        }

        $maxBytes = max(0, (int)($options['max_bytes'] ?? 0));
        $onChunk = $options['on_chunk'] ?? null;
        $onHeader = $options['on_header'] ?? null;
        $collected = '';
        $exceeded = false;
        $headerLines = [];

        $set[CURLOPT_HEADERFUNCTION] = function ($handle, $line) use (&$headerLines, $onHeader) {
            $headerLines[] = $line;
            if (is_callable($onHeader)) {
                $onHeader($handle, $line);
            }

            return strlen($line);
        };

        if (is_callable($onChunk)) {
            $set[CURLOPT_WRITEFUNCTION] = $onChunk;
        } elseif ($maxBytes > 0) {
            $set[CURLOPT_MAXFILESIZE] = $maxBytes;
            // 写入回调按实际字节数二次截断：Content-Length 可能缺失或撒谎
            $set[CURLOPT_WRITEFUNCTION] = function ($handle, $chunk) use (&$collected, &$exceeded, $maxBytes) {
                if (strlen($collected) + strlen($chunk) > $maxBytes) {
                    $exceeded = true;

                    return 0;
                }
                $collected .= $chunk;

                return strlen($chunk);
            };
        }

        if (!empty($options['https_only'])) {
            $set[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
            $set[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTPS;
        }

        curl_setopt_array($curl, $set);
        self::applySslOptions($curl, $options);

        $startedAt = microtime(true);
        $body = curl_exec($curl);
        $errno = (int)curl_errno($curl);
        $error = (string)curl_error($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $contentType = (string)curl_getinfo($curl, CURLINFO_CONTENT_TYPE);
        $redirectUrl = (string)curl_getinfo($curl, CURLINFO_REDIRECT_URL);
        curl_close($curl);
        $cost = round((microtime(true) - $startedAt) * 1000, 1);

        if ($body !== false) {
            if (is_callable($onChunk)) {
                // 流式模式下响应体已交给回调，不再重复收集
                $body = '';
            } elseif ($maxBytes > 0) {
                $body = $collected;
            }
        }

        if ($body === false) {
            if ($errno === 0) {
                $errno = -1;
            }
            $result = Result::failure($status, '', $error !== '' ? $error : 'cURL 请求失败', $errno, $cost);
        } else {
            $body = (string)$body;
            if ($errno !== 0) {
                $result = Result::failure($status, $body, $error !== '' ? $error : ('cURL error ' . $errno), $errno, $cost);
            } elseif ($status < 200 || $status >= 300) {
                $result = Result::failure($status, $body, 'HTTP ' . $status, 0, $cost);
            } else {
                $result = Result::success($status, $body, $cost);
            }
        }

        $result->contentType = $contentType;
        $result->headers = $headerLines;
        $result->redirectUrl = $redirectUrl;
        $result->exceeded = $exceeded;

        return $result;
    }

    /**
     * 请求体归一
     *
     * 数组按原样交给 CURLOPT_POSTFIELDS（cURL 会编码成 multipart/form-data），
     * 与历史实现直接传数组的行为一致；其余统一转字符串。
     *
     * @param mixed $body 请求体
     * @return array|string
     */
    private static function normalizeBody($body)
    {
        return is_array($body) ? $body : (string)$body;
    }

    /**
     * 证书校验选项
     *
     * 要求校验但找不到 CA 包时保持校验开启（交给系统证书库），
     * 不静默降级为关闭校验——否则调用方会误以为链路仍然安全。
     *
     * @param resource|\CurlHandle $curl    cURL 句柄
     * @param array                $options 请求选项
     * @return void
     */
    private static function applySslOptions($curl, array $options): void
    {
        if (!(bool)($options['verify_ssl'] ?? true)) {
            curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, false);

            return;
        }

        $caFile = trim((string)($options['ca_file'] ?? ''));
        if ($caFile === '') {
            $caFile = (new SslCaResolver())->resolve();
        }

        curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, 2);
        if ($caFile !== '') {
            curl_setopt($curl, CURLOPT_CAINFO, $caFile);
        }
    }
}
