<?php

namespace app\api\controller;

use app\common\model\Member as MemberModel;
use app\common\model\Verify as VerifyModel;
use app\common\controller\Common;
use app\common\service\RateLimiter;
use app\common\service\SliderCaptcha;
use think\facade\Log;

/**
 * 验证码接口
 */
class Verify extends Common
{
    protected $MemberModel;
    protected $VerifyModel;
    protected $SliderCaptcha;

    /**
     * 构造方法
     * @access public
     */
    public function __construct()
    {
        parent::__construct();
        $this->MemberModel   = new MemberModel();
        $this->VerifyModel   = new VerifyModel();
        $this->SliderCaptcha = new SliderCaptcha();
    }

    /**
     * 获取滑块验证挑战
     *
     * 后台关闭「验证码发送滑块验证」时返回 required=false，前端直接发码；
     * 开启时只下发背景图与拼图块地址，缺口坐标保留在服务端缓存中。
     *
     * @return \think\Response
     */
    public function challenge()
    {
        if (!$this->SliderCaptcha->enabled()) {
            return $this->success('ok', ['required' => false]);
        }

        $ip  = (string) request()->ip();
        $cfg = config('slider');
        $ipHash = md5($ip);

        $minute = RateLimiter::attempt(
            RateLimiter::key('verify', 'slider_challenge_min', $ipHash),
            (int) ($cfg['challenge_ip_min'] ?? 10),
            60
        );
        $hour = RateLimiter::attempt(
            RateLimiter::key('verify', 'slider_challenge_hour', $ipHash),
            (int) ($cfg['challenge_ip_hour'] ?? 100),
            3600
        );
        if (!$minute['allowed'] || !$hour['allowed']) {
            return $this->error('请求过于频繁，请稍后再试');
        }

        try {
            $data = $this->SliderCaptcha->create(
                substr(strtolower(trim((string) input('get.scene', '', 'trim'))), 0, 20),
                $ipHash
            );
        } catch (\Throwable $e) {
            Log::record('Verify API: slider challenge failed - ' . $e->getMessage(), 'error');
            return $this->error('滑块验证加载失败，请稍后重试');
        }

        $imageUrl = rtrim((string) request()->domain(), '/') . '/api/verify/challenge_image';

        return $this->success('ok', [
            'required' => true,
            'id'       => $data['id'],
            'bg'       => $imageUrl . '?id=' . $data['id'] . '&t=bg',
            'slider'   => $imageUrl . '?id=' . $data['id'] . '&t=slider',
            'y'        => $data['y'],
            'width'    => $data['width'],
            'height'   => $data['height'],
            'piece'    => $data['piece'],
            'expire'   => $data['expire'],
        ]);
    }

    /**
     * 输出滑块验证图片
     *
     * 图片地址自带挑战 ID，不依赖 cookie / session，小程序 <image> 也能直接使用。
     *
     * @return \think\Response
     */
    public function challengeImage()
    {
        $id   = (string) input('get.id', '', 'trim');
        $type = (string) input('get.t', 'bg', 'trim');

        $binary = $this->SliderCaptcha->image($id, $type === 'slider' ? 'slider' : 'bg');
        if ($binary === '') {
            return response('', 404);
        }

        return response($binary, 200, [
            'Content-Type'  => 'image/png',
            // 图片按挑战 ID 唯一生成，短期缓存可让前端预加载直接复用，避免重载时闪白
            'Cache-Control' => 'private, max-age=60',
        ]);
    }

    /**
     * 提交滑块验证
     *
     * @return \think\Response
     */
    public function challengeVerify()
    {
        if (!$this->SliderCaptcha->enabled()) {
            return $this->error('滑块验证未开启');
        }

        $ip     = (string) request()->ip();
        $ipHash = md5($ip);
        $cfg    = config('slider');

        $limit = RateLimiter::attempt(
            RateLimiter::key('verify', 'slider_verify_min', $ipHash),
            (int) ($cfg['verify_ip_min'] ?? 10),
            60
        );
        if (!$limit['allowed']) {
            return $this->error('请求过于频繁，请稍后再试');
        }

        $id    = (string) input('post.id', '', 'trim');
        $x     = (float) input('post.x', 0);
        $track = input('post.track', []);
        if (is_string($track)) {
            $decoded = json_decode($track, true);
            $track   = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($track)) {
            $track = [];
        }

        $result = $this->SliderCaptcha->verify($id, $x, $track, $ipHash);
        if (!$result['ok']) {
            Log::record("Verify API: slider rejected - IP: {$ip}, Reason: {$result['msg']}", 'info');
            return $this->error($result['msg']);
        }

        return $this->success('ok', [
            'ticket' => $result['ticket'],
            'expire' => (int) ($cfg['ticket_ttl'] ?? 120),
        ]);
    }

    /**
     * 人机校验（滑块凭证）
     *
     * 后台关闭滑块验证时直接放行，走上线初期的紧急降级通道。
     *
     * @param string $ip 客户端 IP
     * @return string 通过返回空字符串，否则返回错误提示
     */
    private function checkHuman($ip)
    {
        if (!$this->SliderCaptcha->enabled()) {
            return '';
        }

        return $this->SliderCaptcha->consumeTicket(
            (string) input('post.captcha_ticket', '', 'trim'),
            md5((string) $ip)
        );
    }

