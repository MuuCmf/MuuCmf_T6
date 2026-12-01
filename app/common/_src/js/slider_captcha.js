/**
 * 滑块验证码（PC / H5 通用）
 *
 * 用法：
 * SliderCaptcha.open({
 *     scene: 'login',
 *     challengeUrl: '/api/verify/challenge',
 *     verifyUrl: '/api/verify/challenge_verify',
 *     onSuccess: function (ticket) { 发码时把 ticket 作为 captcha_ticket 回传 },
 *     onCancel: function () {}
 * });
 *
 * 后台关闭滑块验证时，challenge 返回 required=false，本脚本直接回调 onSuccess('')。
 */
(function (window, $) {
    'use strict';

    var STYLE_ID = 'muu-slider-captcha-style';
    var HANDLE_WIDTH = 48;
    var DEFAULT_TIP = '拖动滑块，使拼图与缺口对齐';

    var CSS = [
        '@keyframes muu-slider-fade{from{opacity:0}to{opacity:1}}',
        '@keyframes muu-slider-pop{from{opacity:0;transform:translateY(10px) scale(.96)}to{opacity:1;transform:none}}',
        '@keyframes muu-slider-shake{0%,100%{transform:translateX(0)}20%{transform:translateX(-6px)}40%{transform:translateX(6px)}60%{transform:translateX(-4px)}80%{transform:translateX(4px)}}',
        '@keyframes muu-slider-spin{to{transform:rotate(360deg)}}',
        '@keyframes muu-slider-check{from{opacity:0;transform:rotate(45deg) scale(.4)}to{opacity:1;transform:rotate(45deg) scale(1)}}',
        '.muu-slider-mask{position:fixed;top:0;right:0;bottom:0;left:0;z-index:99999;display:flex;align-items:center;justify-content:center;background:rgba(0,0,0,.45);animation:muu-slider-fade .18s ease-out}',
        '.muu-slider-panel{box-sizing:border-box;width:340px;max-width:calc(100vw - 40px);padding:18px 20px 16px;border-radius:12px;background:#fff;box-shadow:0 12px 40px rgba(0,0,0,.18);user-select:none;-webkit-tap-highlight-color:transparent;animation:muu-slider-pop .2s ease-out}',
        '.muu-slider-title{position:relative;margin-bottom:14px;color:#1f2329;font-size:16px;font-weight:600;text-align:center}',
        '.muu-slider-close{position:absolute;top:-4px;right:0;width:28px;height:28px;line-height:26px;border-radius:50%;color:#8f959e;font-size:20px;font-weight:400;text-align:center;cursor:pointer;transition:background-color .15s,color .15s}',
        '.muu-slider-close:hover{background:#f2f3f5;color:#1f2329}',
        '.muu-slider-stage{position:relative;overflow:hidden;border-radius:8px;background:#f5f6f7}',
        '.muu-slider-stage .muu-slider-bg{display:block;width:100%;height:100%;user-select:none;-webkit-user-drag:none}',
        '.muu-slider-stage .muu-slider-piece{position:absolute;z-index:2;pointer-events:none;user-select:none;filter:drop-shadow(0 2px 3px rgba(0,0,0,.25))}',
        '.muu-slider-loading{position:absolute;z-index:3;top:0;right:0;bottom:0;left:0;display:flex;align-items:center;justify-content:center;gap:8px;color:#8f959e;font-size:13px;background:rgba(255,255,255,.72)}',
        '.muu-slider-spinner{width:18px;height:18px;border:2px solid #dcdfe6;border-top-color:#409eff;border-radius:50%;animation:muu-slider-spin .7s linear infinite}',
        '.muu-slider-retry{color:#409eff;font-size:13px;cursor:pointer}',
        '.muu-slider-retry:hover{text-decoration:underline}',
        '.muu-slider-track{position:relative;height:44px;margin-top:14px;overflow:hidden;border-radius:8px;background:#f2f3f5;box-shadow:inset 0 1px 2px rgba(0,0,0,.05)}',
        '.muu-slider-track.is-error{animation:muu-slider-shake .4s ease-in-out}',
        '.muu-slider-fill{position:absolute;top:0;bottom:0;left:0;background:linear-gradient(90deg,#d9ecff,#c6e2ff)}',
        '.muu-slider-track.is-success .muu-slider-fill{width:100%!important;background:linear-gradient(90deg,#e8f7e2,#cfeec1)}',
        '.muu-slider-handle{position:absolute;top:0;left:0;display:flex;width:' + HANDLE_WIDTH + 'px;height:44px;align-items:center;justify-content:center;border-radius:8px;background:linear-gradient(180deg,#5aabff,#409eff);box-shadow:0 2px 6px rgba(64,158,255,.35);cursor:grab;user-select:none;touch-action:none;transition:background .2s,box-shadow .2s}',
        '.muu-slider-handle.dragging{cursor:grabbing;background:linear-gradient(180deg,#409eff,#337ecc);box-shadow:0 2px 10px rgba(51,126,204,.45)}',
        '.muu-slider-handle.is-verifying{cursor:default}',
        '.muu-slider-handle.is-success{background:linear-gradient(180deg,#7ed07a,#67c23a);box-shadow:0 2px 6px rgba(103,194,58,.35)}',
        '.muu-slider-icon{position:relative;display:block;width:16px;height:10px}',
        '.muu-slider-icon:before,.muu-slider-icon:after{content:"";position:absolute;top:50%;width:7px;height:7px;border-top:2px solid #fff;border-right:2px solid #fff;transform:translateY(-50%) rotate(45deg)}',
        '.muu-slider-icon:before{left:0}',
        '.muu-slider-icon:after{right:0}',
        '.muu-slider-handle.is-verifying .muu-slider-icon{width:16px;height:16px;border:2px solid rgba(255,255,255,.45);border-top-color:#fff;border-radius:50%;animation:muu-slider-spin .7s linear infinite}',
        '.muu-slider-handle.is-verifying .muu-slider-icon:before,.muu-slider-handle.is-verifying .muu-slider-icon:after{display:none}',
        '.muu-slider-handle.is-success .muu-slider-icon{width:10px;height:16px;border:0;border-right:2px solid #fff;border-bottom:2px solid #fff;transform:rotate(45deg);animation:muu-slider-check .2s ease-out}',
        '.muu-slider-handle.is-success .muu-slider-icon:before,.muu-slider-handle.is-success .muu-slider-icon:after{display:none}',
        '.muu-slider-tip{min-height:18px;margin-top:8px;color:#8f959e;font-size:12px;line-height:18px;text-align:center;transition:color .2s}',
        '.muu-slider-tip.is-error{color:#f56c6c}',
        '.muu-slider-tip.is-success{color:#67c23a}',
        '.muu-slider-lock{overflow:hidden}'
    ].join('');

    function injectStyle() {
        if (document.getElementById(STYLE_ID)) {
            return;
        }
        var style = document.createElement('style');
        style.id = STYLE_ID;
        style.type = 'text/css';
        style.appendChild(document.createTextNode(CSS));
        document.head.appendChild(style);
    }

    // 轨迹点不足时按线性插值补齐，避免偶发采样过少导致误判
    function densify(points) {
        if (points.length >= 8) {
            return points;
        }

        var result = [points[0]];
        for (var i = 1; i < points.length; i++) {
            var prev = points[i - 1];
            var curr = points[i];
            var gap = Math.ceil(8 / Math.max(1, points.length - 1));
            for (var step = 1; step <= gap; step++) {
                result.push({
                    x: +(prev.x + (curr.x - prev.x) * step / gap).toFixed(2),
                    y: +(prev.y + (curr.y - prev.y) * step / gap).toFixed(2),
                    t: Math.round(prev.t + (curr.t - prev.t) * step / gap)
                });
            }
        }

        return result;
    }

    // 预加载单张图片，加载并解码完成后回调，失败也回调
    function preloadImage(src, done) {
        if (!src) {
            done();
            return;
        }

        var image = new Image();
        var finish = function () {
            // 解码后再替换，浏览器可直接复用已解码位图，避免切换瞬间闪白
            if (typeof image.decode === 'function') {
                image.decode().then(done).catch(done);
                return;
            }
            done();
        };
        image.onload = finish;
        image.onerror = done;
        image.src = src;
    }

    // 预加载一组图片，全部就绪后回调
    function preloadImages(list, done) {
        var remain = list.length;
        var finish = function () {
            remain -= 1;
            if (remain <= 0) {
                done();
            }
        };

        for (var i = 0; i < list.length; i++) {
            preloadImage(list[i], finish);
        }
    }

    function open(options) {
        options = options || {};

        // 同一时间只允许一个验证弹窗
        if ($('.muu-slider-mask').length) {
            return;
        }

        injectStyle();

        var scene = options.scene || '';
        var challengeUrl = options.challengeUrl || '/api/verify/challenge';
        var verifyUrl = options.verifyUrl || '/api/verify/challenge_verify';
        var onSuccess = typeof options.onSuccess === 'function' ? options.onSuccess : function () {};
        var onCancel = typeof options.onCancel === 'function' ? options.onCancel : function () {};

        var $mask = $(
            '<div class="muu-slider-mask" role="dialog" aria-modal="true" aria-label="安全验证">' +
                '<div class="muu-slider-panel">' +
                    '<div class="muu-slider-title">安全验证<span class="muu-slider-close" role="button" aria-label="关闭">&times;</span></div>' +
                    '<div class="muu-slider-stage">' +
                        '<img class="muu-slider-bg" alt="">' +
                        '<img class="muu-slider-piece" alt="">' +
                        '<div class="muu-slider-loading"><span class="muu-slider-spinner"></span><span>加载中...</span></div>' +
                    '</div>' +
                    '<div class="muu-slider-track">' +
                        '<div class="muu-slider-fill"></div>' +
                        '<div class="muu-slider-handle" role="slider" aria-label="拖动滑块完成拼图" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"><i class="muu-slider-icon"></i></div>' +
                    '</div>' +
                    '<div class="muu-slider-tip">' + DEFAULT_TIP + '</div>' +
                '</div>' +
            '</div>'
        );

        var $panel = $mask.find('.muu-slider-panel');
        var $stage = $mask.find('.muu-slider-stage');
        var $bg = $mask.find('.muu-slider-bg');
        var $piece = $mask.find('.muu-slider-piece');
        var $loading = $mask.find('.muu-slider-loading');
        var $track = $mask.find('.muu-slider-track');
        var $fill = $mask.find('.muu-slider-fill');
        var $handle = $mask.find('.muu-slider-handle');
        var $tip = $mask.find('.muu-slider-tip');
        var $close = $mask.find('.muu-slider-close');

        var data = null;
        var stageWidth = 300;
        var trackMax = 0;
        var pieceMax = 0;
        var left = 0;
        var dragging = false;
        var verifying = false;
        var done = false;
        var startX = 0;
        var startLeft = 0;
        var startTime = 0;
        var points = [];

        function setTip(text, type) {
            $tip.removeClass('is-error is-success').addClass(type ? 'is-' + type : '').text(text);
        }

        function setLoading(text) {
            $loading.html('<span class="muu-slider-spinner"></span><span>' + text + '</span>').show();
        }

        function applyLeft() {
            var pieceLeft = trackMax > 0 ? left / trackMax * pieceMax : 0;
            $handle.css('transform', 'translateX(' + left + 'px)');
            $fill.css('width', left + 'px');
            $piece.css('left', pieceLeft + 'px');
            $handle.attr('aria-valuenow', trackMax > 0 ? Math.round(left / trackMax * 100) : 0);
        }

        function resetDrag() {
            left = 0;
            points = [];
            applyLeft();
        }

        function clearState() {
            verifying = false;
            done = false;
            $track.removeClass('is-verifying is-error is-success');
            $handle.removeClass('is-verifying is-success dragging');
            setTip(DEFAULT_TIP, '');
        }

        function build(challenge) {
            // 先等新图就绪再替换，避免验证失败重载时出现图片空白的过渡
            preloadImages([challenge.bg, challenge.slider], function () {
                if (!$.contains(document.documentElement, $mask[0])) {
                    return;
                }
                renderChallenge(challenge);
            });
        }

        function renderChallenge(challenge) {
            data = challenge;
            stageWidth = Math.min(challenge.width, Math.max(220, window.innerWidth - 80));

            var scale = stageWidth / challenge.width;
            var stageHeight = challenge.height * scale;
            var pieceSize = challenge.piece * scale;

            pieceMax = stageWidth - pieceSize;
            trackMax = stageWidth - HANDLE_WIDTH;

            $panel.css('width', stageWidth + 40 + 'px');
            $stage.css({ width: stageWidth + 'px', height: stageHeight + 'px' });
            $bg.attr('src', challenge.bg).css({ width: '100%', height: '100%' });
            $piece.attr('src', challenge.slider).css({
                width: pieceSize + 'px',
                height: pieceSize + 'px',
                top: challenge.y * scale + 'px',
                left: '0px'
            });
            $track.css('width', stageWidth + 'px');
            $loading.hide().off('click');
            clearState();
            resetDrag();
        }

        function refresh() {
            if (!$.contains(document.documentElement, $mask[0])) {
                return;
            }

            data = null;
            setLoading('加载中...');
            // 保留旧图直到新图预加载完成，避免出现图片空白的过渡
            clearState();
            resetDrag();
            load();
        }

        function close() {
            dragging = false;
            verifying = false;
            detachDrag();
            document.removeEventListener('keydown', onKeyDown);
            $mask.remove();
            $('body').removeClass('muu-slider-lock');
        }

        function cancel() {
            if (verifying || done) {
                return;
            }
            close();
            onCancel();
        }

        function showRetry(message) {
            $loading.html('<span class="muu-slider-retry">' + message + '</span>');
            $loading.off('click.muuRetry').on('click.muuRetry', function () {
                setLoading('加载中...');
                $loading.off('click.muuRetry');
                load();
            });
        }

        function load() {
            $.ajax({
                url: challengeUrl,
                type: 'GET',
                dataType: 'json',
                data: { scene: scene }
            }).done(function (res) {
                if (!res || res.code != 200) {
                    showRetry('加载失败，点击重试');
                    return;
                }

                // 后台关闭滑块验证：直接放行，不发凭证
                if (res.data && res.data.required === false) {
                    close();
                    onSuccess('');
                    return;
                }

                build(res.data);
            }).fail(function () {
                showRetry('加载失败，点击重试');
            });
        }

        function submit(x) {
            if (verifying || !data) {
                return;
            }

            verifying = true;
            setTip('验证中...', '');
            $track.addClass('is-verifying');
            $handle.addClass('is-verifying');

            $.ajax({
                url: verifyUrl,
                type: 'POST',
                dataType: 'json',
                data: {
                    id: data.id,
                    x: +x.toFixed(2),
                    track: JSON.stringify(densify(points))
                }
            }).done(function (res) {
                if (res && res.code == 200 && res.data && res.data.ticket) {
                    verifying = false;
                    done = true;
                    $track.removeClass('is-verifying').addClass('is-success');
                    $handle.removeClass('is-verifying').addClass('is-success');
                    setTip('验证通过', 'success');

                    window.setTimeout(function () {
                        close();
                        onSuccess(res.data.ticket);
                    }, 320);
                    return;
                }

                failed(res && res.msg ? res.msg : '验证失败，请重试');
            }).fail(function () {
                failed('网络异常，请重试');
            });
        }

        function failed(msg) {
            verifying = false;
            data = null;
            $track.removeClass('is-verifying').addClass('is-error');
            $handle.removeClass('is-verifying');
            setTip(msg, 'error');

            window.setTimeout(function () {
                if (!$.contains(document.documentElement, $mask[0])) {
                    return;
                }
                $track.removeClass('is-error');
                refresh();
            }, 700);
        }

        function detachDrag() {
            document.removeEventListener('pointermove', onPointerMove);
            document.removeEventListener('pointerup', onPointerUp);
            document.removeEventListener('pointercancel', onPointerUp);
        }

        function onPointerMove(event) {
            if (!dragging || !data) {
                return;
            }

            left = Math.min(Math.max(startLeft + event.clientX - startX, 0), trackMax);
            applyLeft();
            points.push({
                x: +(left / trackMax * (data.width - data.piece)).toFixed(2),
                y: +event.clientY.toFixed(2),
                t: Date.now() - startTime
            });
        }

        function onPointerUp(event) {
            if (!dragging) {
                return;
            }

            dragging = false;
            $handle.removeClass('dragging');
            detachDrag();

            if (!data) {
                return;
            }

            var x = trackMax > 0 ? left / trackMax * (data.width - data.piece) : 0;
            if (x < 5) {
                resetDrag();
                return;
            }

            // 记录最后一个落点，保证轨迹终点与提交坐标一致
            if (event) {
                points.push({
                    x: +x.toFixed(2),
                    y: +event.clientY.toFixed(2),
                    t: Date.now() - startTime
                });
            }

            submit(x);
        }

        function onPointerDown(event) {
            if (!data || verifying || done) {
                return;
            }

            event.preventDefault();
            dragging = true;
            startX = event.clientX;
            startLeft = left;
            startTime = Date.now();
            left = 0;
            points = [{ x: 0, y: +event.clientY.toFixed(2), t: 0 }];
            $handle.addClass('dragging');
            applyLeft();

            document.addEventListener('pointermove', onPointerMove);
            document.addEventListener('pointerup', onPointerUp);
            document.addEventListener('pointercancel', onPointerUp);
        }

        function onKeyDown(event) {
            if (event.key === 'Escape' || event.keyCode === 27) {
                event.preventDefault();
                cancel();
            }
        }

        $handle[0].addEventListener('pointerdown', onPointerDown);

        $close.on('click', cancel);

        // 点击遮罩关闭（拖拽 / 验证中不响应）
        $mask.on('click', function (event) {
            if (event && event.target === $mask[0]) {
                cancel();
            }
        });

        document.addEventListener('keydown', onKeyDown);

        $('body').addClass('muu-slider-lock').append($mask);
        load();
    }

    window.SliderCaptcha = {
        open: open
    };
})(window, window.jQuery);
