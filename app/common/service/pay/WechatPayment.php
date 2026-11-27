<?php

namespace app\common\service\pay;

use EasyWeChat\Factory;
use WeChatPay\Builder;
use WeChatPay\Crypto\Rsa;
use WeChatPay\Util\PemUtil;
use think\Exception;
use think\facade\Log;
use app\common\model\Attachment;

class WechatPayment extends PayService
{
    protected $v3Instance;
    protected $useV3;
    protected $merchantPrivateKey;

    function __construct($appid)
    {
        $this->type = 'wechat';
        $this->sandbox = false;
        $this->config = $this->initConfig($appid);

        // 是否使用 v3 接口, 默认开启
        $this->useV3 = config('extend.WX_PAY_USE_V3', true);

        if ($this->useV3) {
            parent::__construct(null);
        } else {
            $app = Factory::payment($this->config);
            parent::__construct($app);
        }
    }

    /**
     * 初始化配置
     */
    public function initConfig($appid)
    {
        $mchid = trim((string)config('extend.WX_PAY_MCH_ID'));
        // APIv3 密钥固定 32 位：去掉首尾空白，避免复制粘贴带入空格/换行导致回调解密失败
        $key = trim((string)config('extend.WX_PAY_KEY_SECRET'));
        $serial = trim((string)config('extend.WX_PAY_CERT_SERIAL'));
        $platform_serial = trim((string)config('extend.WX_PAY_WITHDRAW_PLATFORM_SERIAL'));
        // 平台模式做归一化，避免后台存成 "public_key " / "PUBLIC_KEY" 导致公钥请求头注入失效
        $raw_platform_mode = (string)config('extend.WX_PAY_PLATFORM_MODE', 'cert');
        $platform_mode = strtolower(trim($raw_platform_mode));
        if ($raw_platform_mode !== '' && $raw_platform_mode !== $platform_mode) {
            Log::write('微信支付配置诊断: 平台模式存在多余空白或大小写差异 raw=' . json_encode($raw_platform_mode));
        }
        $platform_public_key_serial = trim((string)config('extend.WX_PAY_PLATFORM_PUBLIC_KEY_SERIAL', ''));

        if (empty($mchid)) {
            throw new Exception('请填写商户ID');
        }
        if (empty($key)) {
            throw new Exception('请填写商户密钥');
        }
        if (strlen($key) !== self::KEY_LENGTH_BYTE) {
            throw new Exception('微信商户APIv3密钥长度错误：应为32位，当前' . strlen($key) . '位，请检查是否误填APIv2密钥或带入了空格/换行');
        }
        if (empty($serial)) {
            throw new Exception('请填写商户API证书序列号');
        }

        $config = [
            'app_id' => $appid,
            'mch_id' => $mchid,
            'key' => $key,
            'serial' => $serial,
            'cert_path' => app()->getRootPath() . 'public/attachment/' . config('extend.WX_PAY_CERT'),
            'key_path' => app()->getRootPath() . 'public/attachment/' . config('extend.WX_PAY_KEY'),
            'platform_serial' => $platform_serial,
            'platform_mode' => $platform_mode,
            'notify_url' => request()->domain() . "/api/pay/callback",
            'sandbox' => $this->sandbox,
            // SNI域名：强制TLS握手携带指定域名，绕过服务器Nginx默认站点证书问题
            'sni_host' => config('extend.WX_PAY_SNI_HOST', 'api.mch.weixin.qq.com'),
        ];

        // 兼容验签：始终加载公钥配置，过渡期内两种验签方式都可能用到
        $publicKeyFile = config('extend.WX_PAY_PLATFORM_PUBLIC_KEY', '');
        $config['platform_public_key_serial'] = $platform_public_key_serial;
        $config['platform_public_key_path'] = $publicKeyFile
            ? app()->getRootPath() . 'public/attachment/' . $publicKeyFile
            : '';

        return $config;
    }

