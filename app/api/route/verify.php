<?php

use think\facade\Route;

Route::group('verify', function () {
    // 获取滑块验证挑战（后台关闭滑块验证时返回 required=false）
    Route::get('challenge', 'api/Verify/challenge');
    // 滑块验证图片（背景图 / 拼图块）
    Route::get('challenge_image', 'api/Verify/challengeImage');
    // 提交滑块验证，通过后签发一次性凭证
    Route::post('challenge_verify', 'api/Verify/challengeVerify');
    // 发送验证码
    Route::post('send', 'api/Verify/send');
});
