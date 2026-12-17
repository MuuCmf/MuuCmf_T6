<?php

namespace app\common\service\http;

/**
 * HTTP 外呼结果
 *
 * 只描述传输层事实：ok = 请求发完且状态码 2xx。
 * 业务是否成功由调用方解析 body 判断，本类不做 JSON 解析，避免把不同接口的
 * 成功约定（code=0 / success=true / errcode）强行塞进传输层。
 */
final class Result
{
    /** @var bool 传输成功且状态码 2xx */
    public $ok;

    /** @var int HTTP 状态码；传输失败且未拿到响应时为 0 */
    public $status;

    /** @var string 响应正文 */
    public $body;

    /** @var string 失败原因；成功时为空串 */
    public $error;

    /** @var int cURL errno；非传输错误为 0 */
    public $errno;

    /** @var string 响应 Content-Type；未返回时为空串 */
    public $contentType = '';

    /** @var array 原始响应头行（含状态行，按到达顺序） */
    public $headers = [];

    /** @var string 未跟随跳转时的 Location 绝对地址；无跳转为空串 */
    public $redirectUrl = '';

    /** @var bool 响应体是否因超过 max_bytes 被截断 */
    public $exceeded = false;

    /** @var float 耗时（毫秒） */
    public $milliseconds;

    /**
     * @param bool   $ok           是否成功
     * @param int    $status       HTTP 状态码
     * @param string $body         响应正文
     * @param string $error        失败原因
     * @param int    $errno        cURL errno
     * @param float  $milliseconds 耗时（毫秒）
     */
    public function __construct(bool $ok, int $status, string $body, string $error, int $errno, float $milliseconds)
    {
        $this->ok = $ok;
        $this->status = $status;
        $this->body = $body;
        $this->error = $error;
        $this->errno = $errno;
        $this->milliseconds = $milliseconds;
    }

    /**
     * 成功结果
     *
     * @param int    $status       HTTP 状态码
     * @param string $body         响应正文
     * @param float  $milliseconds 耗时（毫秒）
     * @return self
     */
    public static function success(int $status, string $body, float $milliseconds): self
    {
        return new self(true, $status, $body, '', 0, $milliseconds);
    }

    /**
     * 失败结果
     *
     * @param int    $status       HTTP 状态码
     * @param string $body         响应正文（可能为空）
     * @param string $error        失败原因
     * @param int    $errno        cURL errno
     * @param float  $milliseconds 耗时（毫秒）
     * @return self
     */
    public static function failure(int $status, string $body, string $error, int $errno, float $milliseconds): self
    {
        return new self(false, $status, $body, $error, $errno, $milliseconds);
    }
}
