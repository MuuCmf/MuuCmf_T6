<?php

namespace app\common\model;

use think\facade\Db;

/**
 * 售后单
 *
 * 独立于 orders 的退款记录：支持幂等重试、崩溃恢复与后续部分退款。
 * 状态语义见 app\common\service\aftersale\RefundStatus。
 */
class Refund extends Base
{
    // 自动写入创建/更新时间（int 时间戳）
    protected $autoWriteTimestamp = true;

    /**
     * 预建/重置退款单为「打款中」
     *
     * 在调用外部网关前落库，保证打款成功后进程崩溃也能按单号对账并幂等重试。
     * 同一 refund_no 重试时复用原记录，不重复插入。
     *
     * @param string      $refundNo    业务退款单号（幂等键）
     * @param array       $order       订单数据
     * @param array       $refund      退款参数
     * @param int         $amount      退款金额
     * @param int         $refundTo    退款去向
     * @param string|null $outRefundNo 渠道退款单号（余额/积分/线下为 null）
     * @param string      $logAction   复用已有退款单时写入时间线的动作文案；
     *                                 留空按「重新发起打款」，渠道已确认到账的落账应传更准确的文案
     * @return array 退款单数据
     */
    public function createPending(string $refundNo, array $order, array $refund, int $amount, int $refundTo, ?string $outRefundNo = null, string $logAction = ''): array
    {
        $now = time();
        $exist = $this->where('refund_no', $refundNo)->find();
        if ($exist) {
            $exist = $exist->toArray();
            $from = intval($exist['status']);
            if ($from === \app\common\service\aftersale\RefundStatus::COMPLETED) {
                // 显式标记已完成，调用方必须只做订单收敛，不得再次调用打款渠道
                $exist['already_completed'] = true;
                return $exist;
            }
            // 已拒绝的退款单绝不允许再打款：审核流程可能在读取旧快照后才遇到并发拒绝
            if ($from === \app\common\service\aftersale\RefundStatus::REJECTED) {
                throw new \Exception('退款单已拒绝，无法发起打款');
            }
            // 调用方要求单据保持在指定状态（审核通过后必须仍为「已同意」），
            // 防止并发拒绝/关闭在状态校验与打款之间插队，造成「已拒绝仍打款」
            $requireStatus = intval($refund['require_doc_status'] ?? 0);
            if ($requireStatus > 0 && $from !== $requireStatus) {
                throw new \Exception('退款单状态已变更，请刷新后重试');
            }
            // 保留「渠道已确认成功」标记：本地落账重试时不能把「资金已退出」的证据清掉，
            // 否则审核/对账会把它当成可重新发起的单据而重复打款
            $existGateway = json_decode((string)($exist['gateway_result'] ?? ''), true);
            $keepGatewaySuccess = is_array($existGateway)
                && strtoupper((string)($existGateway['gateway_status'] ?? '')) === 'SUCCESS';
            // 条件更新：状态在被并发改写时不覆盖，直接中止本次打款
            $affected = $this->where('id', intval($exist['id']))
                ->where('status', $from)
                ->update([
                    'type'           => intval($refund['refund_type'] ?? (($amount > 0 && $amount < intval($order['paid_fee'] ?? 0)) ? 2 : 1)),
                    'status'         => \app\common\service\aftersale\RefundStatus::PROCESSING,
                    'refund_fee'           => $amount,
                    'include_delivery_fee' => intval($refund['include_delivery_fee'] ?? 0) === 1 ? 1 : 0,
                    'refund_to'            => $refundTo,
                    'out_refund_no'        => $outRefundNo ?: null,
                    'gateway_result' => $keepGatewaySuccess ? (string)($exist['gateway_result'] ?? '') : null,
                    'complete_time'  => 0,
                    'update_time'    => $now,
                ]);
            if (intval($affected) !== 1
                && intval($this->where('id', intval($exist['id']))->value('status')) !== $from) {
                throw new \Exception('退款单状态已变更，请刷新后重试');
            }
            // 复用退款单不等于重新打款：渠道已确认到账时这里只做本地落账重试，
            // 用调用方下发的文案区分，避免时间线把「落账重试」误显示为「重新发起打款」
            RefundLog::write($refundNo, (string)($exist['order_no'] ?? ''), $from, \app\common\service\aftersale\RefundStatus::PROCESSING, $logAction !== '' ? $logAction : '重新发起打款', '');
            $exist['status'] = \app\common\service\aftersale\RefundStatus::PROCESSING;
            $exist['refund_fee'] = $amount;
            $exist['refund_to'] = $refundTo;
            return $exist;
        }

        $data = [
            'refund_no'     => $refundNo,
            'order_no'      => (string)($order['order_no'] ?? ''),
            'order_id'      => intval($order['id'] ?? 0),
            'app'           => (string)($order['app'] ?? ''),
            'shopid'        => intval($order['shopid'] ?? 0),
            'uid'           => intval($order['uid'] ?? 0),
            'type'          => intval($refund['refund_type'] ?? (($amount > 0 && $amount < intval($order['paid_fee'] ?? 0)) ? 2 : 1)),
            'status'               => \app\common\service\aftersale\RefundStatus::PROCESSING,
            'order_fee'            => intval($order['paid_fee'] ?? 0),
            'refund_fee'           => $amount,
            'include_delivery_fee' => intval($refund['include_delivery_fee'] ?? 0) === 1 ? 1 : 0,
            'refund_to'            => $refundTo,
            'reason'               => (string)($refund['remark'] ?? ''),
            'source'               => intval($refund['source'] ?? 2),
            'out_refund_no' => $outRefundNo ?: null,
            'create_time'   => $now,
            'update_time'   => $now,
        ];
        $id = (int)$this->edit($data);
        RefundLog::write($refundNo, (string)$data['order_no'], 0, \app\common\service\aftersale\RefundStatus::PROCESSING, '预建退款单', (string)($refund['remark'] ?? ''));

        $data['id'] = $id;
        return $data;
    }

