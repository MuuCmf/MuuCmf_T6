<?php

namespace app\admin\lib;

use think\facade\Cache;
use think\exception\ValidateException;

class Cloud
{
    public $api;
    function __construct()
    {
        $this->api = config('cloud.api');
    }

    /**
     * 控制面请求（强制校验证书）
     *
     * 授权判定、快照、升级清单与上报都走这里：这些响应直接决定是否放行，
     * 升级包 md5 也来自同一通道，不能退化为不校验证书的传输。
     *
     * @param string $url
     * @param array  $post
     * @param int    $timeout        请求总超时（秒）
     * @param int    $connectTimeout 连接超时（秒）
     * @return bool|string
     */
    public static function request(string $url, array $post = [], int $timeout = 10, int $connectTimeout = 3)
    {
        return curl_request($url, $post, '', 0, true, $timeout, $connectTimeout);
    }

    /**
     * 查询应用授权
     * app_name 应用唯一标识
     *
     * 云端可达时沿用原判定；云端不可达时静默放行，仅记录日志。
     * 后台使用不再依赖断网宽限，安装、升级、下载由云端接口自然拦截。
     * 缓存键追加激活态指纹，S1 激活后自动区分不同密钥实例。
     *
     * @param string $app_name 应用唯一标识
     * @param int    $timeout  本次请求总超时（秒），批量兜底复核时可调低
     * @return array|bool
     */
    public function needAuthorization($app_name, int $timeout = 5)
    {
        // 缓存键加 V2 版本号：升级后忽略旧版宽限期缓存的拒绝结果
        $cacheKey = request()->host() . '_MUUCMF_CLOUD_AUTH_APP_V2_' . $app_name
            . '_' . substr(hash('sha256', (string)$this->activationFingerprint()), 0, 12);
        $cached = Cache::get($cacheKey);
        if ($cached !== null) {
            return $cached;
        }

        $url = $this->api . 'authorization/app';
        $raw = '';
        $post = [
            'app_name'  =>  $app_name,
            'auth_code' =>  self::authCode(),
            'frame' => CloudSignature::frame(),
        ];
        // S1：已激活则叠加签名参数；未激活时签名参数为空，保持 legacy 单通道
        try {
            $post = array_merge($post, CloudSignature::payload('authorization.app', (string) $app_name));
        } catch (\Throwable $e) {
            trace('cloud signature payload exception: ' . $e->getMessage(), 'error');
        }
        try {
            $raw = self::request($url, $post, $timeout);
        } catch (ValidateException $e) {
            trace('cloud auth request validate exception: ' . $e->getMessage(), 'error');
        } catch (\Throwable $e) {
            trace('cloud auth request exception: ' . $e->getMessage(), 'error');
        }

        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        $verdict = $this->classifyCloudResponse($decoded);

        // 云端不可达或非预期响应：优先使用本地签名快照；无快照时按模式处理
        if ($verdict === 'unreachable') {
            if (LicenseSnapshot::mode() === LicenseSnapshot::MODE_OFF) {
                trace('cloud auth unreachable, snapshot disabled, allow use', 'error');
                Cache::tag('cloud_auth')->set($cacheKey, true, 60);
                return true;
            }
            $snapshot = LicenseSnapshot::stateFor($app_name);
            $gate = LicenseSnapshot::gateResult((string) $snapshot['state'], LicenseSnapshot::mode());
            if ($gate === true) {
                trace('cloud auth unreachable, snapshot state=' . $snapshot['state'] . ', allow use', 'error');
                Cache::tag('cloud_auth')->set($cacheKey, true, 60);
                return true;
            }
            trace('cloud auth unreachable, snapshot state=' . $snapshot['state'] . ', deny use', 'error');
            Cache::tag('cloud_auth')->set($cacheKey, $gate, 60);
            return $gate;
        }

        // 云端可达：deny 立即拒绝
        if ($verdict === 'deny') {
            $data = (string) ($decoded['data'] ?? '');
            // 时间偏差不缓存：用户校时后应立即恢复，不能继续命中旧的拒绝结论
            if ($data === 'clock_skew') {
                return $decoded;
            }
            if (in_array($data, ['unactivated', 'sig_invalid', 'auth_code_invalid'], true)) {
                LicenseSnapshot::invalidate();
            } elseif ($data === 'tort') {
                // 应用级未授权不代表整个域名快照失效，只触发一次带节流的刷新
                LicenseSnapshot::ensureFresh(true);
            }
            Cache::tag('cloud_auth')->set($cacheKey, $decoded, 60);
            return $decoded;
        }
        Cache::tag('cloud_auth')->set($cacheKey, true, 60);
        return true;
    }

