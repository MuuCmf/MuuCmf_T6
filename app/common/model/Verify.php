<?php

namespace app\common\model;

use app\common\service\RateLimiter;
use think\Model;

class Verify extends Model
{
    /** 验证码有效期（秒） */
    const EXPIRE = 900;
    /** 允许的最大错误次数 */
    const FAIL_MAX = 5;
    /** 错误次数超限后的锁定时长（秒） */
    const FAIL_LOCK = 900;

    protected $tableName = 'verify';
    protected $autoWriteTimestamp = true;
    // 关闭自动写入update_time字段
    protected $updateTime = false;

    /**
     * 最近一次校验失败原因
     * @var string
     */
    public $error = '';

    /**
     * 写入验证码随机数
     */
    public function addVerify($account, $type, $uid = 0)
    {
        $uid = $uid ? $uid : is_login();
        if ($type == 'mobile' || $type == 'email') {
            // 使用加密安全随机数，避免 mt_rand 可预测
            $verify = (string) random_int(100000, 999999);
        } else {
            $verify = create_rand(32);
        }

        $this->where(['account' => $account, 'type' => $type])->delete();
        $data['verify'] = $verify;
        $data['account'] = $account;
        $data['type'] = $type;
        $data['uid'] = $uid;

        $res = $this->save($data);
        if (!$res) {
            return false;
        }
        return $verify;
    }


    /**
     * 检测验证码
     *
     * @param      <type>   $account  The account
     * @param      <type>   $type     The type
     * @param      <type>   $verify   The verify
     * @param      <type>   $uid      The uid
     *
     * @return     boolean  ( description_of_the_return_value )
     */
    public function checkVerify($account, $type, $verify)
    {
        $this->error = '';
        $failKey = RateLimiter::key('verify', 'fail', md5($account . '|' . $type));

        // 错误次数超限直接拒绝，避免 6 位数字验证码被脚本爆破
        if (RateLimiter::current($failKey) >= self::FAIL_MAX) {
            $this->error = '验证码错误次数过多，请15分钟后再试';
            return false;
        }

        $data = $this->where(['account' => $account, 'type' => $type, 'verify' => $verify])->find();

        if (!$data) {
            $this->recordFail($failKey);
            $this->error = '验证码错误或已失效';
            return false;
        }

        // 检查验证码是否过期
        if ($data['create_time'] < time() - self::EXPIRE) {
            $this->where(['account' => $account, 'type' => $type])->delete();
            $this->recordFail($failKey);
            $this->error = '验证码已过期';
            return false;
        }

        $this->where(['account' => $account, 'type' => $type])->delete();
        $this->where('create_time', '<=', get_some_day(1))->delete();
        // 校验通过后清零错误次数
        RateLimiter::forget($failKey);

        return true;
    }

    /**
     * 记录一次校验失败
     *
     * @param string $key 失败计数键
     * @return void
     */
    protected function recordFail(string $key): void
    {
        RateLimiter::attempt($key, self::FAIL_MAX, self::FAIL_LOCK);
    }

    /**
     * 发送短信
     *
     * 统一转调消息中心（模板 common.verify_code，安全级别）：
     * 走同一套模板渲染、服务商适配与发送记录。
     *
     * 服务商模板 ID 只来自消息模板的短信渠道配置，不再读取扩展配置里的全局「短信模板」。
     * 返回值保持历史结构（Message / SendStatusSet），兼容既有调用方。
     *
     * @param string $PhoneNumbers 手机号
     * @param string $code         验证码
     * @return array
     */
    public function sendSms($PhoneNumbers, $code)
    {
        try {
            $res = \app\common\service\message\MessageCenter::sendNowToMobile(
                'common.verify_code',
                (string)$PhoneNumbers,
                ['code' => (string)$code],
                ['channels' => ['sms'], 'is_test' => 0]
            );
        } catch (\Throwable $e) {
            trace('[verify] sendSms failed: ' . $e->getMessage(), 'error');
            $res = [
                'success'    => false,
                'error_code' => 'send_failed',
                'error_msg'  => $e->getMessage(),
            ];
        }

        if (!is_array($res)) {
            $res = [
                'success'    => false,
                'error_code' => 'send_failed',
                'error_msg'  => '短信发送失败',
            ];
        }

        // 兼容历史调用方：按服务商响应结构补齐 Message / SendStatusSet
        if (!array_key_exists('Message', $res)) {
            $res['Message'] = !empty($res['success'])
                ? 'OK'
                : ((string)($res['error_msg'] ?? '') ?: '短信发送失败');
        }
        if (!array_key_exists('SendStatusSet', $res)) {
            $res['SendStatusSet'] = [[
                'Code'     => !empty($res['success']) ? 'Ok' : ((string)($res['error_code'] ?? '') ?: 'Failed'),
                'Message'  => $res['Message'],
                'SerialNo' => '',
            ]];
        }

        return $res;
    }

    /**
     * 发送邮箱验证码
     *
     * 统一转调消息中心（模板 common.verify_code，邮件渠道）：
     * 与短信验证码共用模板渲染、发送记录与失败口径。
     *
     * @param string $email 收件邮箱
     * @param string $code  验证码
     * @return array
     */
    public function sendEmail($email, $code)
    {
        try {
            return \app\common\service\message\MessageCenter::sendNowToEmail(
                'common.verify_code',
                (string)$email,
                ['code' => (string)$code],
                ['channels' => ['email'], 'is_test' => 0]
            );
        } catch (\Throwable $e) {
            trace('[verify] sendEmail failed: ' . $e->getMessage(), 'error');
            return [
                'success'    => false,
                'error_code' => 'send_failed',
                'error_msg'  => $e->getMessage(),
            ];
        }
    }
}