    /**
     * 标记渠道侧已确认退款成功（资金已退出，本地落账可能尚未完成）
     *
     * 渠道成功后若本地落账异常，单据会停留在「打款中」。该标记用于让对账/审核链路
     * 只重试本地落账，绝不再回落余额或重新发起原路退款，避免重复打款。
     *
     * @param string $refundNo 退款单号
     * @param string $source   成功来源：channel 渠道返回 / gateway_confirmed 通知或查单已确认
     * @return void
     */
    public function markGatewaySuccess(string $refundNo, string $source = 'channel'): void
    {
        $row = $this->where('refund_no', $refundNo)->find();
        if (!$row) {
            return;
        }
        $gateway = json_decode((string)($row['gateway_result'] ?? ''), true);
        if (!is_array($gateway)) {
            $gateway = [];
        }
        if (strtoupper((string)($gateway['gateway_status'] ?? '')) === 'SUCCESS') {
            return;
        }
        $gateway['gateway_status']     = 'SUCCESS';
        $gateway['gateway_source']    = $source;
        $gateway['gateway_success_at'] = time();
        $this->where('refund_no', $refundNo)->update([
            'gateway_result' => json_encode($gateway, JSON_UNESCAPED_UNICODE),
            'update_time'    => time(),
        ]);
    }

    /**
     * 标记退款完成
     *
     * @param string      $refundNo    退款单号
     * @param array       $result      渠道返回结果
     * @param int         $amount      实退金额
     * @param string|null $outRefundNo 渠道退款单号
     */
    public function markCompleted(string $refundNo, array $result, int $amount, ?string $outRefundNo = null): void
    {
        $now = time();
        $row = $this->where('refund_no', $refundNo)->find();
        $from = $row ? intval($row['status']) : 0;
        $this->where('refund_no', $refundNo)->update([
            'status'         => \app\common\service\aftersale\RefundStatus::COMPLETED,
            'refund_fee'     => $amount,
            'gateway_result' => json_encode($result, JSON_UNESCAPED_UNICODE),
            'complete_time'  => $now,
            'update_time'    => $now,
        ]);
        if ($outRefundNo !== null) {
            $this->where('refund_no', $refundNo)->update(['out_refund_no' => $outRefundNo]);
        }
        RefundLog::write($refundNo, (string)($row['order_no'] ?? ''), $from, \app\common\service\aftersale\RefundStatus::COMPLETED, '退款完成', '');
    }

    /**
     * 标记退款关闭（打款失败或人工关闭）
     */
    public function markClosed(string $refundNo, string $reason): void
    {
        $now = time();
        $row = $this->where('refund_no', $refundNo)->find();
        $from = $row ? intval($row['status']) : 0;
        $this->where('refund_no', $refundNo)->update([
            'status'         => \app\common\service\aftersale\RefundStatus::CLOSED,
            'gateway_result' => json_encode(['error' => $reason], JSON_UNESCAPED_UNICODE),
            'complete_time'  => $now,
            'update_time'    => $now,
        ]);
        RefundLog::write($refundNo, (string)($row['order_no'] ?? ''), $from, \app\common\service\aftersale\RefundStatus::CLOSED, '退款关闭', $reason);
    }

    /**
     * 按已存在的完成态流水补记退款单（旧链路已打款但未收敛订单）
     */
    public function recordCompleted(string $refundNo, array $order, array $refund, int $amount, int $refundTo, array $result): void
    {
        $exist = $this->where('refund_no', $refundNo)->find();
        if ($exist && intval($exist['status']) === \app\common\service\aftersale\RefundStatus::COMPLETED) {
            return;
        }
        if ($exist) {
            $this->markCompleted($refundNo, $result, $amount);
            return;
        }
        $now = time();
        $data = [
            'refund_no'     => $refundNo,
            'order_no'      => (string)($order['order_no'] ?? ''),
            'order_id'      => intval($order['id'] ?? 0),
            'app'           => (string)($order['app'] ?? ''),
            'shopid'        => intval($order['shopid'] ?? 0),
            'uid'           => intval($order['uid'] ?? 0),
            'type'          => 1,
            'status'               => \app\common\service\aftersale\RefundStatus::COMPLETED,
            'order_fee'            => intval($order['paid_fee'] ?? 0),
            'refund_fee'           => $amount,
            'include_delivery_fee' => intval($refund['include_delivery_fee'] ?? 0) === 1 ? 1 : 0,
            'refund_to'            => $refundTo,
            'reason'               => (string)($refund['remark'] ?? ''),
            'source'               => intval($refund['source'] ?? 2),
            'out_refund_no' => null,
            'gateway_result' => json_encode($result, JSON_UNESCAPED_UNICODE),
            'complete_time' => $now,
            'create_time'   => $now,
            'update_time'   => $now,
        ];
        $this->edit($data);
        RefundLog::write($refundNo, (string)$data['order_no'], 0, \app\common\service\aftersale\RefundStatus::COMPLETED, '按已完成流水补记', '');
    }
}