    /**
     * 获取 v3 API 实例
     * 支持平台证书模式(cert)和平台公钥模式(public_key)
     */
    protected function getV3Instance()
    {
        if ($this->v3Instance) {
            return $this->v3Instance;
        }

        $merchantId = $this->config['mch_id'];
        $merchantPrivateKeyFilePath = 'file://' . $this->config['key_path'];
        $merchantPrivateKeyInstance = Rsa::from($merchantPrivateKeyFilePath, Rsa::KEY_TYPE_PRIVATE);
        $merchantCertificateSerial = $this->config['serial'];

        $certs = [];

        // 兼容验签：始终尝试加载平台证书，确保微信用平台证书签名应答时也能验签
        $platformSerial = $this->config['platform_serial'] ?? '';
        if (!empty($platformSerial)) {
            $platformFilePath = app()->getRootPath()
                . 'public/attachment/cert/wechatpay_' . $platformSerial . '.pem';
            if (file_exists($platformFilePath)) {
                $pemSerial = PemUtil::parseCertificateSerialNo('file://' . $platformFilePath);
                $certs[$pemSerial] = Rsa::from('file://' . $platformFilePath, Rsa::KEY_TYPE_PUBLIC);
            }
        }

        // 兼容验签：始终尝试加载微信支付公钥，让微信知道商户支持公钥验签
        // 过渡期内平台证书和公钥同时存在于 certs 中，微信会逐步将应答切换到公钥签名
        $publicKeyPath = $this->config['platform_public_key_path'] ?? '';
        $publicKeySerial = $this->config['platform_public_key_serial'] ?? '';
        if (!empty($publicKeyPath) && !empty($publicKeySerial)) {
            if (file_exists($publicKeyPath)) {
                $certs[$publicKeySerial] = Rsa::from('file://' . $publicKeyPath, Rsa::KEY_TYPE_PUBLIC);
            } else {
                $certs[$publicKeySerial] = $this->loadPublicKeyFromRemote($publicKeyPath);
            }
        }

        if ($this->config['platform_mode'] === 'public_key') {
            // 公钥模式：公钥和平台证书都已加载，公钥为必需配置
            if (empty($publicKeyPath)) {
                throw new Exception('公钥模式配置不完整：未上传微信支付公钥文件(WX_PAY_PLATFORM_PUBLIC_KEY)');
            }
            if (empty($publicKeySerial)) {
                throw new Exception('公钥模式配置不完整：未填写微信支付公钥ID(WX_PAY_PLATFORM_PUBLIC_KEY_SERIAL)');
            }
        } else {
            // 平台证书模式：如果上面未加载到平台证书，用原有逻辑兜底
            if (empty($certs) && !empty($platformSerial)) {
                $platformFilePath = 'file://' . app()->getRootPath()
                    . 'public/attachment/cert/wechatpay_' . $platformSerial . '.pem';
                $pemSerial = PemUtil::parseCertificateSerialNo($platformFilePath);
                $certs[$pemSerial] = Rsa::from($platformFilePath, Rsa::KEY_TYPE_PUBLIC);
            }
        }

        $builderConfig = [
            'mchid' => $merchantId,
            'serial' => $merchantCertificateSerial,
            'privateKey' => $merchantPrivateKeyInstance,
            'certs' => $certs,
        ];

        // 公钥模式：所有 v3 请求头携带微信支付公钥ID，微信支付才会改用公钥签名应答
        // 不携带或携带平台证书序列号时，应答仍按平台证书签名（商户平台“应答使用公钥比例”不会上升）
        if ($this->config['platform_mode'] === 'public_key' && !empty($publicKeySerial)) {
            $builderConfig['headers'] = ['Wechatpay-Serial' => $publicKeySerial];

            // 出站/应答诊断：排查“应答使用公钥比例”不上升时，确认请求头已带公钥ID，并查看微信实际用哪个标识签名应答
            $mchId = $this->config['mch_id'] ?? '';
            $handler = \GuzzleHttp\HandlerStack::create();
            $handler->push(\GuzzleHttp\Middleware::mapRequest(function ($request) use ($mchId) {
                $requestSerial = $request->getHeaderLine('Wechatpay-Serial');
                Log::write('v3请求诊断: mch_id=' . $mchId . ' ' . $request->getMethod() . ' ' . $request->getUri()->getPath()
                    . ' wechatpay_serial=' . ($requestSerial !== '' ? $requestSerial : '空'));
                return $request;
            }));
            $handler->push(\GuzzleHttp\Middleware::mapResponse(function ($response) use ($mchId) {
                $responseSerial = $response->getHeaderLine('Wechatpay-Serial');
                Log::write('v3应答诊断: mch_id=' . $mchId . ' status=' . $response->getStatusCode()
                    . ' wechatpay_serial=' . ($responseSerial !== '' ? $responseSerial : '空'));
                return $response;
            }));
            $builderConfig['handler'] = $handler;
        }

        $this->v3Instance = Builder::factory($builderConfig);

        return $this->v3Instance;
    }

    /**
     * 从远程存储加载公钥内容
     */
    protected function loadPublicKeyFromRemote($localPath)
    {
        $filename = basename($localPath);
        $attachmentPath = str_replace(app()->getRootPath() . 'public/attachment/', '', $localPath);

        $attachModel = new Attachment();
        $attachData = $attachModel->where('attachment', $attachmentPath)->find();

        if (!$attachData) {
            throw new Exception('公钥文件不存在，且未找到对应的附件记录：' . $localPath);
        }

        $driver = $attachData['driver'];

        if ($driver === 'cos') {
            return $this->loadPublicKeyFromCos($attachmentPath);
        }

        if ($driver === 'oss') {
            return $this->loadPublicKeyFromOss($attachmentPath);
        }

        throw new Exception('不支持的附件存储驱动：' . $driver);
    }

