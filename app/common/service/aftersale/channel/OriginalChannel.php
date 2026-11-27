<?php

namespace app\common\service\aftersale\channel;

use app\common\service\aftersale\executor\RefundResultUnknownException;
use app\common\service\pay\PayRejectedException;
use think\facade\Db;
use think\facade\Log;

/**
 * 原路退回渠道
 * 事务外调用支付网关；固定派生退款单号由执行器生成，重试时网关幂等去重
 */
class OriginalChannel implements RefundChannelInterface
{
    public function transfer(array $order, array $refund, int $amount): array
    {
        $orderNo = (string)($order['order_no'] ?? '');
        $orderId = intval($order['id'] ?? 0);
        $channel = (string)($order['channel'] ?? '');
        $payChannel = (string)($order['pay_channel'] ?? '');
        $shopid = intval($order['shopid'] ?? 0);
        $refundNo = (string)($refund['refund_no'] ?? '');

        if ($orderId <= 0 || $orderNo === '' || $refundNo === '') {
            throw new \Exception('退款参数错误');
        }
        if ($channel === '' || $channel === 'balance'
            || in_array($payChannel, ['balance', 'offline', 'admin', ''], true)) {
            throw new \Exception('该订单支付渠道不支持原路退回，请选择退回余额或线下已退款（仅登记）');
        }

        $config = \app\common\facade\channel\Channel::config($channel, $shopid);
        if (empty($config['appid'])) {
            throw new \Exception('支付渠道配置缺失，无法原路退回');
        }
        try {
            $payService = \app\common\facade\channel\Pay::init($config['appid'], $payChannel);
        } catch (\Throwable $e) {
            // 渠道类缺失/配置不支持（如 alipay 映射存在但服务类未实现）：
            // 资金尚未退出，必须按确定性失败处理，不能被下方 catch(Throwable) 当成
            // 「结果未知」落入 PROCESSING，再被对账任务反复回置重试而永不收敛。
            throw new \Exception('支付渠道不支持原路退回：' . $e->getMessage());
        }
        if (empty($payService) || empty($payService->server)
            || !method_exists($payService->server, 'refund')) {
            throw new \Exception('支付渠道未实现退款能力，无法原路退回');
        }

        $refundData = [
            'order_no'   => $orderNo,
            'refund_no'  => $refundNo,
            'total_fee'  => intval($order['paid_fee'] ?? 0),
            'refund_fee' => $amount,
            'title'      => $orderNo,
        ];
        // 退款结果异步通知地址：与支付回调同一入口，携带渠道/店铺/应用，
        // 回调才能按店铺初始化支付配置并验签解密
        $notifyUrl = $this->buildNotifyUrl($channel, $payChannel, $shopid, (string)($order['app'] ?? ''));
        if ($notifyUrl !== '') {
            $refundData['notify_url'] = $notifyUrl;
        }

        try {
            $result = $payService->server->refund($refundData);
        } catch (PayRejectedException $e) {
            // 网关已明确拒绝（参数错误、余额不足、单号不存在等）：资金一定未退出，
            // 抛普通异常交给上层按失败处理，允许改走余额或线下退款
            throw new \Exception('原路退回失败：' . $e->getMessage(), 0, $e);
        } catch (\Throwable $e) {
            // 网关调用已发出但异常中断，无法判断是否已受理，按「结果未知」交由对账处理
            throw new RefundResultUnknownException('原路退回结果未知：' . $e->getMessage(), 0, $e);
        }
        if (empty($result['return_code']) || $result['return_code'] !== 'SUCCESS'
            || empty($result['result_code']) || $result['result_code'] !== 'SUCCESS') {
            $errorMsg = (string)($result['err_code_des'] ?? $result['return_msg'] ?? '未知错误');
            throw new \Exception('原路退回失败：' . $errorMsg);
        }
        // v3 退款异步：只有 SUCCESS 已到账；PROCESSING 由执行器保持「打款中」等待通知/对账
        $status = strtoupper((string)($result['status'] ?? 'SUCCESS'));
        if ($status === 'CLOSED') {
            throw new \Exception('原路退回失败：渠道退款已关闭');
        }
        if ($status === 'ABNORMAL') {
            // 退款异常可能仍处于渠道处理/冻结中，按结果未知保留对账，避免重复退款
            throw new RefundResultUnknownException('原路退回结果未知：渠道退款异常');
        }
        $result['status'] = $status;
        return $result;
    }

