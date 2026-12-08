<?php

namespace app\api\controller;

use app\common\controller\Api;
use app\common\model\Member;
use app\common\model\MemberSync;
use thans\jwt\facade\JWTAuth;
use app\common\facade\wechat\MiniProgram as MiniProgramServer;
use app\common\model\Tominiprogram as TominiprogramModel;
use app\common\logic\Tominiprogram as TominiprogramLogic;
use \app\common\model\WechatMpConfig as WechatMpConfigModel;
use think\facade\Log;

/**
 * 微信小程序
 * Class MiniProgram
 */
class WechatMiniProgram extends Api
{
    protected MemberSync $MemberSyncModel;
    protected Member $MemberModel;
    protected $middleware = [
        'app\\common\\middleware\\CheckAuth' => ['only' => ['bindMobile']],
    ];
    function __construct()
    {
        parent::__construct();
        //初始化用户平台标识模型
        $this->MemberSyncModel = new MemberSync();
        //初始化用户模型
        $this->MemberModel = new Member();
    }

    /**
     * 获取微信小程序配置信息
     * 
     * 根据当前店铺ID获取微信小程序配置，并过滤敏感信息后返回
     * 
     * @return \think\Response 返回处理结果，成功时包含配置信息，失败时返回错误提示
     * @throws \think\Exception 当未配置微信小程序时抛出异常
     */
    public function config()
    {
        // 获取配置
        $mp_config = (new WechatMpConfigModel())->getWechatMpConfigByShopId($this->shopid);
        if (empty($mp_config)) {
            return $this->error('没有配置微信小程序');
        }

        $mp_config = $mp_config->toArray();

        unset($mp_config['secret']);
        return $this->success('success', $mp_config);
    }

    /**
     * code 换取用户信息
     * @param $code
     */
    public function code()
    {
        $code = input('code', '', 'trim');
        if (empty($code)) {
            return $this->error('code不能为空');
        }

        $result = MiniProgramServer::user($code);
        if (!isset($result['openid'])) {
            return $this->error($result['errmsg'] ?? '微信登录失败');
        }
        // 静默登录只识别已注册会员；未注册不建号、不签发 token，
        // 由前端引导用户通过 api/WechatMiniProgram/login 手动注册。
        $scope = ['weixin_h5', 'weixin_mp', 'weixin_app'];
        $sync = $this->MemberSyncModel->getDataByMap([
            ['openid', '=', $result['openid']],
            ['type', 'in', $scope],
            ['shopid', '=', $this->shopid],
        ]);
        if (!$sync && $this->shopid !== 0) {
            // 兼容 shopid=0 的存量授权记录
            $sync = $this->MemberSyncModel->getDataByMap([
                ['openid', '=', $result['openid']],
                ['type', 'in', $scope],
                ['shopid', '=', 0],
            ]);
        }
        if (!$sync) {
            return $this->error('未注册', 'unregistered');
        }

        $user = query_user($sync['uid'], ['uid', 'nickname', 'avatar', 'email', 'mobile', 'realname', 'sex', 'score']);
        // 仅正常状态（status=1）用户允许静默登录；已删除(-1)/禁用(0)一律拒绝，避免删除后仍自动签发 token
        if (is_array($user) && isset($user['status']) && (int)$user['status'] === 1) {
            $this->MemberModel->updateLogin($user['uid']);
            $token = JWTAuth::builder(['uid' => $user['uid']]);
            $token = 'Bearer ' . $token;
            $res = [
                'token'     => $token
            ];
            return $this->success('success', $res);
        }
        return $this->error('用户已禁用或删除');
    }