    /**
     * 从腾讯云COS加载公钥
     */
    protected function loadPublicKeyFromCos($attachmentPath)
    {
        $secretId = config('extend.COS_TENCENT_SECRETID');
        $secretKey = config('extend.COS_TENCENT_SECRETKEY');
        $region = config('extend.COS_TENCENT_REGION');
        $bucket = config('extend.COS_TENCENT_BUCKET');

        if (empty($secretId) || empty($secretKey) || empty($region) || empty($bucket)) {
            throw new Exception('腾讯云COS配置不完整，无法加载远程公钥文件');
        }

        $cosClient = new \Qcloud\Cos\Client([
            'region' => $region,
            'schema' => 'http',
            'credentials' => [
                'secretId'  => $secretId,
                'secretKey' => $secretKey,
            ],
        ]);

        try {
            $key = 'attachment/' . $attachmentPath;
            $result = $cosClient->getObject([
                'Bucket' => $bucket,
                'Key' => $key,
            ]);
            $content = (string)$result['Body'];
            return Rsa::from($content, Rsa::KEY_TYPE_PUBLIC);
        } catch (\Exception $e) {
            throw new Exception('从腾讯云COS下载公钥文件失败：' . $e->getMessage());
        }
    }

    /**
     * 从阿里云OSS加载公钥
     */
    protected function loadPublicKeyFromOss($attachmentPath)
    {
        $accessKeyId = config('extend.OSS_ALIYUN_ACCESSKEYID');
        $accessKeySecret = config('extend.OSS_ALIYUN_ACCESSKEYSECRET');
        $endpoint = config('extend.OSS_ALIYUN_ENDPOINT');
        $bucket = config('extend.OSS_ALIYUN_BUCKET');

        if (empty($accessKeyId) || empty($accessKeySecret) || empty($endpoint) || empty($bucket)) {
            throw new Exception('阿里云OSS配置不完整，无法加载远程公钥文件');
        }

        try {
            $ossClient = new \OSS\OssClient($accessKeyId, $accessKeySecret, $endpoint);
            $key = 'attachment/' . $attachmentPath;
            $content = $ossClient->getObject($bucket, $key);
            return Rsa::from($content, Rsa::KEY_TYPE_PUBLIC);
        } catch (\Exception $e) {
            throw new Exception('从阿里云OSS下载公钥文件失败：' . $e->getMessage());
        }
    }

    /**
     * 支付
     * @param $data 数据
     * @param string $trade_type 支付类型
     * @return mixed
     */
    public function pay($data, $trade_type = 'JSAPI')
    {
        if ($this->useV3) {
            return $this->payV3($data, $trade_type);
        }
        return $this->payV2($data, $trade_type);
    }

    /**
     * v2 支付
     */
    protected function payV2($data, $trade_type = 'JSAPI')
    {
        $data['trade_type'] = $trade_type;
        $res = $this->app->order->unify($data);
        if ($res['return_code'] == 'FAIL') {
            throw new Exception($res['return_msg']);
        }
        if ($res['result_code'] == 'FAIL') {
            throw new Exception($res['err_code'] . ':' . $res['err_code_des']);
        }
        if ($trade_type == 'JSAPI') {
            $res = $this->app->jssdk->sdkConfig($res['prepay_id']);
        }

        return $res;
    }

    /**
     * v3 支付
     */
    protected function payV3($data, $trade_type = 'JSAPI')
    {
        switch ($trade_type) {
            case 'JSAPI':
                return $this->payJsapiV3($data);
            case 'NATIVE':
                return $this->payNativeV3($data);
            case 'MWEB':
                return $this->payMwebV3($data);
            case 'APP':
                return $this->payAppV3($data);
            default:
                throw new Exception('不支持的支付类型');
        }
    }

    /**
     * JSAPI 支付 v3
     */
    protected function payJsapiV3($data)
    {
        try {
            $instance = $this->getV3Instance();

            $payload = [
                'appid' => $data['appid'] ?? $this->config['app_id'],
                'mchid' => $this->config['mch_id'],
                'description' => $data['body'],
                'out_trade_no' => $data['out_trade_no'],
                'notify_url' => $data['notify_url'],
                'amount' => [
                    'total' => $data['total_fee'],
                    'currency' => 'CNY'
                ],
                'payer' => [
                    'openid' => $data['openid']
                ]
            ];

            $resp = $instance
                ->chain('v3/pay/transactions/jsapi')
                ->post(['json' => $payload]);

            $result = json_decode($resp->getBody(), true);

            if ($resp->getStatusCode() != 200) {
                throw new Exception($result['message'] ?? '统一下单失败');
            }

            return $this->buildJsapiConfig($result['prepay_id']);

        } catch (\Exception $e) {
            throw new Exception('JSAPI支付失败: ' . $e->getMessage());
        }
    }

    /**
     * Native 支付 v3
     */
    protected function payNativeV3($data)
    {
        try {
            $instance = $this->getV3Instance();

            $payload = [
                'appid' => $data['appid'] ?? $this->config['app_id'],
                'mchid' => $this->config['mch_id'],
                'description' => $data['body'],
                'out_trade_no' => $data['out_trade_no'],
                'notify_url' => $data['notify_url'],
                'amount' => [
                    'total' => $data['total_fee'],
                    'currency' => 'CNY'
                ]
            ];

            $resp = $instance
                ->chain('v3/pay/transactions/native')
                ->post(['json' => $payload]);

            $result = json_decode($resp->getBody(), true);

            if ($resp->getStatusCode() != 200) {
                throw new Exception($result['message'] ?? '统一下单失败');
            }

            return [
                'code_url' => $result['code_url']
            ];

        } catch (\Exception $e) {
            throw new Exception('Native支付失败: ' . $e->getMessage());
        }
    }

