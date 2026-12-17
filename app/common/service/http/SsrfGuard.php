<?php

namespace app\common\service\http;

use RuntimeException;

/**
 * 外呼地址安全校验（SSRF 防护）
 *
 * 运营手工填写的封面、附件、回调地址都可能指向内网，直接请求等于把服务器
 * 变成内网探针。本类校验协议、端口、主机解析结果与地址段，供下载器与
 * API 外呼共用一套规则。
 *
 * 调用方若跟随跳转，必须对每一跳重新调用 assertSafeUrl()：
 * 首跳公网、次跳内网（DNS 重绑定 / 302 绕过）是这类漏洞的常见形态。
 */
final class SsrfGuard
{
    /** 仅允许的端口：HTTP / HTTPS 标准端口 */
    const ALLOWED_PORTS = [80, 443];

    /** 明确拒绝的地址段（FILTER_FLAG_NO_RES_RANGE 在不同 PHP 版本覆盖不全，这里显式补齐） */
    const BLOCKED_RANGES = [
        '0.0.0.0/8',
        '10.0.0.0/8',
        '100.64.0.0/10',
        '127.0.0.0/8',
        '169.254.0.0/16',
        '172.16.0.0/12',
        '192.0.0.0/24',
        '192.0.2.0/24',
        '192.168.0.0/16',
        '198.18.0.0/15',
        '198.51.100.0/24',
        '203.0.113.0/24',
        '224.0.0.0/4',
        '240.0.0.0/4',
        '::/128',
        '::1/128',
        'fc00::/7',
        'fe80::/10',
        'ff00::/8',
    ];

    /**
     * 校验地址是否可安全访问（协议 / 主机 / 地址段 / 端口）
     *
     * @param string $url 目标地址
     * @return void
     * @throws RuntimeException 地址不安全
     */
    public static function assertSafeUrl(string $url): void
    {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host'])) {
            throw new RuntimeException('地址格式不正确');
        }

        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new RuntimeException('仅支持 http/https 地址');
        }

        $port = isset($parts['port']) ? (int)$parts['port'] : ($scheme === 'https' ? 443 : 80);
        if (!in_array($port, self::ALLOWED_PORTS, true)) {
            throw new RuntimeException('仅允许访问 80/443 端口');
        }

        $host = self::normalizeHost((string)$parts['host']);
        if ($host === '') {
            throw new RuntimeException('地址缺少主机名');
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : self::resolve($host);
        if (empty($ips)) {
            throw new RuntimeException('地址无法解析到有效 IP');
        }
        foreach ($ips as $ip) {
            self::assertPublicIp($ip);
        }
    }

    /**
     * 解析主机名的全部 A / AAAA 记录
     *
     * @param string $host 主机名
     * @return array IP 列表
     */
    private static function resolve(string $host): array
    {
        $ips = [];

        $ipv4 = @gethostbynamel($host);
        if (is_array($ipv4)) {
            $ips = $ipv4;
        }

        $records = @dns_get_record($host, DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $record) {
                if (!empty($record['ipv6'])) {
                    $ips[] = (string)$record['ipv6'];
                }
            }
        }

        return array_values(array_unique($ips));
    }

    /**
     * 校验 IP 是否为公网地址
     *
     * @param string $ip IP 地址
     * @return void
     */
    private static function assertPublicIp(string $ip): void
    {
        $ip = self::normalizeHost($ip);

        // IPv4 映射的 IPv6（::ffff:127.0.0.1）先还原成 IPv4 再判断
        if (stripos($ip, '::ffff:') === 0) {
            $mapped = substr($ip, 7);
            if (filter_var($mapped, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                $ip = $mapped;
            }
        }

        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            throw new RuntimeException('远程地址解析出非法 IP');
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            throw new RuntimeException('不允许访问内网或保留地址');
        }

        foreach (self::BLOCKED_RANGES as $range) {
            if (self::inRange($ip, $range)) {
                throw new RuntimeException('不允许访问内网或保留地址');
            }
        }
    }

    /**
     * 判断 IP 是否落在指定网段
     *
     * @param string $ip    IP 地址
     * @param string $cidr  网段（如 192.168.0.0/16）
     * @return bool
     */
    private static function inRange(string $ip, string $cidr): bool
    {
        [$subnet, $bits] = array_pad(explode('/', $cidr, 2), 2, null);
        $ipBin = @inet_pton($ip);
        $netBin = @inet_pton((string)$subnet);
        if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin)) {
            return false;
        }

        $bits = $bits === null ? strlen($netBin) * 8 : (int)$bits;
        $bytes = intdiv($bits, 8);
        $remain = $bits % 8;

        if ($bytes > 0 && substr($ipBin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
            return false;
        }
        if ($remain === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $remain)) & 0xFF;

        return (ord($ipBin[$bytes]) & $mask) === (ord($netBin[$bytes]) & $mask);
    }

    /**
     * 去掉 IPv6 方括号并转小写
     *
     * @param string $host 主机名或 IP
     * @return string
     */
    private static function normalizeHost(string $host): string
    {
        $host = strtolower(trim($host));
        if (strlen($host) > 1 && $host[0] === '[' && substr($host, -1) === ']') {
            $host = substr($host, 1, -1);
        }

        return $host;
    }
}
