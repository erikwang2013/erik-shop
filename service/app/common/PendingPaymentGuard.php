<?php
/**
 * Copyright (c) 2026 erik <erik@erik.xyz> — https://erik.xyz
 */

namespace app\common;

use app\model\Orders;
use app\model\Payments;

/**
 * 取消订单前关闭待支付的网关交易
 *
 * 超时/用户取消时，若存在已发起网关支付的待支付单，先撤销网关侧交易再把支付单置失败；
 * 撤销失败（已支付/处理中/网关异常）返回 false，调用方不得取消订单，避免已取消订单仍可付款。
 * 调用方需持有 lock:payment:{orderId}，与 PaymentController::create 串行。
 */
class PendingPaymentGuard
{
    /**
     * @return bool true=已无活跃网关支付，可安全取消订单
     */
    public static function closePending(Orders $order): bool
    {
        // PayPal 买家批准/捕获窗口约 3h+3h，窗口内未完成单不强行本地作废
        $paypalHoldSeconds = max(0, (int) config('cron.paypal_pending_hold_minutes', 360)) * 60;
        $pending = Payments::where('order_id', $order->id)->where('status', 0)->get();

        foreach ($pending as $payment) {
            $txnId = (string) $payment->transaction_no;
            if ($txnId === '') {
                // 未创建网关交易（或上次调用结果未知）：本地无活跃交易，直接置失败
                $payment->status = 3;
                $payment->save();
                continue;
            }
            if ($payment->gateway === 'paypal' && $paypalHoldSeconds > 0
                && strtotime((string) $payment->created_at) > time() - $paypalHoldSeconds) {
                return false;
            }
            try {
                $canceled = PaymentGateway::make((string) $payment->gateway)->cancelPayment($txnId);
            } catch (\Throwable $e) {
                $canceled = false;
            }
            if (!$canceled) {
                return false;
            }
            $payment->status = 3;
            $payment->gateway_data = json_encode([
                'canceled_at' => date('Y-m-d H:i:s'),
                'reason' => 'order_canceled',
            ], JSON_UNESCAPED_UNICODE);
            $payment->save();
        }

        return true;
    }
}
