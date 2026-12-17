<?php

namespace app\common\service\http;

/**
 * HTTP 外呼门面
 *
 * 三类最常用请求的入口，内部统一走 Transport；需要更细的 cURL 选项时直接放在
 * $options 里（同名键会覆盖门面默认值）。
 *
 * 本类不做响应解析：JSON 由调用方 json_decode($result->body, true)，
 * 因为各接口的成功标志并不统一，传输层不该替业务判断。
 *
 * 本类也不做 SSRF 校验：接口地址通常由后台配置。若地址来自用户输入或第三方
 * 数据，请先调用 SsrfGuard::assertSafeUrl()，并在跟随跳转时逐跳校验。
 */
final class HttpClient
{
    /**
     * GET，默认带 Accept: application/json
     *
     * @param string $url     目标地址
     * @param array  $headers 额外请求头
     * @param array  $options Transport 选项
     * @return Result
     */
    public static function getJson(string $url, array $headers = [], array $options = []): Result
    {
        $headers = self::withHeader($headers, 'Accept', 'application/json');
        $options = array_merge(['url' => $url, 'method' => 'GET', 'headers' => $headers], $options);

        return Transport::send($options);
    }

    /**
     * POST JSON：字符串按原样发送（签名场景），数组自动编码
     *
     * 字符串透传很重要：webhook 的签名是对"原始 body"做的，
     * 二次编码或重排字段都会让接收方验签失败。
     *
     * @param string       $url     目标地址
     * @param string|array $payload 请求体
     * @param array        $headers 额外请求头
     * @param array        $options Transport 选项
     * @return Result
     */
    public static function postJson(string $url, $payload, array $headers = [], array $options = []): Result
    {
        if (is_string($payload)) {
            $body = $payload;
        } else {
            $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($body === false) {
                return Result::failure(0, '', '请求体 JSON 编码失败：' . json_last_error_msg(), 0, 0.0);
            }
        }

        $headers = self::withHeader($headers, 'Content-Type', 'application/json');
        $options = array_merge([
            'url' => $url,
            'method' => 'POST',
            'headers' => $headers,
            'body' => $body,
        ], $options);

        return Transport::send($options);
    }

    /**
     * POST 表单（application/x-www-form-urlencoded）
     *
     * @param string $url     目标地址
     * @param array  $data    表单字段
     * @param array  $headers 额外请求头
     * @param array  $options Transport 选项
     * @return Result
     */
    public static function postForm(string $url, array $data, array $headers = [], array $options = []): Result
    {
        $headers = self::withHeader($headers, 'Content-Type', 'application/x-www-form-urlencoded');
        $options = array_merge([
            'url' => $url,
            'method' => 'POST',
            'headers' => $headers,
            'body' => http_build_query($data),
        ], $options);

        return Transport::send($options);
    }

    /**
     * 仅当调用方未显式提供该请求头时补默认值，避免重复下发
     *
     * @param array  $headers 现有请求头
     * @param string $name    头名称
     * @param string $value   默认值
     * @return array
     */
    private static function withHeader(array $headers, string $name, string $value): array
    {
        foreach ($headers as $header) {
            if (stripos(trim((string)$header), $name . ':') === 0) {
                return $headers;
            }
        }
        $headers[] = $name . ': ' . $value;

        return $headers;
    }
}
