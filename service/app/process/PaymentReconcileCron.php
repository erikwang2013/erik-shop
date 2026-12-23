<?php
/**
 * Copyright (c) 2026 erik <erik@erik.xyz> — https://erik.xyz
 */

namespace app\process;

use app\common\DistributedLock;
use app\common\PaymentSuccessService;
use app\model\Payments;
use GuzzleHttp\Client as HttpClient;
use Stripe\StripeClient;
use support\Log;
use Workerman\Worker;

/**
 * 支付对账 — 每6小时核对超过2小时仍处于待支付状态的订单
 * 网关凭据已配置时查询真实支付状态并同步（stripe/paypal），否则跳过并记录。
 * 已成功 → 统一入账；超时未完成/已取消 → 取消网关交易并置失败，释放订单库存。
 */
class PaymentReconcileCron
{
    private static int $interval = 21600;

    public function onWorkerStart(Worker $worker): void
    {
        while (true) {
            $start = microtime(true);
            try {
                // 多实例互斥：同一时刻只允许一个实例执行
                DistributedLock::once('lock:cron:payment_reconcile', fn () => self::run(), 1800);
            } catch (\Throwable $e) {
                Log::error('PaymentReconcileCron 执行异常: ' . $e->getMessage());
            }
            $sleep = max(1, self::$interval - (int)(microtime(true) - $start));
            sleep($sleep);
        }
    }

    public static function run(): void
    {
        $stripeKey = (string) config('payment.stripe.secret_key', '');
        $paypalClientId = (string) config('payment.paypal.client_id', '');
        $paypalSecret = (string) config('payment.paypal.client_secret', '');
        if ($stripeKey === '' && $paypalClientId === '') {
            Log::info('PaymentReconcileCron 跳过：未配置 Stripe/PayPal 网关凭据');
            return;
        }

        $deadline = date('Y-m-d H:i:s', strtotime('-2 hours'));
        $payments = Payments::where('status', 0)
            ->whereNotNull('transaction_no')
            ->where('transaction_no', '!=', '')
            ->where('created_at', '<', $deadline)
            ->orderBy('id', 'desc')
            ->limit(200)
            ->get();
        if ($payments->isEmpty()) {
            return;
        }

        $stripe = $stripeKey !== '' ? new StripeClient($stripeKey) : null;
        $http = $paypalClientId !== '' ? new HttpClient(['timeout' => 15]) : null;
        $paypalHoldSeconds = max(0, (int) config('cron.paypal_pending_hold_minutes', 360)) * 60;
        $reconciled = 0;

        foreach ($payments as $payment) {
            try {
                if ($payment->gateway === 'stripe' && $stripe) {
                    $intent = $stripe->paymentIntents->retrieve($payment->transaction_no);
                    $status = $intent->status;
                    if ($status === 'succeeded') {
                        if (PaymentSuccessService::apply($payment, (string) $payment->transaction_no)) {
                            $reconciled++;
                        }
                    } elseif ($status === 'canceled') {
                        self::markFailed($payment, '对账：Stripe 支付已取消');
                        $reconciled++;
                    } elseif (in_array($status, ['requires_payment_method', 'requires_confirmation', 'requires_action'], true)) {
                        // 超时未完成：先撤销网关侧 PaymentIntent 再置失败，避免取消后仍可付款
                        $stripe->paymentIntents->cancel($payment->transaction_no);
                        self::markFailed($payment, '对账：超时未完成，已取消 Stripe 支付');
                        $reconciled++;
                    }
                    // processing / requires_capture 等中间态留待下一轮
                } elseif ($payment->gateway === 'paypal' && $http) {
                    $base = 'https://api-m.' . (config('payment.paypal.mode', 'sandbox') === 'live' ? '' : 'sandbox.') . 'paypal.com';
                    $tokenResponse = $http->post($base . '/v1/oauth2/token', [
                        'auth' => [$paypalClientId, $paypalSecret],
                        'form_params' => ['grant_type' => 'client_credentials'],
                    ]);
                    $token = json_decode($tokenResponse->getBody(), true)['access_token'] ?? '';
                    if ($token === '') {
                        continue;
                    }
                    $order = $http->get($base . '/v2/checkout/orders/' . $payment->transaction_no, [
                        'headers' => ['Authorization' => "Bearer {$token}"],
                    ]);
                    $status = json_decode($order->getBody(), true)['status'] ?? '';
                    if ($status === 'COMPLETED') {
                        // 与 webhook 共用入账逻辑：补单同时更新订单、分账、销量
                        if (PaymentSuccessService::apply($payment, (string) $payment->transaction_no)) {
                            $reconciled++;
                        }
                    } elseif (in_array($status, ['VOIDED', 'EXPIRED'], true)) {
                        self::markFailed($payment, '对账：PayPal 订单已作废/过期');
                        $reconciled++;
                    } elseif ($paypalHoldSeconds > 0
                        && strtotime((string) $payment->created_at) <= time() - $paypalHoldSeconds) {
                        // PayPal 买家批准/捕获窗口已过仍未完成：置失败释放订单/库存
                        self::markFailed($payment, '对账：PayPal 支付超时未完成');
                        $reconciled++;
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('PaymentReconcileCron 核对失败 txn=' . $payment->transaction_no . ': ' . $e->getMessage());
            }
        }
        Log::info("PaymentReconcileCron 完成，核对更新 {$reconciled} 笔支付");
    }

    private static function markFailed(Payments $payment, string $reason): void
    {
        $data = json_decode((string) $payment->gateway_data, true) ?: [];
        $data['reconcile'] = $reason;
        $payment->status = 3;
        $payment->gateway_data = json_encode($data, JSON_UNESCAPED_UNICODE);
        $payment->save();
    }
}