    /**
     * MWEB 支付 v3
     */
    protected function payMwebV3($data)
    {
        try {
            $instance = $this->getV3Instance();

            $payload = [
                'appid' => $data['appid'] ?? $this->config['app_id'],
                'mchid' => $this->config['mch_id'],
                'description' => $data['body'],
                'out_trade_no' => $data['out_trade_no'],
                'notify_url' => $data['notify_url'],
                'amount' => [
                    'total' => $data['total_fee'],
                    'currency' => 'CNY'
                ],
                'scene_info' => [
                    'payer_client_ip' => request()->ip(),
                    'h5_info' => [
                        'type' => 'Wap'
                    ]
                ]
            ];

            $resp = $instance
                ->chain('v3/pay/transactions/h5')
                ->post(['json' => $payload]);

            $result = json_decode($resp->getBody(), true);

            if ($resp->getStatusCode() != 200) {
                throw new Exception($result['message'] ?? '统一下单失败');
            }

            return [
                'h5_url' => $result['h5_url']
            ];

        } catch (\Exception $e) {
            throw new Exception('H5支付失败: ' . $e->getMessage());
        }
    }

    /**
     * APP 支付 v3
     */
    protected function payAppV3($data)
    {
        try {
            $instance = $this->getV3Instance();

            $payload = [
                'appid' => $data['appid'] ?? $this->config['app_id'],
                'mchid' => $this->config['mch_id'],
                'description' => $data['body'],
                'out_trade_no' => $data['out_trade_no'],
                'notify_url' => $data['notify_url'],
                'amount' => [
                    'total' => $data['total_fee'],
                    'currency' => 'CNY'
                ]
            ];

            $resp = $instance
                ->chain('v3/pay/transactions/app')
                ->post(['json' => $payload]);

            $result = json_decode($resp->getBody(), true);

            if ($resp->getStatusCode() != 200) {
                throw new Exception($result['message'] ?? '统一下单失败');
            }

            return $this->buildAppConfig($result['prepay_id']);

        } catch (\Exception $e) {
            throw new Exception('APP支付失败: ' . $e->getMessage());
        }
    }

    /**
     * 构建 APP 调起参数
     */
    protected function buildAppConfig($prepay_id)
    {
        $appid = $this->config['app_id'];
        $mchid = $this->config['mch_id'];
        $nonceStr = $this->generateNonceStr();
        $timestamp = time();
        $package = 'prepay_id=' . $prepay_id;

        $sign = $this->buildSignForJsapi($appid, $nonceStr, $timestamp, $package);

        return [
            'appId' => $appid,
            'partnerId' => $mchid,
            'timeStamp' => (string)$timestamp,
            'nonceStr' => $nonceStr,
            'package' => $package,
            'signType' => 'RSA',
            'paySign' => $sign
        ];
    }

    /**
     * 构建 JSAPI 调起参数
     */
    protected function buildJsapiConfig($prepay_id)
    {
        $appid = $this->config['app_id'];
        $nonceStr = $this->generateNonceStr();
        $timestamp = time();
        $package = 'prepay_id=' . $prepay_id;

        $sign = $this->buildSignForJsapi($appid, $nonceStr, $timestamp, $package);

        return [
            'appId' => $appid,
            'timeStamp' => (string)$timestamp,
            'nonceStr' => $nonceStr,
            'package' => $package,
            'signType' => 'RSA',
            'paySign' => $sign
        ];
    }

    /**
     * JSAPI 签名 (v3)
     */
    protected function buildSignForJsapi($appid, $nonceStr, $timestamp, $package)
    {
        $message = $appid . "\n" . $timestamp . "\n" . $nonceStr . "\n" . $package . "\n";

        if (!$this->merchantPrivateKey) {
            $this->merchantPrivateKey = Rsa::from('file://' . $this->config['key_path'], Rsa::KEY_TYPE_PRIVATE);
        }
        return Rsa::sign($message, $this->merchantPrivateKey, OPENSSL_ALGO_SHA256);
    }

    /**
     * 生成随机字符串（使用加密安全随机数）
     */
    protected function generateNonceStr($length = 32)
    {
        $length = max(1, intval($length));
        return substr(bin2hex(random_bytes(intval(ceil($length / 2)))), 0, $length);
    }

    /**
     * @title 退款
     * @param $refund_info
     * @return bool
     * @throws Exception
     */
    public function refund($refund_info)
    {
        if ($this->useV3) {
            return $this->refundV3($refund_info);
        }
        return $this->refundV2($refund_info);
    }

    /**
     * v2 退款
     */
    protected function refundV2($refund_info)
    {
        $result = $this->app->refund->byOutTradeNumber($refund_info['order_no'], $refund_info['refund_no'], $refund_info['total_fee'], $refund_info['refund_fee'], [
            'refund_desc' => $refund_info['title']
        ]);
        // v2 退款申请成功即视为渠道已受理（无异步状态字段），沿用原口径
        if (is_array($result) && !isset($result['status'])) {
            $result['status'] = 'SUCCESS';
        }
        return $result;
    }

