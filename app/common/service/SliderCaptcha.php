<?php

declare(strict_types=1);

namespace app\common\service;

use think\facade\Cache;

/**
 * 滑块验证码
 *
 * 流程：
 * 1. create()      生成背景图与拼图块，答案（缺口坐标）只写服务端缓存
 * 2. image()       按 id 输出图片二进制，供前端 <img>/<image> 使用
 * 3. verify()      校验拖动轨迹与缺口坐标，通过后签发一次性凭证 ticket
 * 4. consumeTicket() 发码接口凭 ticket 校验并立即销毁
 *
 * 本类不依赖 session，PC / H5 / 小程序都可复用。
 *
 * @package app\common\service
 */
class SliderCaptcha
{
    /** 挑战缓存前缀 */
    const CHALLENGE_PREFIX = 'verify:slider:';
    /** 验证凭证缓存前缀 */
    const TICKET_PREFIX = 'verify:ticket:';

    /**
     * 是否启用滑块验证
     *
     * 后台「系统配置 - 验证码发送滑块验证」的紧急降级开关，关闭后发码直接放行。
     */
    public function enabled(): bool
    {
        return (string) config('system.SLIDER_ENABLED') === '1';
    }

    /**
     * 创建一次验证挑战
     *
     * @param string $scene  业务场景，仅用于日志排查
     * @param string $ipHash 客户端 IP 的 md5，用于绑定本次挑战
     * @return array{id:string,y:int,width:int,height:int,piece:int,expire:int}
     */
    public function create(string $scene, string $ipHash): array
    {
        if (!extension_loaded('gd')) {
            throw new \RuntimeException('GD extension is required');
        }

        $cfg    = $this->config();
        $width  = max(200, (int) $cfg['width']);
        $height = max(100, (int) $cfg['height']);
        $piece  = min(max(30, (int) $cfg['piece']), $height);

        [$bgData, $sliderData, $x, $y] = $this->render($width, $height, $piece);

        $id  = bin2hex(random_bytes(16));
        $ttl = max(30, (int) $cfg['ttl']);

        Cache::set(self::CHALLENGE_PREFIX . $id, [
            'x'      => $x,
            'y'      => $y,
            'scene'  => $scene,
            'ip'     => $ipHash,
            'bg'     => $bgData,
            'slider' => $sliderData,
        ], $ttl);

        return [
            'id'     => $id,
            'y'      => $y,
            'width'  => $width,
            'height' => $height,
            'piece'  => $piece,
            'expire' => $ttl,
        ];
    }