    /**
     * 小程序授权登录
     */
    public function login()
    {
        $params = input('param.');
        $oauth = MiniProgramServer::user($params['code']);
        if (!isset($oauth['openid'])) {
            return $this->error($oauth['errmsg'] ?? '微信登录失败');
        }
        // 手动注册：用户在弹窗填写的昵称优先落库，校验不通过直接拒绝，避免生成随机昵称
        $rawNickname = $params['nickname'] ?? '';
        if (!is_string($rawNickname)) {
            return $this->error('昵称格式不正确');
        }
        $submittedNickname = (string)filter_emoji(trim($rawNickname));
        if ($rawNickname !== '' && (
            $submittedNickname === ''
            || !preg_match('/^(?!_|\s\')[A-Za-z0-9_|\x80-\xff\s\']+$/', $submittedNickname)
        )) {
            return $this->error('昵称包含不支持的字符，请重新输入');
        }
        // encryptedData 仅用于补全昵称头像：小程序端已改用 chooseAvatar + 昵称输入，
        // 且 getUserProfile 自基础库 2.27.1 起已回收、可能返回空加密串，
        // 因此解密失败不再拦截登录，昵称头像由登录后的资料提交接口补齐
        $result = null;
        if (!empty($params['encrypted_data']) && !empty($params['iv'])) {
            try {
                $result = MiniProgramServer::decryptData($oauth['session_key'], $params['iv'], $params['encrypted_data']);
            } catch (\Throwable $e) {
                $result = null;
            }
        }
        $decrypted = is_array($result) && isset($result['openId'], $result['nickName']);
        if ($decrypted) {
            $nickname = $result['nickName'];
            if ($nickname == '微信用户') {
                $nickname = rand_nickname(config('system.USER_NICKNAME_PREFIX'));
            }
            $avatar = $result['avatarUrl'] ?? '';
            $sex = $result['gender'] ?? 0;
        } else {
            $nickname = rand_nickname(config('system.USER_NICKNAME_PREFIX'));
            $avatar = '';
            $sex = 0;
        }
        // 手动注册时优先使用用户填写的昵称；老版本客户端未传昵称时保留原有兜底逻辑
        if ($submittedNickname !== '') {
            $nickname = $submittedNickname;
        }
        $data = [
            'unionid'   => $oauth['unionid'] ?? '',
            'openid'    => $oauth['openid'],
            'nickname'  => $nickname,
            'avatar'    => $avatar,
            'sex'       => $sex,
            'shopid'    => $this->shopid,
            'oauth_type' => 'weixin_mp'
        ];
        // 统一走会员授权解析：已有记录回填 unionid、跨端按 unionid 归因，避免各端各自建号
        $user = $this->MemberModel->oauth($this->shopid, $data);

        // 签发 token 前再次校验用户状态，避免已删除/禁用账号拿到登录态
        if ($user && isset($user['status']) && (int)$user['status'] === 1) {
            $this->MemberModel->updateLogin($user['uid']);
            $token = JWTAuth::builder(['uid' => $user['uid']]);
            $token = 'Bearer ' . $token;
            return $this->success('success', ['token' => $token]);
        }

        return $this->error('用户已禁用或删除', 'login');
    }

    /**
     * 获取小程序码：适用于需要的码数量极多，或仅临时使用的业务场景
     * @return mixed
     */
    public function unlimitQrcode()
    {
        //小程序路径（仅允许页面路径字符，长度限制防止滥用第三方接口）
        $path = input('param.path');
        $path = preg_replace('/[^a-zA-Z0-9_\-\/\.]/', '', (string)$path);
        $path = substr($path, 0, 200);
        //二维码url参数
        $scene = input('param.scene', '');
        $scene = substr($scene, 0, 64);
        $width = intval(input('param.width', '500'));
        $width = min(1280, max(280, $width));
        $option = [
            'page' => $path,
            'width' => $width
        ];
        $result = MiniProgramServer::unlimitQrcode($scene, $option);
        // 发生错误时返回数组
        if (is_array($result)) {
            return $this->error('error', $result);
        }
        Header("Content-type: image/jpeg"); //直接输出显示jpg格式图片
        echo $result;
    }

