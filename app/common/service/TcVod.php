<?php

namespace app\common\service;

use think\Exception;

/**
 * 腾讯云点播签名计算
 */
class TcVod
{
    /**
     * 获取签名
     * @throws Exception
     */
    public function getSignature()
    {
        // 获取配置并验证
        $secretId = trim(config('extend.VOD_TENCENT_SECRETID'));
        $secretKey = trim(config('extend.VOD_TENCENT_SECRETKEY'));
        $subAppId = trim(config('extend.VOD_TENCENT_SUBAPPID'));

        // 验证必要配置是否存在
        if (empty($secretId) || empty($secretKey)) {
            throw new Exception('腾讯云点播配置缺失：secretId 或 secretKey');
        }

        // 确定签名的当前时间和失效时间
        $current = time();
        $expired = intval($current + 86400);  // 签名有效期：1天

        // 向参数列表填入参数
        $arg_list = [
            "secretId" => $secretId,
            "currentTimeStamp" => $current,
            "expireTime" => $expired,
            "random" => rand(),
            "vodSubAppId" => !empty($subAppId) ? intval($subAppId) : 0,
            "oneTimeValid" => 1
        ];
        // 判断是否开启上传后转码加密任务流
        $procedure = config('extend.VOD_TENCENT_PROCEDURE');
        $procedureName = config('extend.VOD_TENCENT_PROCEDURE_NAME');
        if ($procedure == 1 && !empty($procedureName)) {
            $arg_list['procedure'] = $procedureName; // 系统预置任务流
        }
        // 字典序排序
        ksort($arg_list);
   
        // 计算签名
        $original = http_build_query($arg_list);
        $signature = base64_encode(hash_hmac('sha1', $original, $secretKey, true) . $original);
        return $signature;
    }

    /**
     * 获取腾讯云点播KEY防盗链完整url
     * @ $exper 试看时间 单位（秒）
     */
    public function getKeyMediaUrl($media_url, $exper = 0)
    {
        $media_url = (string)$media_url;
        $key = (string)config('extend.VOD_TENCENT_KEY_VALUE');
        // 空地址或缺少防盗链 Key 时直接返回，避免生成只有查询串的无效播放地址
        if ($media_url === '' || $key === '') {
            return $media_url;
        }

        try {
            // 用 URL 路径解析签名目录，避免 explode 受协议、端口、自定义域名层级影响
            $path = parse_url($media_url, PHP_URL_PATH);
            $dirs = array_values(array_filter(explode('/', (string)$path), 'strlen'));
            // 至少要有「目录 + 文件名」两段
            if (count($dirs) < 2) {
                return $media_url;
            }
            // 保持原有签名口径：取路径前两级目录（标准 VOD 地址即文件所在完整目录）
            $dir = '/';
            for ($i = 0; $i < min(2, count($dirs) - 1); $i++) {
                $dir .= $dirs[$i] . '/';
            }

            $t = dechex(time() + 7200);
            $exper = intval($exper);
            if ($exper > 0) {
                $sign = md5($key . $dir . $t . $exper);
                $query = 't=' . $t . '&exper=' . $exper . '&sign=' . $sign;
            } else {
                $sign = md5($key . $dir . $t);
                $query = 't=' . $t . '&sign=' . $sign;
            }

            // 地址已带 query 时用 & 拼接，否则会出现两个 ? 导致签名失效
            $separator = (strpos($media_url, '?') === false) ? '?' : '&';
            return $media_url . $separator . $query;
        } catch (\Throwable $e) {
            return $media_url;
        }
    }