    /**
     * 标记发送成功：写入服务端冷却，清理账号分钟计数
     *
     * @param string $account    账号
     * @param string $type       类型
     * @param int    $resend     冷却秒数
     * @return void
     */
    private function markSent($account, $type, $resend)
    {
        $subject = md5($account . '|' . $type);
        RateLimiter::attempt(RateLimiter::key('verify', 'cooldown', $subject), 1, $resend);
    }

    /**
     * sendVerify 发送验证码
     *
     * @return \think\Response
     */
    public function send()
    {
        $account = input('post.account', '', 'text');
        $type = input('post.type', '', 'text');
        if (empty($type)) {
            return $this->error('缺少参数');
        }
        $type = $type == 'mobile' ? 'mobile' : 'email';
        $type_str = $type == 'mobile' ? '手机号' : 'email';
        if (empty($account)) {
            return $this->error($type_str . '不能为空');
        }
        // 判断格式类型
        $check_email = preg_match("/[a-z0-9_\-\.]+@([a-z0-9_\-]+?\.)+[a-z]{2,3}/i", $account);
        // 手机号按真实手机号格式校验，与前端 ^1[3-9]\d{9}$ 保持一致
        $check_mobile = check_mobile_format($account);
        if ($type == 'email' && !$check_email) {
            return $this->error('邮箱格式错误');
        }
        if ($type == 'mobile' && !$check_mobile) {
            return $this->error('手机格式错误');
        }

        $time = time();
        $ip = (string) request()->ip();
        $subject = md5($account . '|' . $type);
        $resend = (int) config('extend.SMS_RESEND');
        if ($resend <= 0) {
            $resend = 60;
        }

        // 1. 冷却（服务端计数，丢弃 cookie / 换 IP 都无法绕过）
        //    冷却期内不下发验证码，但要回传剩余秒数，避免前端误以为已发送而空等
        $cooldownKey = RateLimiter::key('verify', 'cooldown', $subject);
        if (RateLimiter::current($cooldownKey) > 0) {
            $retryAfter = RateLimiter::ttl($cooldownKey);
            if ($retryAfter <= 0) {
                $retryAfter = $resend;
            }
            return $this->success('验证码已发送，请勿重复获取', ['resend_after' => $retryAfter]);
        }

        // 2. 人机校验：必须携带滑块验证通过后签发的凭证
        $humanError = $this->checkHuman($ip);
        if ($humanError !== '') {
            Log::record("Verify API: slider ticket rejected - Account: {$account}, Type: {$type}, IP: {$ip}, Reason: {$humanError}", 'info');
            return $this->error($humanError);
        }

        // 3. 多维原子限流：IP 分钟/小时，账号分钟/小时/天
        $rules = [
            ['send_ip_min',   md5($ip),    10, 60],
            ['send_ip_hour',  md5($ip),    60, 3600],
            ['send_acc_min',  $subject,    1,  60],
            ['send_acc_hour', $subject,    5,  3600],
            ['send_acc_day',  $subject,    10, 86400],
        ];
        foreach ($rules as $rule) {
            $rl = RateLimiter::attempt(RateLimiter::key('verify', $rule[0], $rule[1]), $rule[2], $rule[3]);
            if (!$rl['allowed']) {
                Log::record("Verify API: rate limited - Rule: {$rule[0]}, Account: {$account}, Type: {$type}, IP: {$ip}", 'warning');
                return $this->error('请求过于频繁，请稍后再试');
            }
        }

        // 4. 写入验证码
        $verify = $this->VerifyModel->addVerify($account, $type);
        if (!$verify) {
            RateLimiter::forget(RateLimiter::key('verify', 'send_acc_min', $subject));
            return $this->error('验证码写入失败');
        }

        // 5. 发送验证码
        switch ($type) {
            case 'mobile':
                $res = $this->VerifyModel->sendSms($account, $verify);
                // 消息中心已抹平服务商差异，统一按 Message 判断，无需再区分阿里云/腾讯云
                if (is_array($res) && ($res['Message'] ?? '') === 'OK') {
                    $this->markSent($account, $type, $resend);
                    Log::record("Verify API: SMS sent successfully - Account: {$account}, Type: {$type}, IP: {$ip}, Time: {$time}", 'info');
                    return $this->success('验证码发送成功');
                }
                $error_msg = is_array($res) ? ((string)($res['Message'] ?? '') ?: '短信发送失败') : (string)$res;
                // 发送失败释放分钟计数，避免用户被无谓锁 60 秒
                RateLimiter::forget(RateLimiter::key('verify', 'send_acc_min', $subject));
                Log::record("Verify API: SMS sent failed - Account: {$account}, Type: {$type}, IP: {$ip}, Error: {$error_msg}", 'error');
                return $this->error($error_msg);
            case 'email':
                $res = $this->VerifyModel->sendEmail($account, $verify);
                if (is_array($res) && !empty($res['success'])) {
                    $this->markSent($account, $type, $resend);
                    Log::record("Verify API: Email sent successfully - Account: {$account}, Type: {$type}, IP: {$ip}, Time: {$time}", 'info');
                    return $this->success('验证码发送成功');
                }
                $error_msg = is_array($res) ? ((string)($res['error_msg'] ?? '') ?: '邮件发送失败') : '邮件发送失败';
                RateLimiter::forget(RateLimiter::key('verify', 'send_acc_min', $subject));
                Log::record("Verify API: Email sent failed - Account: {$account}, Type: {$type}, IP: {$ip}, Error: {$error_msg}", 'error');
                return $this->error($error_msg);
        }

        RateLimiter::forget(RateLimiter::key('verify', 'send_acc_min', $subject));
        return $this->error('不支持的验证码类型');
    }
}
