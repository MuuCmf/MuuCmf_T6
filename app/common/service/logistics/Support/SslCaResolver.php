<?php

namespace app\common\service\logistics\Support;

/**
 * CA 证书包解析：优先使用 php.ini 配置，其次使用项目内置 CA 包。
 */
final class SslCaResolver
{
    public function resolve(): string
    {
        $caFile = ini_get('curl.cainfo');
        if (!is_string($caFile) || $caFile === '') {
            $caFile = ini_get('openssl.cafile');
        }
        if (is_string($caFile) && $caFile !== '' && is_file($caFile)) {
            return $caFile;
        }

        $rootPath = function_exists('root_path') ? root_path() : dirname(__DIR__, 5) . DIRECTORY_SEPARATOR;
        $bundled = rtrim($rootPath, '/\\') . DIRECTORY_SEPARATOR . 'extend/ssl/cacert.pem';
        return is_file($bundled) ? $bundled : '';
    }
}