    /**
     * Psign
     * 腾讯云播放器签名
     * 试看时长，单位为秒，以十进制表示。
     * 如果要指定试看时长，时长必须不小于30秒。
     * 具体含义和取值参见 防盗链参数 中的 exper 参数。
     */
    public function getPsign($fileId, $exper = 0)
    {
        //[
        //     "appId" => 1500000532
        //     "fileId" => "5145403700194756531"
        //     "contentInfo" => [
        //         "audioVideoType" => "ProtectedAdaptive"
        //         "drmAdaptiveInfo" => [
        //         "privateEncryptionDefinition" => 13
        //          ]
        //     ]
        //     "currentTimeStamp" => 1758852259
        //     "expireTimeStamp" => 1758859459
        //     "urlAccessInfo" => [
        //         "exper" => 0
        //         "t" => "68d610c3"
        //     ]
        // ]
        $subAppId = config('extend.VOD_TENCENT_SUBAPPID');
        $key = config('extend.VOD_TENCENT_PLAYER_KEY');

        $currentTime = time();
        $psignExpire = $currentTime + 7200; // 可任意设置过期时间，示例1h
        $urlTimeExpire = dechex($psignExpire); // 可任意设置过期时间，16进制字符串形式，示例1h

        // 判断是否开启上传后转码加密任务流
        $procedure = config('extend.VOD_TENCENT_PROCEDURE');
        $procedure_name = config('extend.VOD_TENCENT_PROCEDURE_NAME');

        // 当前支持的转码任务流 仅支持 SimpleAesEncryptPreset 和 WidevineFairPlayPreset
        if ($procedure == 1 && 
        !empty($procedure_name) && 
        ($procedure_name == 'SimpleAesEncryptPreset' || $procedure_name == 'WidevineFairPlayPreset')) {
            // 私有加密或 DRM 保护的 转自适应码流 输出。
            $audioVideoType = 'ProtectedAdaptive';
        } else {
            // 上传 的原始音视频。
            $audioVideoType = 'Original';
        }

        $contentInfo["audioVideoType"] = $audioVideoType;
        if ($procedure == 1 && $procedure_name == 'SimpleAesEncryptPreset') {
            $contentInfo["drmAdaptiveInfo"]["privateEncryptionDefinition"] = 12;
        }
        if ($procedure == 1 && $procedure_name == 'WidevineFairPlayPreset') {
            // 私有加密或 DRM 保护的不支持试看时间
            $exper = 0;
            $contentInfo["drmAdaptiveInfo"]["widevineDefinition"] = 13;
            // fairPlay 暂不支持
            // $contentInfo["drmAdaptiveInfo"]["fairPlayDefinition"] = 11;
        }

        $urlAccessInfo = [
            "exper" => $exper,
            "t" => $urlTimeExpire,
            "rlimit" => 1,
            "scheme" => "HTTPS"
        ];

        $drmLicenseInfo = [
            "expireTimeStamp" => $psignExpire
        ];

        $payload = [
            "appId" => intval($subAppId),
            "fileId" => $fileId,
            "contentInfo" => $contentInfo,
            "currentTimeStamp" => $currentTime,
            "expireTimeStamp" => $psignExpire,
            "urlAccessInfo" => $urlAccessInfo,
            "drmLicenseInfo" => $drmLicenseInfo
        ];

        $jwt = \Firebase\JWT\JWT::encode($payload, $key, 'HS256');

        return $jwt;
    }

    /**
     * 查询云点播媒体信息（DescribeMediaInfos）
     *
     * 供上传成功后回写附件时校验 fileId 是否真实存在于当前子应用，避免客户端伪造。
     * 复用仓库内置的 tencentcloud/common SDK（CommonClient），无需额外安装 vod 包。
     *
     * @param string[] $fileIds
     * @return array Response 体（含 MediaInfoSet）
     * @throws Exception 配置缺失或接口调用失败
     */
    public function describeMediaInfos(array $fileIds): array
    {
        $secretId = trim((string)config('extend.VOD_TENCENT_SECRETID'));
        $secretKey = trim((string)config('extend.VOD_TENCENT_SECRETKEY'));
        if ($secretId === '' || $secretKey === '') {
            throw new Exception('腾讯云点播配置缺失：secretId 或 secretKey');
        }

        $fileIds = array_values(array_filter(array_map(static function ($id) {
            return trim((string)$id);
        }, $fileIds), static function ($id) {
            return $id !== '';
        }));
        if (empty($fileIds)) {
            return ['MediaInfoSet' => []];
        }

        try {
            $credential = new \TencentCloud\Common\Credential($secretId, $secretKey);
            $profile = new \TencentCloud\Common\Profile\ClientProfile();
            $httpProfile = new \TencentCloud\Common\Profile\HttpProfile();
            $httpProfile->setEndpoint('vod.tencentcloudapi.com');
            $httpProfile->setReqTimeout(5);
            $profile->setHttpProfile($httpProfile);
            $profile->setSignMethod(\TencentCloud\Common\Profile\ClientProfile::$SIGN_TC3_SHA256);

            $client = new \TencentCloud\Common\CommonClient('vod', '2018-07-17', $credential, 'ap-guangzhou', $profile);

            $params = ['FileIds' => array_slice($fileIds, 0, 10)];
            $subAppId = (int)config('extend.VOD_TENCENT_SUBAPPID');
            if ($subAppId > 0) {
                $params['SubAppId'] = $subAppId;
            }

            return $client->callJson('DescribeMediaInfos', $params);
        } catch (\Throwable $e) {
            throw new Exception('云点播媒体信息查询失败：' . $e->getMessage());
        }
    }
}