    /**
     * 应用授权状态归一
     *
     * 把 needAuthorization() 的返回收敛成统一状态，供进入应用、安装、升级、下载共用：
     * - ok                 授权有效，可使用、安装、升级、下载
     * - unlicensed         未购买/盗版，禁止使用
     * - expired            已购但到期，允许继续使用，禁止安装、升级与下载
     * - invalid_activation 未激活/密钥/签名失效，禁止使用
     * - clock_skew         服务器时间偏差过大，禁止使用并提示校时
     *
     * @param string $app_name 应用唯一标识
     * @return array{state:string,msg:string,data:string}
     */
    public function appState($app_name)
    {
        // 请求级缓存：同一请求内多个控制器实例化时不重复请求云端
        static $memo = [];
        $key = strtolower((string) $app_name);
        if (isset($memo[$key])) {
            return $memo[$key];
        }

        $result = $this->needAuthorization($app_name);
        if ($result === true) {
            return $memo[$key] = ['state' => 'ok', 'msg' => '', 'data' => ''];
        }

        $msg = is_array($result) ? (string) ($result['msg'] ?? '') : '';
        $data = is_array($result) ? (string) ($result['data'] ?? '') : '';
        return $memo[$key] = [
            'state' => $this->classifyAuthFailure($data, $msg),
            'msg'   => $msg,
            'data'  => $data,
        ];
    }

    /**
     * 失败原因归类：优先使用云端显式 data 码，兼容旧云端按文案兜底
     *
     * 不能识别的错误统一归为 unknown，不再默认成 invalid_activation，
     * 避免限量、参数错误、应用不存在等非授权问题把租户锁在门外。
     */
    protected function classifyAuthFailure(string $data, string $msg): string
    {
        return $this->denyState(['data' => $data, 'msg' => $msg]) ?? 'unknown';
    }

    /**
     * 解析云端拒绝响应中的授权状态
     *
     * 只识别授权维度的失败；参数错误、限流、应用不存在等业务错误返回 null，
     * 由调用方按「云端不可判定」处理（回落快照或 observe 放行）。
     *
     * @param array $decoded
     * @return string|null unlicensed|expired|invalid_activation|clock_skew
     */
    protected function denyState(array $decoded): ?string
    {
        $data = (string) ($decoded['data'] ?? '');
        switch ($data) {
            case 'tort':
                return 'unlicensed';
            case 'end_auth':
                return 'expired';
            case 'unactivated':
            case 'sig_invalid':
            case 'auth_code_invalid':
                return 'invalid_activation';
            case 'clock_skew':
                return 'clock_skew';
        }

        // 旧云端只回文案时按关键字兜底，避免状态口径丢失
        $msg = (string) ($decoded['msg'] ?? '');
        if ($msg === '') {
            return null;
        }
        if (strpos($msg, '时间戳') !== false || strpos($msg, '时间偏差') !== false
            || strpos($msg, '校准服务器时间') !== false) {
            return 'clock_skew';
        }
        if (strpos($msg, '到期') !== false || strpos($msg, '过期') !== false) {
            return 'expired';
        }
        if (strpos($msg, '未授权') !== false
            || strpos($msg, '没有该域名授权') !== false
            || strpos($msg, '没有该应用的授权') !== false) {
            return 'unlicensed';
        }
        if (strpos($msg, '激活') !== false || strpos($msg, '签名') !== false || strpos($msg, '授权码') !== false) {
            return 'invalid_activation';
        }
        if (strpos($msg, '授权') !== false) {
            return 'unlicensed';
        }

        return null;
    }

    /**
     * 授权状态提示文案
     *
     * @param string $state appState() 返回的 state
     * @param string $scene use / install / upgrade
     */
    public static function stateMessage(string $state, string $scene = 'use'): string
    {
        if ($state === 'expired') {
            if ($scene === 'install') {
                return '授权已到期，无法安装或重新安装，请续费后重试';
            }
            if ($scene === 'upgrade') {
                return '授权已到期，无法升级，请续费后重试';
            }
            return '授权已到期，可继续使用当前版本，但无法安装、升级或下载，请及时续费';
        }
        if ($state === 'unlicensed') {
            return '未获取该应用授权，无法使用';
        }
        if ($state === 'clock_skew') {
            return '服务器时间与云端偏差过大，请校准服务器时间后重试';
        }
        if ($state === 'unknown') {
            return '云端授权状态暂时不可用，请稍后重试';
        }
        return '站点未激活或授权已失效，请重新激活后再使用';
    }

