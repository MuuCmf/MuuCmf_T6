<?php

namespace app\admin\lib;

use app\common\service\license\LicenseSnapshotCanonical;
use think\facade\Cache;

/**
 * 租户端本地授权快照
 *
 * 快照由云端私钥签名，租户端只持公钥验签。
 * 仅在云端不可达时参与后台使用判定；安装、升级、下载仍以云端实时结果为准。
 */
class LicenseSnapshot
{
    public const MODE_OFF = 'off';
    public const MODE_OBSERVE = 'observe';
    public const MODE_ENFORCE = 'enforce';

    /** 请求内解析结果，避免同一请求重复读文件、重复验签 */
    private static ?array $memo = null;
    private static bool $loaded = false;

    /**
     * 当前快照模式
     *
     * @return string off|observe|enforce
     */
    public static function mode(): string
    {
        $mode = (string) config('license.snapshot.mode', self::MODE_OBSERVE);

        return in_array($mode, [self::MODE_OFF, self::MODE_OBSERVE, self::MODE_ENFORCE], true)
            ? $mode
            : self::MODE_OBSERVE;
    }

    /**
     * 读取并验签本地快照
     *
     * @return array|null 验签通过返回 payload
     */
    public static function load(): ?array
    {
        if (self::$loaded) {
            return self::$memo;
        }
        self::$loaded = true;
        self::$memo = null;

        $path = self::path();
        if (!is_file($path)) {
            return null;
        }
        $size = @filesize($path);
        if (!is_int($size) || $size <= 0 || $size > 262144) {
            trace('license snapshot invalid file size', 'error');
            return null;
        }
        $raw = @file_get_contents($path);
        $envelope = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($envelope)) {
            trace('license snapshot invalid json', 'error');
            return null;
        }

        $payload = self::verifyEnvelope($envelope);
        if ($payload === null) {
            trace('license snapshot verify failed', 'error');
            return null;
        }
        if (!self::acceptSnapshot($payload)) {
            trace('license snapshot rejected: stale or rolled back', 'error');
            return null;
        }