    /**
     * v3 退款
     */
    protected function refundV3($refund_info)
    {
        try {
            $instance = $this->getV3Instance();

            $payload = [
                'out_trade_no' => $refund_info['order_no'],
                'out_refund_no' => $refund_info['refund_no'],
                'amount' => [
                    'refund' => $refund_info['refund_fee'],
                    'total' => $refund_info['total_fee'],
                    'currency' => 'CNY'
                ],
                'reason' => $refund_info['title'] ?? '用户申请退款'
            ];
            // 退款结果异步通知：不传时使用商户平台默认地址，无法区分渠道/店铺，回调无法验签初始化
            if (!empty($refund_info['notify_url'])) {
                $payload['notify_url'] = $refund_info['notify_url'];
            }

            $resp = $instance
                ->chain('v3/refund/domestic/refunds')
                ->post(['json' => $payload]);

            $result = json_decode($resp->getBody(), true) ?: [];

            if ($resp->getStatusCode() != 200) {
                throw new PayRejectedException($result['message'] ?? '退款申请失败', intval($resp->getStatusCode()));
            }

            // v3 退款是异步的：status 可能是 SUCCESS / PROCESSING / ABNORMAL / CLOSED。
            // 只有 SUCCESS 才代表资金已退出，其余状态不能由调用方按「已完成」落账。
            $status = strtoupper((string)($result['status'] ?? ''));
            if ($status === 'CLOSED') {
                // 已关闭：资金未退出，可按确定性失败处理
                throw new PayRejectedException('渠道退款已关闭：' . $status);
            }
            if ($status === 'ABNORMAL') {
                // 退款异常：可能存在资金冻结/渠道处理中，按结果未知保留对账，避免重复退款
                throw new Exception('退款结果异常，等待渠道处理：' . $status);
            }

            return [
                'return_code' => 'SUCCESS',
                'result_code' => 'SUCCESS',
                // 缺失状态时保守按处理中返回，避免误判为已到账
                'status' => $status !== '' ? $status : 'PROCESSING',
                'data' => $result
            ];

        } catch (PayRejectedException $e) {
            // 网关明确拒绝：抛给调用方按确定性失败处理，允许改走余额/线下
            throw $e;
        } catch (\GuzzleHttp\Exception\BadResponseException $e) {
            // 仅「余额不足 / 单号不存在」这类确定未受理的错误按失败处理；
            // 其余 4xx（尤其参数/单号冲突）可能对应已受理的在途退款，按结果未知保留对账
            $response = $e->getResponse();
            $body = $response ? (string)$response->getBody() : '';
            $data = json_decode($body, true) ?: [];
            $statusCode = $response ? intval($response->getStatusCode()) : 0;
            $code = (string)($data['code'] ?? '');
            $message = (string)($data['message'] ?? $e->getMessage());
            $text = ($code !== '' ? $code . '：' : '') . $message;
            $rejected = $statusCode >= 400 && $statusCode < 500 && $statusCode !== 429
                && (stripos($code, 'NOT_ENOUGH') !== false
                    || stripos($code, 'NOT_EXIST') !== false
                    || stripos($code, 'NOTEXIST') !== false
                    || stripos($code, 'NOT_FOUND') !== false);
            if ($rejected) {
                throw new PayRejectedException('退款失败: ' . $text, $statusCode);
            }
            throw new Exception('退款失败: ' . $text);
        } catch (\Throwable $e) {
            throw new Exception('退款失败: ' . $e->getMessage());
        }
    }

    /**
     * @title 退款单号查询退款
     * @param string $out_refund_no 商户退款单号
     * @return array{return_code:string,status:string,data?:array}
     */
    public function queryRefund($out_refund_no)
    {
        if ($this->useV3) {
            return $this->queryRefundV3($out_refund_no);
        }
        // v2 无退款查询接口，交由本地对账回置
        return ['return_code' => 'FAIL', 'status' => '', 'errMsg' => 'v2 不支持退款查询'];
    }

    /**
     * v3 退款单号查询退款
     *
     * 返回 status：SUCCESS / PROCESSING / ABNORMAL / CLOSED / NOT_FOUND，
     * 查询失败抛异常，由调用方决定继续等待还是回置重试。
     */
    protected function queryRefundV3($out_refund_no)
    {
        try {
            $instance = $this->getV3Instance();
            $resp = $instance
                ->chain('v3/refund/domestic/refunds/' . rawurlencode((string)$out_refund_no))
                ->get();
            $data = json_decode($resp->getBody(), true) ?: [];
            return [
                'return_code' => 'SUCCESS',
                'status'      => strtoupper((string)($data['status'] ?? '')),
                'data'        => $data,
            ];
        } catch (\GuzzleHttp\Exception\BadResponseException $e) {
            $response = $e->getResponse();
            $body = $response ? (string)$response->getBody() : '';
            $data = json_decode($body, true) ?: [];
            $code = (string)($data['code'] ?? '');
            $statusCode = $response ? intval($response->getStatusCode()) : 0;
            if ($statusCode === 404
                || stripos($code, 'NOT_EXIST') !== false
                || stripos($code, 'NOTEXIST') !== false
                || stripos($code, 'NOT_FOUND') !== false) {
                return ['return_code' => 'SUCCESS', 'status' => 'NOT_FOUND', 'data' => $data];
            }
            throw new Exception('退款查询失败: ' . ($code !== '' ? $code . '：' : '') . ($data['message'] ?? $e->getMessage()));
        } catch (\Throwable $e) {
            throw new Exception('退款查询失败: ' . $e->getMessage());
        }
    }