    /**
     * 输出挑战图片二进制
     *
     * @param string $id   挑战 ID
     * @param string $type bg|slider
     * @return string PNG 二进制，取不到返回空字符串
     */
    public function image(string $id, string $type): string
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $id)) {
            return '';
        }

        $item = Cache::get(self::CHALLENGE_PREFIX . $id);
        if (!is_array($item)) {
            return '';
        }

        $field = $type === 'slider' ? 'slider' : 'bg';
        if (empty($item[$field])) {
            return '';
        }

        $binary = base64_decode((string) $item[$field], true);

        return is_string($binary) ? $binary : '';
    }

    /**
     * 校验拖动结果
     *
     * @param string $id     挑战 ID
     * @param float  $x      前端最终横向拖动距离
     * @param array  $track  轨迹采样点 [{x,y,t}, ...]
     * @param string $ipHash 客户端 IP 的 md5
     * @return array{ok:bool,msg:string,ticket:string}
     */
    public function verify(string $id, float $x, array $track, string $ipHash): array
    {
        $cfg     = $this->config();
        $failKey = RateLimiter::key('verify', 'slider_fail', $ipHash);
        $lockKey = RateLimiter::key('verify', 'slider_lock', $ipHash);

        if (RateLimiter::current($lockKey) > 0) {
            return $this->fail('验证失败次数过多，请 10 分钟后再试');
        }

        if (!preg_match('/^[a-f0-9]{32}$/', $id)) {
            return $this->reject($failKey, $lockKey, $cfg, '验证已失效，请刷新后重试');
        }

        $cacheKey = self::CHALLENGE_PREFIX . $id;
        $item     = Cache::get($cacheKey);
        // 一次一用：无论校验结果如何都立即删除，禁止复用同一挑战爆破
        Cache::delete($cacheKey);

        if (!is_array($item) || (string) ($item['ip'] ?? '') !== $ipHash) {
            return $this->reject($failKey, $lockKey, $cfg, '验证已失效，请刷新后重试');
        }

        $trackError = $this->checkTrack($track, $cfg);
        if ($trackError !== '') {
            return $this->reject($failKey, $lockKey, $cfg, $trackError);
        }

        if (abs($x - (float) $item['x']) > (float) $cfg['tolerance']) {
            return $this->reject($failKey, $lockKey, $cfg, '验证失败，请重试');
        }

        $ticket = bin2hex(random_bytes(16));
        Cache::set(self::TICKET_PREFIX . $ticket, ['ip' => $ipHash], max(30, (int) $cfg['ticket_ttl']));
        RateLimiter::forget($failKey);

        return ['ok' => true, 'msg' => '', 'ticket' => $ticket];
    }

    /**
     * 消费验证凭证
     *
     * @param string $ticket 凭证
     * @param string $ipHash 客户端 IP 的 md5
     * @return string 通过返回空字符串，否则返回错误提示
     */
    public function consumeTicket(string $ticket, string $ipHash): string
    {
        if ($ticket === '') {
            return '请先完成安全验证';
        }

        if (!preg_match('/^[a-f0-9]{32}$/', $ticket)) {
            return '安全验证已失效，请重新验证';
        }

        $cacheKey = self::TICKET_PREFIX . $ticket;
        $item     = Cache::get($cacheKey);
        Cache::delete($cacheKey);

        if (!is_array($item) || (string) ($item['ip'] ?? '') !== $ipHash) {
            return '安全验证已失效，请重新验证';
        }

        return '';
    }

    /**
     * 读取配置并补齐默认值
     */
    private function config(): array
    {
        $defaults = [
            'width'             => 300,
            'height'            => 150,
            'piece'             => 60,
            'tolerance'         => 6,
            'ttl'               => 120,
            'ticket_ttl'        => 120,
            'track_min'         => 8,
            'duration_min'      => 300,
            'duration_max'      => 5000,
            'step_max'          => 40,
            'backtrack_limit'   => 2,
            'backtrack_max'     => 5,
            'ystd_max'          => 15,
            'challenge_ip_min'  => 10,
            'challenge_ip_hour' => 100,
            'verify_ip_min'     => 10,
            'fail_max'          => 5,
            'fail_window'       => 600,
            'lock_ttl'          => 600,
        ];

        $config = config('slider');

        return array_merge($defaults, is_array($config) ? $config : []);
    }

    /**
     * 记录一次失败，达到上限后锁定
     *
     * @return array{ok:bool,msg:string,ticket:string}
     */
    private function reject(string $failKey, string $lockKey, array $cfg, string $msg): array
    {
        $failMax = max(1, (int) $cfg['fail_max']);
        $result  = RateLimiter::attempt($failKey, $failMax, max(60, (int) $cfg['fail_window']));

        if ($result['count'] >= $failMax) {
            RateLimiter::attempt($lockKey, 1, max(60, (int) $cfg['lock_ttl']));
            RateLimiter::forget($failKey);
        }

        return $this->fail($msg);
    }

    /**
     * @return array{ok:bool,msg:string,ticket:string}
     */
    private function fail(string $msg): array
    {
        return ['ok' => false, 'msg' => $msg, 'ticket' => ''];
    }

    /**
     * 轨迹合法性校验
     *
     * @return string 通过返回空字符串
     */
    private function checkTrack(array $track, array $cfg): string
    {
        if (count($track) < max(2, (int) $cfg['track_min'])) {
            return '验证轨迹异常，请重试';
        }

        $first = reset($track);
        $last  = end($track);
        if (!is_array($first) || !is_array($last) || !isset($first['t'], $last['t'])) {
            return '验证轨迹异常，请重试';
        }

        $duration = (int) $last['t'] - (int) $first['t'];
        if ($duration < (int) $cfg['duration_min'] || $duration > (int) $cfg['duration_max']) {
            return '验证轨迹异常，请重试';
        }

        $prevX     = null;
        $backtracks = 0;
        $ys        = [];

        foreach ($track as $point) {
            if (!is_array($point) || !isset($point['x'], $point['y']) || !is_numeric($point['x']) || !is_numeric($point['y'])) {
                return '验证轨迹异常，请重试';
            }

            $px = (float) $point['x'];
            $py = (float) $point['y'];

            if ($prevX !== null) {
                $dx = $px - $prevX;
                if (abs($dx) > (float) $cfg['step_max']) {
                    return '验证轨迹异常，请重试';
                }
                if ($dx < 0) {
                    $backtracks++;
                    if (-$dx > (float) $cfg['backtrack_max']) {
                        return '验证轨迹异常，请重试';
                    }
                }
            }

            $prevX = $px;
            $ys[]  = $py;
        }

        if ($backtracks > (int) $cfg['backtrack_limit']) {
            return '验证轨迹异常，请重试';
        }

        $count = count($ys);
        $mean  = array_sum($ys) / $count;
        $variance = 0.0;
        foreach ($ys as $value) {
            $variance += ($value - $mean) ** 2;
        }
        if (sqrt($variance / $count) > (float) $cfg['ystd_max']) {
            return '验证轨迹异常，请重试';
        }

        return '';
    }

    /**
     * 生成背景图与拼图块
     *
     * @return array{0:string,1:string,2:int,3:int} [背景图 base64, 拼图块 base64, 缺口 x, 缺口 y]
     */
    private function render(int $width, int $height, int $piece): array
    {
        $bg = imagecreatetruecolor($width, $height);
        if ($bg === false) {
            throw new \RuntimeException('create background image failed');
        }

        $this->paintBackground($bg, $width, $height);

        // 缺口位置：左侧留出起步空间，右侧留出拼图宽度与边距
        $minX = max(1, (int) ceil($piece * 0.6));
        $maxX = $width - $piece - 8;
        if ($maxX <= $minX) {
            $minX = 1;
            $maxX = max(1, $width - $piece);
        }
        $x = random_int($minX, $maxX);
        $y = random_int(0, max(0, $height - $piece));

        $radius = max(6, (int) round($piece * 0.18));

        $slider = $this->cutPiece($bg, $x, $y, $piece, $radius);
        $this->paintHole($bg, $x, $y, $piece, $radius);

        ob_start();
        imagepng($bg);
        $bgBinary = (string) ob_get_clean();

        ob_start();
        imagepng($slider);
        $sliderBinary = (string) ob_get_clean();

        imagedestroy($bg);
        imagedestroy($slider);

        return [base64_encode($bgBinary), base64_encode($sliderBinary), $x, $y];
    }

    /**
     * 绘制程序化背景
     *
     * @param resource|\GdImage $bg
     */
    private function paintBackground($bg, int $width, int $height): void
    {
        imagesavealpha($bg, true);

        $top    = [random_int(70, 140), random_int(100, 170), random_int(140, 210)];
        $bottom = [random_int(140, 220), random_int(160, 230), random_int(180, 250)];

        for ($row = 0; $row < $height; $row++) {
            $ratio = $row / max(1, $height - 1);
            $color = imagecolorallocate(
                $bg,
                (int) ($top[0] + ($bottom[0] - $top[0]) * $ratio),
                (int) ($top[1] + ($bottom[1] - $top[1]) * $ratio),
                (int) ($top[2] + ($bottom[2] - $top[2]) * $ratio)
            );
            imageline($bg, 0, $row, $width, $row, $color);
        }

        // 随机色块
        for ($i = 0; $i < 18; $i++) {
            $color = imagecolorallocatealpha(
                $bg,
                random_int(0, 255),
                random_int(0, 255),
                random_int(0, 255),
                random_int(85, 110)
            );
            $radius = random_int(10, 34);
            imagefilledellipse(
                $bg,
                random_int(0, $width),
                random_int(0, $height),
                $radius * 2,
                $radius * 2,
                $color
            );
        }

        // 干扰线
        for ($i = 0; $i < 10; $i++) {
            $color = imagecolorallocatealpha(
                $bg,
                random_int(0, 255),
                random_int(0, 255),
                random_int(0, 255),
                random_int(80, 105)
            );
            imageline(
                $bg,
                random_int(0, $width),
                random_int(0, $height),
                random_int(0, $width),
                random_int(0, $height),
                $color
            );
        }
    }

    /**
     * 从背景图裁出圆角拼图块
     *
     * @param resource|\GdImage $bg
     * @return resource|\GdImage
     */
    private function cutPiece($bg, int $x, int $y, int $piece, int $radius)
    {
        $slider = imagecreatetruecolor($piece, $piece);
        if ($slider === false) {
            throw new \RuntimeException('create slider image failed');
        }

        imagealphablending($slider, false);
        imagesavealpha($slider, true);
        imagefill($slider, 0, 0, imagecolorallocatealpha($slider, 0, 0, 0, 127));

        $border = imagecolorallocatealpha($slider, 255, 255, 255, 40);

        for ($py = 0; $py < $piece; $py++) {
            for ($px = 0; $px < $piece; $px++) {
                if (!$this->inRoundedRect($px, $py, $piece, $radius)) {
                    continue;
                }

                if ($this->isEdge($px, $py, $piece, $radius)) {
                    imagesetpixel($slider, $px, $py, $border);
                    continue;
                }

                imagesetpixel($slider, $px, $py, imagecolorat($bg, $x + $px, $y + $py));
            }
        }

        return $slider;
    }

    /**
     * 在背景图上画出缺口
     *
     * @param resource|\GdImage $bg
     */
    private function paintHole($bg, int $x, int $y, int $piece, int $radius): void
    {
        $border = imagecolorallocate($bg, 255, 255, 255);

        for ($py = 0; $py < $piece; $py++) {
            for ($px = 0; $px < $piece; $px++) {
                if (!$this->inRoundedRect($px, $py, $piece, $radius)) {
                    continue;
                }

                if ($this->isEdge($px, $py, $piece, $radius)) {
                    imagesetpixel($bg, $x + $px, $y + $py, $border);
                    continue;
                }

                $color = imagecolorat($bg, $x + $px, $y + $py);
                $r = (int) (((($color >> 16) & 0xFF)) * 0.35);
                $g = (int) (((($color >> 8) & 0xFF)) * 0.35);
                $b = (int) ((($color & 0xFF)) * 0.35);
                imagesetpixel($bg, $x + $px, $y + $py, imagecolorallocate($bg, $r, $g, $b));
            }
        }
    }

    /**
     * 判断像素是否落在圆角矩形内
     */
    private function inRoundedRect(int $px, int $py, int $size, int $radius): bool
    {
        if ($radius <= 0) {
            return true;
        }

        $dx = 0;
        $dy = 0;

        if ($px < $radius) {
            $dx = $radius - $px;
        } elseif ($px >= $size - $radius) {
            $dx = $px - ($size - $radius - 1);
        }

        if ($py < $radius) {
            $dy = $radius - $py;
        } elseif ($py >= $size - $radius) {
            $dy = $py - ($size - $radius - 1);
        }

        return ($dx * $dx + $dy * $dy) <= $radius * $radius;
    }

    /**
     * 判断是否为圆角矩形的边缘像素
     */
    private function isEdge(int $px, int $py, int $size, int $radius): bool
    {
        foreach ([[1, 0], [-1, 0], [0, 1], [0, -1]] as $offset) {
            $nx = $px + $offset[0];
            $ny = $py + $offset[1];
            if ($nx < 0 || $ny < 0 || $nx >= $size || $ny >= $size) {
                return true;
            }
            if (!$this->inRoundedRect($nx, $ny, $size, $radius)) {
                return true;
            }
        }

        return false;
    }
}
