<?php

namespace app\common\service\license;

/**
 * 授权快照 payload 规范化
 *
 * 云端签发与租户端验签必须使用完全相同的字节序列，否则签名永远无法对齐。
 * 规则：
 * - 关联数组键按字典序升序；
 * - 列表保持顺序，应用列表由签发端按 name 升序排好；
 * - 不输出空格、换行；
 * - UTF-8 与斜杠不转义；
 * - 时间戳、状态等数值由调用方保证为 int。
 */
class LicenseSnapshotCanonical
{
    /**
     * 编码为规范化 JSON
     *
     * @param array $payload
     * @return string
     */
    public static function encode(array $payload): string
    {
        $normalized = self::normalize($payload);
        $json = json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            throw new \RuntimeException('license snapshot payload encode failed');
        }

        return $json;
    }

    /**
     * base64url 编码，不带 padding
     *
     * @param string $bytes
     * @return string
     */
    public static function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /**
     * base64url 解码
     *
     * @param string $value
     * @return string|null
     */
    public static function base64UrlDecode(string $value): ?string
    {
        $value = trim($value);
        if ($value === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $value)) {
            return null;
        }
        $pad = strlen($value) % 4;
        if ($pad > 0) {
            $value .= str_repeat('=', 4 - $pad);
        }
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return is_string($decoded) ? $decoded : null;
    }

    /**
     * 递归归一化：关联数组排序，列表保持顺序
     *
     * @param mixed $value
     * @return mixed
     */
    private static function normalize($value)
    {
        if (!is_array($value)) {
            return $value;
        }
        if (self::isList($value)) {
            $list = [];
            foreach ($value as $item) {
                $list[] = self::normalize($item);
            }
            return $list;
        }

        ksort($value, SORT_STRING);
        foreach ($value as $key => $item) {
            $value[$key] = self::normalize($item);
        }

        return $value;
    }

    /**
     * PHP 8.0 无 array_is_list()，这里手工判断
     *
     * @param array $value
     * @return bool
     */
    private static function isList(array $value): bool
    {
        $index = 0;
        foreach ($value as $key => $_) {
            if ($key !== $index) {
                return false;
            }
            $index++;
        }

        return true;
    }
}