    /**
     * 关闭订单
     * @param string $order_no 商户订单号
     * @return mixed
     */
    public function close($order_no)
    {
        if ($this->useV3) {
            return $this->closeV3($order_no);
        }
        return $this->closeV2($order_no);
    }

    /**
     * v2 关闭订单
     */
    protected function closeV2($order_no)
    {
        return $this->app->order->close($order_no);
    }

    /**
     * v3 关闭订单
     */
    protected function closeV3($order_no)
    {
        try {
            $instance = $this->getV3Instance();

            $payload = [
                'mchid' => $this->config['mch_id']
            ];

            $resp = $instance
                ->chain('v3/pay/transactions/out-trade-no/' . $order_no . '/close')
                ->post(['json' => $payload]);

            return json_decode($resp->getBody(), true);

        } catch (\Exception $e) {
            return ['return_code' => 'FAIL', 'errMsg' => $e->getMessage()];
        }
    }
    public function notify($params)
    {
        if ($this->useV3) {
            return $this->notifyV3($params);
        }
        return $this->notifyV2($params);
    }

    /**
     * v2 回调
     */
    protected function notifyV2($params)
    {
        if ($params['return_code'] == 'SUCCESS' && $params['result_code'] == 'SUCCESS') {
            // v2 回调签名校验，防止伪造支付成功通知
            if (!$this->verifyV2Sign($params)) {
                Log::write('v2 回调签名校验失败: ' . ($params['out_trade_no'] ?? ''));
                return false;
            }
            return $params['out_trade_no'];
        }
        return false;
    }

    /**
     * v2 回调签名校验（支持 MD5 / HMAC-SHA256）
     * @param array $params 回调参数（含 sign）
     * @return bool
     */
    protected function verifyV2Sign($params)
    {
        $key = isset($this->config['key']) ? (string)$this->config['key'] : '';
        if (empty($key) || empty($params['sign'])) {
            return false;
        }
        $sign = (string)$params['sign'];
        $signType = isset($params['sign_type']) ? strtoupper((string)$params['sign_type']) : 'MD5';
        unset($params['sign']);
        ksort($params);
        $string = '';
        foreach ($params as $k => $v) {
            if ($v === '' || $v === null) {
                continue;
            }
            $string .= $k . '=' . $v . '&';
        }
        $string .= 'key=' . $key;
        if ($signType == 'HMAC-SHA256') {
            $calc = strtoupper(hash_hmac('sha256', $string, $key));
        } else {
            $calc = strtoupper(md5($string));
        }
        return hash_equals($calc, strtoupper($sign));
    }

    /**
     * v3 回调
     */
    protected function notifyV3($params)
    {
        if (isset($params['trade_state']) && $params['trade_state'] == 'SUCCESS') {
            return $params['out_trade_no'];
        }
        return false;
    }

    /**
     * 解密回调通知
     */
    public function decryptNotify($notify_data)
    {
        try {
            $json = json_decode($notify_data, true);

            $ciphertext = $json['resource']['ciphertext'];
            $nonce = $json['resource']['nonce'];
            $associated_data = $json['resource']['associated_data'];

            $plaintext = $this->decryptToString(
                $associated_data,
                $nonce,
                $ciphertext
            );

            return json_decode($plaintext, true);

        } catch (\Exception $e) {
            throw new Exception('回调解密失败: ' . $e->getMessage());
        }
    }