    /**
     * 构建退款结果异步通知地址
     *
     * 域名优先取站点配置 WEB_SITE_URL（HTTP/CLI 均可用），取不到再退回当前请求域名，
     * 避免后台从备用域名/IP/内网访问时把不可达地址下发给微信。
     * 微信 v3 要求通知地址为 https，非 https 时不附带，退款结果由查单/对账收敛。
     *
     * @param string $channel    支付渠道
     * @param string $payChannel 支付方式
     * @param int    $shopid     店铺ID
     * @param string $app        应用标识
     * @return string
     */
    private function buildNotifyUrl(string $channel, string $payChannel, int $shopid, string $app): string
    {
        $base = $this->resolveCallbackBase();
        if ($base === '') {
            Log::warning('[售后] 未配置站点域名 WEB_SITE_URL，退款通知地址为空，结果依赖查单/对账收敛');
            return '';
        }
        if (stripos($base, 'https://') !== 0) {
            Log::warning('[售后] 站点域名非 https，跳过退款通知地址：' . $base);
            return '';
        }
        if ($channel === '' || $payChannel === '') {
            return '';
        }
        return $base . '/api/pay/callback/channel/' . $channel
            . '/pay_channel/' . $payChannel
            . '/shopid/' . $shopid
            . '/app/' . $app;
    }

    /**
     * 解析回调根地址
     *
     * 顺序：站点配置 WEB_SITE_URL → 当前请求域名 → 数据库配置兜底（CLI 下 middleware 未加载 config('system')）；
     * 同时优先选择 https 地址，避免站点配置为 http 而请求为 https 时下发了不可用的回调地址。
     *
     * @return string
     */
    private function resolveCallbackBase(): string
    {
        $candidates = [];
        try {
            $candidates[] = (string)config('system.WEB_SITE_URL');
        } catch (\Throwable $e) {
        }
        try {
            $candidates[] = (string)request()->domain();
        } catch (\Throwable $e) {
        }
        try {
            $candidates[] = (string)Db::name('config')
                ->where('name', 'WEB_SITE_URL')
                ->where('status', 1)
                ->value('value');
        } catch (\Throwable $e) {
        }
        $fallback = '';
        foreach ($candidates as $candidate) {
            $base = $this->normalizeBaseUrl($candidate);
            if ($base === '') {
                continue;
            }
            if (stripos($base, 'https://') === 0) {
                return $base;
            }
            if ($fallback === '') {
                $fallback = $base;
            }
        }
        return $fallback;
    }

    /**
     * 站点根地址归一化：仅接受 http(s)://host[:port][/path]，去掉查询串与末尾斜杠
     *
     * @param string $url
     * @return string
     */
    private function normalizeBaseUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '' || !preg_match('#^https?://#i', $url)) {
            return '';
        }
        $parts = parse_url($url);
        if (empty($parts['host'])) {
            return '';
        }
        $base = strtolower((string)($parts['scheme'] ?? 'https')) . '://' . $parts['host'];
        if (!empty($parts['port'])) {
            $base .= ':' . intval($parts['port']);
        }
        if (!empty($parts['path'])) {
            $base .= '/' . trim((string)$parts['path'], '/');
        }
        return rtrim($base, '/');
    }

    public function settle(array $order, array $refund, int $amount, array $transferResult): array
    {
        $shopid = intval($order['shopid'] ?? 0);
        $uid = intval($order['uid'] ?? 0);
        $orderNo = (string)($order['order_no'] ?? '');
        $channel = (string)($order['channel'] ?? '');
        // 资金流水备注按来源区分，便于后台手动退款与用户申请退款对账
        $remark = intval($refund['source'] ?? 2) === 1 ? '用户申请退款' : '后台手动退款';

        $flowNo = (new \app\common\model\CapitalFlow())->createFlow([
            'shopid'   => $shopid,
            'app'      => (string)($order['app'] ?? ''),
            'uid'      => $uid,
            'order_no' => $orderNo,
            'channel'  => $channel,
            'type'     => 2,
            'price'    => $amount,
            'remark'   => $remark,
            'status'   => 1,
        ]);
        if ($flowNo === false) {
            throw new \Exception('写入退款流水失败');
        }

        return [
            'channel' => $channel,
            'flow_no' => (string)$flowNo,
            'gateway' => $transferResult,
        ];
    }
}
