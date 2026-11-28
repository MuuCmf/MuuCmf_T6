<?php

namespace app\common\service\logistics\Contract;

/**
 * 快递服务商 HTTP 客户端契约
 *
 * 独立出 HTTP 层后，服务商请求可以在测试中替换为假客户端，
 * 不需要真实访问第三方接口。
 */
interface HttpClientInterface
{
    /**
     * 发送 application/x-www-form-urlencoded POST
     *
     * @return array{ok:bool,body:string,error:string,http_code:int}
     */
    public function postForm(string $url, array $data, bool $verifySsl = true): array;
}