    /**
     * 验证 v3 回调签名
     * 支持平台证书模式(cert)和平台公钥模式(public_key)
     * @param string $body      原始请求体
     * @param array  $headers   HTTP 头信息
     * @return bool
     */
    public function verifySign($body, $headers)
    {
        $timestamp = $headers['wechatpay-timestamp'] ?? '';
        $nonce = $headers['wechatpay-nonce'] ?? '';
        $signature = $headers['wechatpay-signature'] ?? '';
        $serial = $headers['wechatpay-serial'] ?? '';
        $message = $timestamp . "\n" . $nonce . "\n" . $body . "\n";

        // 校验回调头参数完整性
        if (empty($timestamp) || empty($nonce) || empty($signature) || empty($serial)) {
            Log::write('v3验签失败: 回调头参数不完整 timestamp=' . ($timestamp ?: '空') . ' nonce=' . ($nonce ?: '空') . ' signature=' . ($signature ? '有' : '空') . ' serial=' . ($serial ?: '空'));
            return false;
        }

        // 校验 timestamp 是否在合理时间窗口内（5分钟），防止重放攻击
        if (abs(time() - intval($timestamp)) > 300) {
            Log::write('v3验签失败: 时间戳不在允许窗口内 timestamp=' . $timestamp . ' server_time=' . time());
            return false;
        }

        Log::write('v3验签诊断: timestamp=' . $timestamp
            . ' nonce=' . $nonce
            . ' signatureLen=' . strlen($signature)
            . ' serial=' . $serial
            . ' bodyLen=' . strlen($body)
            . ' bodyMd5=' . md5($body)
            . ' platform_mode=' . ($this->config['platform_mode'] ?? 'cert')
            . ' mch_id=' . ($this->config['mch_id'] ?? '')
            . ' cfg_public_key_serial=' . ($this->config['platform_public_key_serial'] ?? ''));

        try {
            $platformPublicKeyInstance = null;

            // 兼容验签：根据回调头 Wechatpay-Serial 判断用平台证书还是公钥验签
            // 公钥ID以 "PUB_KEY_ID_" 开头，平台证书序列号为纯十六进制
            // PUB_KEY_ID_0116024032822026052900381731001201
            $isPublicKeySerial = (strpos($serial, 'PUB_KEY_ID_') === 0);

            if ($isPublicKeySerial) {
                // 使用微信支付公钥验签
                $publicKeyPath = $this->config['platform_public_key_path'] ?? '';
                $publicKeySerial = $this->config['platform_public_key_serial'] ?? '';

                if (empty($publicKeyPath) || empty($publicKeySerial)) {
                    Log::write('v3验签失败: 回调使用公钥签名但未配置公钥 serial=' . $serial);
                    return false;
                }

                if ($publicKeySerial !== $serial) {
                    Log::write('v3验签失败: 回调公钥ID(' . $serial . ')与配置的公钥ID(' . $publicKeySerial . ')不匹配');
                    return false;
                }

                if (file_exists($publicKeyPath)) {
                    $platformPublicKeyInstance = Rsa::from('file://' . $publicKeyPath, Rsa::KEY_TYPE_PUBLIC);
                } else {
                    $platformPublicKeyInstance = $this->loadPublicKeyFromRemote($publicKeyPath);
                }
            } else {
                // 使用平台证书验签
                $certDir = app()->getRootPath() . 'public/attachment/cert/';
                $certPath = $certDir . 'wechatpay_' . $serial . '.pem';

                if (!file_exists($certPath)) {
                    Log::write('v3验签失败: HTTP-Serial(' . $serial . ')对应的平台证书文件不存在 mch_id=' . $this->config['mch_id'] . '，请执行 getFormCert 下载平台证书');
                    return false;
                }

                Log::write('v3验签: 证书路径=' . $certPath . ' 存在= true');
                $platformFilePath = 'file://' . $certPath;
                $platformPublicKeyInstance = Rsa::from($platformFilePath, Rsa::KEY_TYPE_PUBLIC);

                $pemSerial = PemUtil::parseCertificateSerialNo($platformFilePath);
                Log::write('v3验签: PEM内序列号=' . $pemSerial . ' HTTP-Serial=' . $serial . ' 匹配=' . ($pemSerial === $serial ? 'true' : 'false'));
                Log::write('v3验签: 证书文件MD5=' . md5_file($certPath));
            }

            $result = Rsa::verify($message, $signature, $platformPublicKeyInstance);
            Log::write('v3验签结果: ' . ($result ? '成功' : '失败') . ' serial=' . $serial . ' mode=' . ($isPublicKeySerial ? 'public_key' : 'cert'));
            return $result;
        } catch (\Exception $e) {
            Log::write('v3 验签异常: ' . $e->getMessage() . ' HTTP-Serial:' . $serial);
            return false;
        }
    }

    /**
     * @title 商户订单号查询订单
     * @param $order_no
     * @return mixed
     */
    public function queryByOutTradeNumber($order_no)
    {
        if ($this->useV3) {
            return $this->queryByOutTradeNumberV3($order_no);
        }
        return $this->queryByOutTradeNumberV2($order_no);
    }

    /**
     * v2 商户订单号查询订单
     */
    protected function queryByOutTradeNumberV2($order_no)
    {
        return $this->app->order->queryByOutTradeNumber($order_no);
    }

    /**
     * v3 商户订单号查询订单
     */
    protected function queryByOutTradeNumberV3($order_no)
    {
        try {
            $instance = $this->getV3Instance();

            $resp = $instance
                ->chain('v3/pay/transactions/out-trade-no/' . $order_no)
                ->get([
                    'query' => ['mchid' => $this->config['mch_id']]
                ]);

            return json_decode($resp->getBody(), true);

        } catch (\Exception $e) {
            return ['return_code' => 'FAIL', 'errMsg' => $e->getMessage()];
        }
    }

    /**
     * @title 企业付款到零钱
     * @param $data
     * @return mixed
     */
    public function toBalance($data)
    {
        return $this->app->transfer->toBalance($data);
    }

    /**
     * 商家转账到零钱
     */
    public function toBalanceV3($data)
    {
        try {
            $instance = $this->getV3Instance();

            $resp = $instance
                ->chain('v3/transfer/batches')
                ->post(['json' => $data]);

            return [
                'return_code' => 'SUCCESS',
                'result_code' => 'SUCCESS',
                'status_code' => $resp->getStatusCode(),
                'body' => json_decode($resp->getBody(), true)
            ];
        } catch (\Exception $e) {
            return [
                'errCode' => 0,
                'errMsg' => $e->getMessage()
            ];
        }
    }