    /**
     * 绑定手机号
     * 兼容两种协议：基础库 2.21.2+ 返回 phone_code（推荐），旧版本返回 iv + encrypted
     */
    public function bindMobile()
    {
        $uid = request()->uid;
        $code = input('code');
        $phoneCode = input('phone_code');
        $iv = input('iv');
        $encrypted = input('encrypted');

        try {
            $mobile = '';
            // 新协议：用 getPhoneNumber 回调的 code 换取手机号
            if (!empty($phoneCode)) {
                $mobile = $this->getMobileByPhoneCode($phoneCode);
            }
            // 旧协议兜底：用 session_key 解密 encryptedData
            if ($mobile === '' && !empty($code) && !empty($iv) && !empty($encrypted)) {
                $mobile = $this->getMobileByEncrypted($code, $iv, $encrypted);
            }
        } catch (\Throwable $e) {
            Log::write('wechat bindMobile failed: ' . $e->getMessage());
            return $this->error('获取手机号失败，请重试');
        }

        $mobile = trim((string)$mobile);
        if ($mobile === '') {
            return $this->error('获取手机号失败，请重试');
        }

        // 手机号格式校验（与 member/bind、前端 ^1[3-9]\d{9}$ 保持一致）
        if (!check_mobile_format($mobile)) {
            return $this->error('手机号格式错误');
        }

        // 唯一性校验：口径与 member/bind 一致（同店铺内不可被其他账号占用）
        $hasMobile = $this->MemberModel->where([
            ['shopid', '=', $this->shopid],
            ['mobile', '=', $mobile],
            ['uid', '<>', $uid],
        ])->count();
        if ($hasMobile) {
            return $this->error('手机号已绑定其他账号');
        }

        //保存手机号
        $res = $this->MemberModel->edit([
            'uid' => $uid,
            'mobile' => $mobile
        ]);

        if ($res) {
            return $this->success('绑定手机号成功');
        }
        return $this->error('绑定手机号失败');
    }

    /**
     * 用手机号 code 换取手机号（基础库 2.21.2+）
     * @param string $phoneCode
     * @return string
     */
    private function getMobileByPhoneCode(string $phoneCode): string
    {
        $result = MiniProgramServer::getPhoneNumber($phoneCode);
        if (!is_array($result)) {
            return '';
        }
        $info = $result['phone_info'] ?? [];
        return (string)($info['purePhoneNumber'] ?? $info['phoneNumber'] ?? '');
    }

    /**
     * 用 session_key 解密 encryptedData 取手机号（旧协议）
     * @param string $code 登录 code
     * @param string $iv
     * @param string $encrypted
     * @return string
     */
    private function getMobileByEncrypted(string $code, string $iv, string $encrypted): string
    {
        $session = MiniProgramServer::user($code);
        $sessionKey = is_array($session) ? ($session['session_key'] ?? '') : '';
        if ($sessionKey === '') {
            return '';
        }
        $data = MiniProgramServer::decryptData($sessionKey, $iv, $encrypted);
        if (!is_array($data)) {
            return '';
        }
        return (string)($data['purePhoneNumber'] ?? $data['phoneNumber'] ?? '');
    }

    /**
     * 跳转小程序列表
     */
    public function toMiniProgramLists()
    {
        $TominiprogramModel = new TominiprogramModel();
        $TominiprogramLogic = new TominiprogramLogic();
        $rows = input('rows', 10, 'intval');
        $map = [
            ['shopid', '=', $this->shopid],
            ['type', '=', 'weixin_mp']
        ];
        // 获取列表
        $lists = $TominiprogramModel->getListByPage($map, 'id DESC', '*', $rows);
        $lists = $lists->toArray();
        foreach ($lists['data'] as &$val) {
            $val = $TominiprogramLogic->formatData($val);
        }
        unset($val);

        return $this->success('SUCCESS', $lists);
    }

    /**
     * 跳转小程序数据详情
     */
    public function toMiniProgramDetail()
    {
        $id = input('id', 0, 'intval');
        if (!empty($id)) {
            $TominiprogramModel = new TominiprogramModel();
            $TominiprogramLogic = new TominiprogramLogic();
            $data = $TominiprogramModel->getDataById($id);
            $data = $TominiprogramLogic->formatData($data);

            return $this->success('SUCCESS', $data);
        }

        return $this->error('参数错误');
    }
}