    /**
     * 批量应用授权查询
     *
     * status 用于让调用方区分失败类型，避免把「云端明确拒绝」和「云端不可达」混为一谈：
     * - ok：拿到授权状态
     * - denied：云端可达但凭证/参数被拒（如密钥失效），可按单应用口径复核
     * - unsupported：云端可达但返回非预期结构（如批量接口尚未部署），可按单应用口径复核
     * - unreachable：云端不可判定（网络不可达或非授权错误），调用方不应逐应用重试，避免列表页被多次超时拖慢
     *
     * @param array $app_names 应用标识列表
     * @return array{status:string,apps:array}
     */
    public function needAuthorizationBatch(array $app_names)
    {
        $app_names = array_values(array_unique(array_filter(array_map('strval', $app_names))));
        if (empty($app_names)) {
            return ['status' => 'ok', 'apps' => []];
        }

        $url = $this->api . 'authorization/apps';
        $post = [
            'app_names' => json_encode($app_names, JSON_UNESCAPED_UNICODE),
            'auth_code' => self::authCode(),
            'frame' => CloudSignature::frame(),
        ];
        try {
            $post = array_merge($post, CloudSignature::payload('authorization.apps', md5(implode(',', $app_names))));
        } catch (\Throwable $e) {
            trace('cloud batch auth signature exception: ' . $e->getMessage(), 'error');
        }

        try {
            $raw = self::request($url, $post, 5);
        } catch (ValidateException $e) {
            trace('cloud batch auth request validate exception: ' . $e->getMessage(), 'error');
            return ['status' => 'unreachable', 'apps' => []];
        } catch (\Throwable $e) {
            trace('cloud batch auth request exception: ' . $e->getMessage(), 'error');
            return ['status' => 'unreachable', 'apps' => []];
        }

        if (!is_string($raw) || trim($raw) === '') {
            return ['status' => 'unreachable', 'apps' => []];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            // 有响应但不是 JSON：多为批量接口未部署（路由 404 返回 HTML），可按单应用接口复核
            $status = strpos($raw, '<') !== false ? 'unsupported' : 'unreachable';
            return ['status' => $status, 'apps' => []];
        }
        if ((int) ($decoded['code'] ?? 0) !== 200) {
            $data = (string) ($decoded['data'] ?? '');
            $state = $this->denyState($decoded);
            if ($state === null) {
                // 限流、参数错误、批量接口异常等非授权错误：按不可判定处理，
                // 不回落逐应用复核，避免一次批量失败放大成几十次云端请求
                return [
                    'status' => 'unreachable',
                    'apps'   => [],
                    'data'   => $data,
                    'msg'    => (string) ($decoded['msg'] ?? ''),
                ];
            }
            if (in_array($data, ['unactivated', 'sig_invalid', 'auth_code_invalid'], true)) {
                LicenseSnapshot::invalidate();
            }
            return [
                'status' => 'denied',
                'apps'   => [],
                'data'   => $data,
                'msg'    => (string) ($decoded['msg'] ?? ''),
            ];
        }
        $apps = $decoded['data']['apps'] ?? null;
        if (!is_array($apps)) {
            return ['status' => 'unsupported', 'apps' => []];
        }

        $result = [];
        foreach ($apps as $name => $info) {
            if (!is_array($info)) {
                continue;
            }
            $result[(string) $name] = [
                'authorized' => !empty($info['authorized']),
                'expired' => !empty($info['expired']),
                'auth_data' => (string) ($info['auth_data'] ?? ''),
            ];
        }

        return ['status' => 'ok', 'apps' => $result];
    }