        return self::$memo = $payload;
    }

    /**
     * 校验快照外层与签名
     *
     * 默认从本机激活态取域名、从配置取框架与公钥；测试可显式传入。
     *
     * @param array       $envelope
     * @param string|null $expectedDomain
     * @param string|null $expectedFrame
     * @param array|null  $publicKeys kid => PEM
     * @param int|null    $expectedAuthId 本地激活态对应的授权记录 ID（0 表示不校验）
     * @return array|null
     */
    public static function verifyEnvelope(array $envelope, ?string $expectedDomain = null,
                                          ?string $expectedFrame = null, ?array $publicKeys = null,
                                          ?int $expectedAuthId = null): ?array
    {
        if (!function_exists('openssl_verify')) {
            return null;
        }

        $payloadEncoded = $envelope['payload'] ?? null;
        if (!is_string($payloadEncoded) || $payloadEncoded === '' || strlen($payloadEncoded) > 131072) {
            return null;
        }
        $payloadBytes = LicenseSnapshotCanonical::base64UrlDecode($payloadEncoded);
        if ($payloadBytes === null) {
            return null;
        }
        $payload = json_decode($payloadBytes, true, 8);
        if (!is_array($payload)) {
            return null;
        }

        if ($expectedDomain === null) {
            $activation = CloudSignature::activation();
            $expectedDomain = (string) ($activation['domain'] ?? '');
            $expectedAuthId = (int) ($activation['authid'] ?? 0);
        }
        if ($expectedFrame === null) {
            $expectedFrame = CloudSignature::frame();
        }
        if ($publicKeys === null) {
            $publicKeys = self::publicKeys();
        }
        $expectedDomain = strtolower(trim((string) $expectedDomain));
        $expectedFrame = trim((string) $expectedFrame);
        if ($expectedDomain === '' || $expectedFrame === '' || empty($publicKeys)) {
            return null;
        }

        $candidates = [];
        if (isset($envelope['sigs']) && is_array($envelope['sigs']) && !empty($envelope['sigs'])) {
            foreach ($envelope['sigs'] as $item) {
                if (is_array($item)) {
                    $candidates[] = $item;
                }
            }
        }
        // 兼容单签名结构；sigs 存在但全部无效时仍允许回退
        $candidates[] = [
            'alg' => $envelope['alg'] ?? 'RS256',
            'kid' => $envelope['kid'] ?? '',
            'sig' => $envelope['sig'] ?? '',
        ];

        foreach ($candidates as $candidate) {
            $alg = (string) ($candidate['alg'] ?? '');
            $kid = (string) ($candidate['kid'] ?? '');
            $sigEncoded = $candidate['sig'] ?? '';
            if ($alg !== 'RS256' || !is_string($sigEncoded) || $sigEncoded === '') {
                continue;
            }
            if (!preg_match('/^[A-Za-z0-9._-]{1,40}$/', $kid) || !isset($publicKeys[$kid])) {
                continue;
            }
            $sigBytes = LicenseSnapshotCanonical::base64UrlDecode($sigEncoded);
            if ($sigBytes === null) {
                continue;
            }
            $key = @openssl_pkey_get_public((string) $publicKeys[$kid]);
            if ($key === false) {
                continue;
            }
            $verified = @openssl_verify($payloadBytes, $sigBytes, $key, OPENSSL_ALGO_SHA256);
            if ($verified === 1 && self::validatePayload($payload, $expectedDomain, $expectedFrame)
                && self::validateAuthId($payload, $expectedAuthId)) {
                return $payload;
            }
        }

        return null;
    }

    /**
     * 保存快照（落盘前必须验签）
     *
     * @param array $envelope
     * @return bool
     */
    public static function save(array $envelope): bool
    {
        $payload = self::verifyEnvelope($envelope);
        if ($payload === null) {
            trace('license snapshot save rejected: verify failed', 'error');
            return false;
        }
        if (!self::acceptSnapshot($payload)) {
            trace('license snapshot save rejected: stale or rolled back', 'error');
            return false;
        }

        $path = self::path();
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            trace('license snapshot directory create failed', 'error');
            return false;
        }

        $json = json_encode($envelope, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            return false;
        }
        $tmp = $path . '.tmp.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
            return false;
        }
        @chmod($tmp, 0640);
        $ok = @rename($tmp, $path);
        if (!$ok) {
            $ok = @copy($tmp, $path);
            @unlink($tmp);
        }
        if (!$ok) {
            trace('license snapshot write failed', 'error');
            return false;
        }

        self::$loaded = false;
        self::$memo = null;
        self::clearCloudAuthCache();

        return true;
    }

    /**
     * 删除本地快照，并清理授权结果缓存
     *
     * @return void
     */
    public static function invalidate(): void
    {
        $path = self::path();
        if (is_file($path)) {
            @unlink($path);
        }
        // 明确失效后重置单调基线，避免新快照因云端时钟回拨被旧基线拦住
        $seen = self::seenPath();
        if (is_file($seen)) {
            @unlink($seen);
        }
        self::$loaded = false;
        self::$memo = null;
        self::clearCloudAuthCache();
    }

    /**
     * 查询某应用在快照中的授权状态
     *
     * @param string $app
     * @return array{state:string,end_time:int}
     */
    public static function stateFor(string $app): array
    {
        $payload = self::load();
        if ($payload === null) {
            return ['state' => 'missing', 'end_time' => 0];
        }

        return self::stateFromPayload($payload, $app);
    }

    /**
     * 从已验签的 payload 计算应用状态（纯函数，便于测试）
     *
     * @param array  $payload
     * @param string $app
     * @return array{state:string,end_time:int}
     */
    public static function stateFromPayload(array $payload, string $app): array
    {
        foreach ((array) ($payload['apps'] ?? []) as $row) {
            if (!is_array($row) || (string) ($row['name'] ?? '') !== $app) {
                continue;
            }
            if ((int) ($row['status'] ?? 0) !== 1) {
                return ['state' => 'unlicensed', 'end_time' => 0];
            }
            $endTime = (int) ($row['end_time'] ?? 0);
            if ($endTime > 0 && $endTime <= time()) {
                return ['state' => 'expired', 'end_time' => $endTime];
            }
            return ['state' => 'ok', 'end_time' => $endTime];
        }

        return ['state' => 'unlicensed', 'end_time' => 0];
    }

    /**
     * 云端不可达时的门禁结果（纯函数，便于测试）
     *
     * @param string $state ok|expired|unlicensed|missing
     * @param string $mode
     * @return array|bool true 放行；数组为拒绝结构
     */
    public static function gateResult(string $state, string $mode)
    {
        if ($state === 'ok') {
            return true;
        }
        if ($state === 'expired') {
            return [
                'msg'  => '授权已到期，可继续使用当前版本，但无法安装、升级或下载，请及时续费',
                'data' => 'end_auth',
            ];
        }
        if ($mode === self::MODE_ENFORCE) {
            if ($state === 'unlicensed') {
                return [
                    'msg'  => '未获取该应用授权，无法使用',
                    'data' => 'tort',
                ];
            }

            return [
                'msg'  => '本地授权凭据缺失，请联网刷新后再试',
                'data' => 'unactivated',
            ];
        }

        // observe/off：快照缺失、应用行缺失都属于「云端不可判定」，
        // 保持放行并记录状态，避免新购应用尚未进入旧快照时被误锁
        return true;
    }

    /**
     * 快照缺失或过期时补拉一次
     *
     * @param bool $force 忽略 TTL
     * @return void
     */
    public static function ensureFresh(bool $force = false): void
    {
        if (self::mode() === self::MODE_OFF) {
            return;
        }

        $path = self::path();
        if (!$force && is_file($path)) {
            $mtime = @filemtime($path);
            $ttl = (int) config('license.snapshot.refresh_ttl', 86400);
            if (is_int($mtime) && $mtime > time() - max(60, $ttl) && self::load() !== null) {
                return;
            }
            // 文件虽新但验签失败（例如密钥轮换后旧公钥被移除），需要补拉
        }

        $activation = CloudSignature::activation();
        if (empty($activation)) {
            return;
        }
        $lockKey = 'license_snapshot_refresh_'
            . md5((string) $activation['domain'] . '|' . CloudSignature::frame() . '|' . CloudSignature::fingerprint());
        if (Cache::get($lockKey)) {
            return;
        }
        Cache::set($lockKey, 1, 300);

        self::refreshNow();
    }

    /**
     * 立即拉取快照，失败不抛异常
     *
     * @return bool
     */
    public static function refreshNow(): bool
    {
        try {
            return (new Cloud())->fetchLicenseSnapshot();
        } catch (\Throwable $e) {
            trace('license snapshot refresh exception: ' . $e->getMessage(), 'error');
            return false;
        }
    }

    /**
     * 快照文件路径
     *
     * @return string
     */
    public static function path(): string
    {
        $path = (string) config('license.snapshot.path', '');
        if ($path !== '') {
            return $path;
        }

        return root_path() . 'data/license/entitlement.snapshot';
    }

    /**
     * 租户端公钥配置
     *
     * @return array kid => PEM
     */
    public static function publicKeys(): array
    {
        $keys = config('license.public_keys', []);
        if (!is_array($keys)) {
            return [];
        }
        $result = [];
        foreach ($keys as $kid => $pem) {
            if (is_string($kid) && is_string($pem) && trim($pem) !== '') {
                $result[$kid] = $pem;
            }
        }

        return $result;
    }

    /**
     * 校验 payload 结构与绑定信息
     *
     * @param array  $payload
     * @param string $domain
     * @param string $frame
     * @return bool
     */
    private static function validatePayload(array $payload, string $domain, string $frame): bool
    {
        if ((int) ($payload['v'] ?? 0) !== 1) {
            return false;
        }
        if (strtolower(trim((string) ($payload['domain'] ?? ''))) !== $domain) {
            return false;
        }
        if (trim((string) ($payload['frame'] ?? '')) !== $frame) {
            return false;
        }
        if ((int) ($payload['authid'] ?? 0) <= 0 || (int) ($payload['issued_at'] ?? 0) <= 0) {
            return false;
        }
        $snapshotId = (string) ($payload['snapshot_id'] ?? '');
        if ($snapshotId === '' || strlen($snapshotId) > 64) {
            return false;
        }
        $apps = $payload['apps'] ?? null;
        if (!is_array($apps) || count($apps) > 500) {
            return false;
        }
        $seen = [];
        foreach ($apps as $row) {
            if (!is_array($row)) {
                return false;
            }
            $name = (string) ($row['name'] ?? '');
            if (!preg_match('/^[A-Za-z0-9_-]{1,50}$/', $name) || isset($seen[$name])) {
                return false;
            }
            $seen[$name] = true;
            if ((int) ($row['status'] ?? 0) !== 1) {
                return false;
            }
            if (strlen((string) ($row['auth_type'] ?? '')) > 32) {
                return false;
            }
            if ((int) ($row['end_time'] ?? 0) < 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * 快照时效、单调性与授权记录绑定校验
     *
     * max_age 默认关闭，避免长期离线站点被硬切断；开启后拒绝超过窗口的旧快照。
     * 单调校验用于阻止「只回滚 snapshot 文件」的重放，seen 文件一并回滚属于本机
     * 完全接管，本地手段无法防御。
     *
     * @param array $payload
     * @return bool
     */
    private static function acceptSnapshot(array $payload): bool
    {
        $issuedAt = (int) ($payload['issued_at'] ?? 0);
        if ($issuedAt <= 0) {
            return false;
        }

        $maxAge = max(0, (int) config('license.snapshot.max_age', 0));
        if ($maxAge > 0 && $issuedAt < time() - $maxAge) {
            trace('license snapshot stale by max_age: issued_at=' . $issuedAt, 'error');
            return false;
        }

        return self::acceptIssuedAt($payload, $issuedAt);
    }

    /**
     * 单调校验：同一域名、同一授权记录只接受不早于上次的快照
     *
     * @param array $payload
     * @param int   $issuedAt
     * @return bool
     */
    private static function acceptIssuedAt(array $payload, int $issuedAt): bool
    {
        $path = self::seenPath();
        $seen = [];
        if (is_file($path)) {
            $raw = @file_get_contents($path);
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            $seen = is_array($decoded) ? $decoded : [];
        }

        $authid = (int) ($payload['authid'] ?? 0);
        $domain = strtolower(trim((string) ($payload['domain'] ?? '')));
        $seenAuthid = (int) ($seen['authid'] ?? 0);
        $seenDomain = strtolower(trim((string) ($seen['domain'] ?? '')));
        $seenIssuedAt = (int) ($seen['issued_at'] ?? 0);

        if ($seenAuthid === $authid && $seenDomain === $domain && $seenIssuedAt > $issuedAt) {
            trace('license snapshot rollback rejected: issued_at=' . $issuedAt . ' seen=' . $seenIssuedAt, 'error');
            return false;
        }
        if ($seenAuthid !== $authid || $seenDomain !== $domain || $issuedAt > $seenIssuedAt) {
            self::writeSeen($path, $authid, $domain, $issuedAt);
        }

        return true;
    }

    /**
     * 记录已接受的快照签发时间（失败不影响可用性）
     */
    private static function writeSeen(string $path, int $authid, string $domain, int $issuedAt): void
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return;
        }
        $json = json_encode(['authid' => $authid, 'domain' => $domain, 'issued_at' => $issuedAt]);
        if (!is_string($json)) {
            return;
        }
        $tmp = $path . '.tmp.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
            return;
        }
        @chmod($tmp, 0640);
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
        }
    }

    /**
     * 单调校验记录文件路径
     *
     * @return string
     */
    private static function seenPath(): string
    {
        $path = (string) config('license.snapshot.seen_path', '');
        if ($path !== '') {
            return $path;
        }

        return root_path() . 'data/license/entitlement.seen';
    }

    /**
     * 快照授权记录与本地激活态一致性
     *
     * @param array    $payload
     * @param int|null $expectedAuthId
     * @return bool
     */
    private static function validateAuthId(array $payload, ?int $expectedAuthId): bool
    {
        if ($expectedAuthId === null || $expectedAuthId <= 0) {
            return true;
        }

        return (int) ($payload['authid'] ?? 0) === $expectedAuthId;
    }

    /**
     * 清除授权判定缓存
     *
     * @return void
     */
    private static function clearCloudAuthCache(): void
    {
        try {
            Cache::tag('cloud_auth')->clear();
        } catch (\Throwable $e) {
            trace('license snapshot clear cache exception: ' . $e->getMessage(), 'error');
        }
    }
}
