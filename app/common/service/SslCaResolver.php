<?php

namespace app\common\service;

/**
 * HTTPS 外呼用的 CA 证书包解析（框架级通用）
 *
 * 统一口径：**php.ini 配置优先，其次项目内置，最后交给系统证书库**。
 *
 * 1. `curl.cainfo` / `openssl.cafile` —— 运维已显式配置时以它为准；
 * 2. 项目内置 `php_server/extend/ssl/cacert.pem` —— Windows 版 PHP 默认不带根证书，
 *    `php.ini` 里两处常是 `no value`，不给内置包就会以
 *    `SSL certificate problem: unable to get local issuer certificate`（curl errno 60）整体失败；
 * 3. `/etc/ssl/certs/ca-certificates.crt` 等系统位置 —— Linux 生产机通常命中这里。
 *
 * 找不到任何可用文件时返回空串，由调用方决定"记日志 / 交系统 CA / 报错"，本类不擅自降级：
 * 静默关闭 `CURLOPT_SSL_VERIFYPEER` 会让调用方误以为安全，请求里的 key、签名都可能被中间人拿到。
 *
 * 历史说明：本类原放在物流模块的 Support 命名空间下，因做的是通用的事，已上移到框架
 * 根命名空间；旧位置的同名类**已删除**（唯一调用方 logistics\Support\CurlHttpClient 已
 * 显式 `use` 本类）。新代码不要再另建同类实现。
 */
final class SslCaResolver
{
    /** 项目内置 CA 包（相对项目根目录） */
    const BUNDLED_RELATIVE = 'extend/ssl/cacert.pem';

    /** @var string|null 进程内缓存解析结果（null 表示尚未解析） */
    private static $resolved = null;

    /** @var string[]|null 本次解析尝试过的路径，排障用 */
    private static $tried = null;

    /**
     * 解析可用的 CA 证书包路径
     *
     * @return string 绝对路径；没有可用文件时返回空串
     */
    public function resolve(): string
    {
        if (self::$resolved !== null) {
            return self::$resolved;
        }

        $tried = [];
        foreach ($this->candidates() as $file) {
            if ($file === '') {
                continue;
            }
            // 统一成 / 分隔，Windows 下日志和排障输出更整齐，也与返回的路径口径一致
            $tried[] = str_replace('\\', '/', $file);
            // ini 给的路径可能落在 open_basedir 之外，is_file() 会告警并被框架错误处理器
            // 转成异常，因此探测阶段抑制告警（与 app/common.php 中 curl_request() 的口径一致）
            if (@is_file($file)) {
                self::$resolved = str_replace('\\', '/', $file);
                self::$tried    = $tried;

                return self::$resolved;
            }
        }

        self::$resolved = '';
        self::$tried    = $tried;

        return '';
    }

    /**
     * 只取项目内置包（存在时），供"必须用仓库自带证书"的场景
     */
    public function bundled(): string
    {
        $file = $this->root() . str_replace('/', DIRECTORY_SEPARATOR, self::BUNDLED_RELATIVE);

        return @is_file($file) ? str_replace('\\', '/', $file) : '';
    }

    /**
     * 候选路径（按优先级），排障时可直接打印
     * @return string[]
     */
    public function candidates(): array
    {
        return array_merge(
            [
                (string) ini_get('curl.cainfo'),
                (string) ini_get('openssl.cafile'),
                $this->root() . str_replace('/', DIRECTORY_SEPARATOR, self::BUNDLED_RELATIVE),
            ],
            [
                '/etc/ssl/certs/ca-certificates.crt', // Debian / Ubuntu
                '/etc/pki/tls/certs/ca-bundle.crt',   // CentOS / RHEL
                '/etc/ssl/cert.pem',                  // macOS / Alpine
            ]
        );
    }

    /**
     * 本次解析实际尝试过的路径（失败时用于定位"到底找过哪里"）
     * @return string[]
     */
    public function tried(): array
    {
        $this->resolve();

        return self::$tried ?: [];
    }

    /**
     * 清空进程内缓存（部署新证书或测试时用）
     */
    public static function forget(): void
    {
        self::$resolved = null;
        self::$tried    = null;
    }

    /**
     * 项目根目录（web 与 CLI 都可用，结尾带分隔符）
     */
    private function root(): string
    {
        $root = function_exists('root_path') ? root_path() : dirname(__DIR__, 3) . DIRECTORY_SEPARATOR;

        return rtrim(str_replace('\\', '/', $root), '/') . '/';
    }
}