    /**
     * 拉取并保存本地授权快照
     *
     * 仅已激活站点可用；云端不可达、未激活、响应异常都返回 false，不抛异常。
     *
     * @return bool
     */
    public function fetchLicenseSnapshot(): bool
    {
        $payload = CloudSignature::payload('authorization.snapshot');
        if (empty($payload)) {
            return false;
        }

        try {
            // 快照是后台请求路径上的补拉动作，失败必须快速返回，不能长时间阻塞
            $raw = self::request($this->api . 'authorization/snapshot', $payload, 5);
        } catch (ValidateException $e) {
            trace('cloud snapshot request validate exception: ' . $e->getMessage(), 'error');
            return false;
        } catch (\Throwable $e) {
            trace('cloud snapshot request exception: ' . $e->getMessage(), 'error');
            return false;
        }

        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded) || (int) ($decoded['code'] ?? 0) !== 200) {
            trace('cloud snapshot response invalid', 'error');
            return false;
        }
        $snapshot = $decoded['data']['license_snapshot'] ?? null;
        if (!is_array($snapshot)) {
            trace('cloud snapshot response missing license_snapshot', 'error');
            return false;
        }

        return LicenseSnapshot::save($snapshot);
    }

    /**
     * 云端响应三分类（纯函数，供验收脚本直接断言）
     *
     * 只有明确的授权类失败才算 deny；参数错误、限流、应用不存在等
     * 非授权错误按 unreachable 处理，交给快照或 observe 兜底，避免误锁租户。
     *
     * @param mixed $decoded
     * @return string allow|deny|unreachable
     */
    public function classifyCloudResponse($decoded): string
    {
        if (!is_array($decoded) || !array_key_exists('code', $decoded)) {
            return 'unreachable';
        }
        if ((int) $decoded['code'] !== 0) {
            return 'allow';
        }

        return $this->denyState($decoded) === null ? 'unreachable' : 'deny';
    }

    /**
     * 激活态指纹：激活页落盘密钥后返回密钥指纹，用于隔离激活前后的缓存判定
     */
    protected function activationFingerprint(): string
    {
        return CloudSignature::fingerprint();
    }

    /**
     * 上报应用安装/升级记录
     * 上报失败仅记录日志，不阻断安装/升级主流程
     * @param string $app_name 应用唯一标识
     * @param string $action install|upgrade
     * @param string $from_version 升级前版本，安装时为空
     * @param string $to_version 目标版本
     * @param string $release_type 发行类型 release|opensource
     * @return bool
     */
    public function reportAppRecord($app_name, $action, $from_version, $to_version, $release_type = 'release')
    {
        if (empty($app_name) || empty($to_version) || !in_array($action, ['install', 'upgrade'], true)) {
            return false;
        }

        try {
            $url = $this->api . 'app/report';
            $post = [
                'auth_code'    => self::authCode(),
                'app_name'     => $app_name,
                'frame'        => CloudSignature::frame(),
                'action'       => $action,
                'from_version' => (string)$from_version,
                'to_version'   => (string)$to_version,
                'release_type' => $release_type,
            ];
            // S1：签名参数与 auth_code 双通道并存，滚动发版期间互不影响
            $post = array_merge($post, CloudSignature::payload('app.report', (string) $app_name));
            $result = self::request($url, $post);
            $result = json_decode($result, true);
            if (is_array($result) && ($result['code'] ?? 0) == 200) {
                return true;
            }
            trace('cloud app record report failed: ' . json_encode($result, JSON_UNESCAPED_UNICODE), 'error');
        } catch (\Throwable $e) {
            trace('cloud app record report exception: ' . $e->getMessage(), 'error');
        }

        return false;
    }

    /**
     * @title 生成授权码
     * @return string
     */
    public static function authCode()
    {
        $web_domain = request()->host();
        $web_host   = request()->ip();
        $lock_str   = $web_domain . '|' . $web_host;
        $code = Cache::get(request()->host() . '_MUUCMF_CLOUD_AUTH');
        if (!$code || $code['time'] < time()) {
            $code = self::encrypt_code($lock_str, 6000, 'muu');
            Cache::set(request()->host() . '_MUUCMF_CLOUD_AUTH', ['time' => time() + 60 * 30, 'code' => $code]);
        } else {
            $code = $code['code'];
        }
        return $code;
    }

    /**
     * 加密
     * @param string $string     要加密或解密的字符串
     * @param string $key        密钥，加密解密时保持一致
     * @param int    $expiry 有效时长，单位：秒
     * @return string
     */
    protected static function encrypt_code($string, $expiry = 0, $key = '1234567890')
    {
        $ckey_length = 1;
        $key = md5($key ? $key : 'MUUCMF'); //加密解密时这个是不变的
        $keya = md5(substr($key, 0, 16)); //加密解密时这个是不变的
        $keyb = md5(substr($key, 16, 16)); //加密解密时这个是不变的
        $keyc = $ckey_length ?  substr(md5(microtime()), -$ckey_length) : '';
        $cryptkey = $keya . md5($keya . $keyc); //64
        $key_length = strlen($cryptkey); //64

        $string = sprintf('%010d', $expiry ? $expiry + time() : 0) . substr(md5($string . $keyb), 0, 16) . $string;
        $string_length = strlen($string);

        $result = '';
        $box = range(0, 255);

        $rndkey = array();
        for ($i = 0; $i <= 255; $i++) { //字母表 64位后重复 数列 范围为48~122
            $rndkey[$i] = ord($cryptkey[$i % $key_length]);
        }

        for ($j = $i = 0; $i < 256; $i++) { //这里是一个打乱算法
            $j = ($j + $box[$i] + $rndkey[$i]) % 256;
            $tmp = $box[$i];
            $box[$i] = $box[$j];
            $box[$j] = $tmp;
        }
        for ($a = $j = $i = 0; $i < $string_length; $i++) {
            $result .= chr(ord($string[$i]) ^ ($box[$i]));
        }
        $str =  $keyc . str_replace('=', '', base64_encode($result));
        //  $str =htmlentities($str, ENT_QUOTES, "UTF-8"); // curl 访问出错
        return $str;
    }
}