    /**
     * 商家转账
     */
    public function transferV3($data)
    {
        try {
            $instance = $this->getV3Instance();

            $resp = $instance
                ->chain('/v3/fund-app/mch-transfer/transfer-bills')
                ->post(['json' => $data]);

            return [
                'status_code' => $resp->getStatusCode(),
                'body' => json_decode($resp->getBody(), true)
            ];
        } catch (\Exception $e) {
            return [
                'errCode' => 0,
                'errMsg' => $e->getMessage()
            ];
        }
    }

    /**
     * @title 商家转账取消
     * @param $out_bill_no
     * @return mixed
     */
    public function cancelTransfer($out_bill_no)
    {
        try {
            $instance = $this->getV3Instance();

            $resp = $instance
                ->chain("/v3/fund-app/mch-transfer/transfer-bills/out-bill-no/{$out_bill_no}/cancel")
                ->post();

            return [
                'status_code' => $resp->getStatusCode(),
                'body' => json_decode($resp->getBody(), true)
            ];
        } catch (\Exception $e) {
            Log::write('转账取消失败 out_bill_no=' . $out_bill_no . ' error=' . $e->getMessage());
            return [
                'status_code' => 0,
                'error' => $e->getMessage()
            ];
        }
    }

    /**
     * 获取APIv3微信支付平台证书
     * 首次手动下载命令（在vendor/wechatpay/wechatpay目录下执行）
     * composer exec CertificateDownloader.php -- -m 商户号 -s 商户API证书序列号 -f 商户的私钥文件 -k ApiV3Key -o 保存的路径
     * 完整示范
     * composer exec CertificateDownloader.php -- -m 1602403282 -s 1C5A97B726EB7EA5EC1212E0CEC14C758C1B427A -f /www/wwwroot/demo.t6.muucmf.cc/public/attachment/file/20230610/30b866b787758af61351edef055206e8.pem -k E0DBCB26C939DEA508A33988CEAFAE79 -o /www/wwwroot/demo.t6.muucmf.cc/public/attachment/cert
     */
    public function getFormCert()
    {
        $instance = $this->getV3Instance();

        $resp = $instance->chain('v3/certificates')->get(
            ['debug' => false]
        );

        $res = json_decode($resp->getBody(), true);

        if (is_array($res) && !empty($res['data'])) {
            foreach ($res['data'] as $v) {
                $cert_content = $this->decryptToString($v['encrypt_certificate']['associated_data'], $v['encrypt_certificate']['nonce'], $v['encrypt_certificate']['ciphertext']);

                $path = app()->getRootPath() . 'public/attachment/cert/wechatpay_' . $v['serial_no'] . '.pem';
                @file_put_contents($path, $cert_content);
                chmod($path, 0644);
            }
            return '证书更新成功，共' . count($res['data']) . '个';
        }

        return '未获取到平台证书数据';
    }

    const KEY_LENGTH_BYTE = 32;
    const AUTH_TAG_LENGTH_BYTE = 16;
    /**
     * Decrypt AEAD_AES_256_GCM ciphertext
     *
     * @param string    $associatedData     AES GCM additional authentication data
     * @param string    $nonceStr           AES GCM nonce
     * @param string    $ciphertext         AES GCM cipher text
     *
     * @return string|bool      Decrypted string on success or FALSE on failure
     */
    public function decryptToString($associatedData, $nonceStr, $ciphertext)
    {
        $ciphertext = \base64_decode($ciphertext);
        if (strlen($ciphertext) <= self::AUTH_TAG_LENGTH_BYTE) {
            return false;
        }

        // APIv3 密钥必须为 32 位，提前校验并给出可定位的错误，避免底层 sodium 抛参数长度异常
        $key = (string)($this->config['key'] ?? '');
        if (strlen($key) !== self::KEY_LENGTH_BYTE) {
            throw new \RuntimeException('APIv3密钥长度错误：应为32位，当前' . strlen($key) . '位，请到后台「支付参数配置」核对微信商户APIv3密钥');
        }

        // ext-sodium (default installed on >= PHP 7.2)
        if (function_exists('\sodium_crypto_aead_aes256gcm_is_available') && \sodium_crypto_aead_aes256gcm_is_available()) {
            return \sodium_crypto_aead_aes256gcm_decrypt($ciphertext, $associatedData, $nonceStr, $key);
        }

        // openssl (PHP >= 7.1 support AEAD)
        if (PHP_VERSION_ID >= 70100 && in_array('aes-256-gcm', \openssl_get_cipher_methods())) {
            $ctext = substr($ciphertext, 0, -self::AUTH_TAG_LENGTH_BYTE);
            $authTag = substr($ciphertext, -self::AUTH_TAG_LENGTH_BYTE);

            return \openssl_decrypt(
                $ctext,
                'aes-256-gcm',
                $key,
                \OPENSSL_RAW_DATA,
                $nonceStr,
                $authTag,
                $associatedData
            );
        }

        throw new \RuntimeException('AEAD_AES_256_GCM需要PHP 7.1以上或者安装libsodium-php');
    }
}