<?php
/**
 * Copyright (c) 2026 erik <erik@erik.xyz> — https://erik.xyz
 */

namespace app\controller\v1;

use app\common\ApiResponse;
use app\common\CircuitBreakerOpenException;
use app\common\DistributedLock;
use app\common\LockTimeoutException;
use app\common\Money;
use app\common\PaymentGateway as Gateway;
use app\common\PaymentSuccessService;
use app\common\RefundHelper;
use app\common\RiskEngine;
use app\model\OrderLogs;
use app\model\Orders;
use app\model\PaymentGatewayMethods;
use app\model\Payments;
use app\model\Refunds;
use support\Db;
use Webman\Http\Request;

class PaymentController extends \app\controller\BaseApiController
{
    /**
     * 获取可用支付方式（按国家+币种）
     * GET /api/payment/methods?country=DE&currency=EUR
     */
    public function methods(Request $request): \support\Response
    {
        $country = $request->input('country', 'US');
        $currency = $request->input('currency', 'USD');

        $methods = PaymentGatewayMethods::where('status', 1)
            ->whereJsonContains('countries', $country)
            ->whereJsonContains('currencies', $currency)
            ->with('gateway')
            ->get()
            // 仅返回已实现网关，避免向前端暴露 Klarna/Adyen 等未实现配置
            ->filter(fn($m) => in_array($m->gateway->code ?? '', ['stripe', 'paypal']))
            ->map(fn($m) => [
                'id' => $m->id,
                'gateway' => $m->gateway->code ?? '',
                'gateway_name' => $m->gateway->name ?? '',
                'method_code' => $m->method_code,
                'method_name' => $this->methodName($m->method_code),
                'min_amount' => $m->min_amount,
                'max_amount' => $m->max_amount,
                'is_bnpl' => in_array($m->method_code, ['klarna_paylater', 'afterpay']),
            ]);

        return ApiResponse::success($methods);
    }

    /**
     * 创建支付
     * POST /api/payment/create
     */
    public function create(Request $request): \support\Response
    {
        $userId = $request->userId;
        $orderId = $request->input('order_id');
        $gateway = $request->input('gateway', 'stripe');
        $method = $request->input('method', 'card');

        $order = Orders::where('id', $orderId)->where('user_id', $userId)->first();
        if (!$order) {
            return ApiResponse::fail('订单不存在', 404);
        }

        if ($order->status !== 0) {
            return ApiResponse::fail('订单状态不可支付', 422);
        }

        // 幂等：订单粒度锁内刷新订单状态并查待支付记录，重复请求复用同一支付单，不再重复创建/调网关
        // TTL 120s 覆盖 Stripe/PayPal 网关调用耗时；与 OrderController 取消/UnpaidOrderCron 共用此锁
        try {
            return DistributedLock::run('lock:payment:' . $order->id, function () use ($order, $userId, $gateway, $method, $request) {
                $order->refresh();
                if ((int) $order->status !== 0) {
                    return ApiResponse::fail('订单状态不可支付', 422);
                }

                $existing = Payments::where('order_id', $order->id)->where('status', 0)->first();
                if ($existing && (string) $existing->transaction_no !== '') {
                    // 复用待支付单：client_secret 从创建时落库的 gateway_data 还原（如 Stripe 需前端确认）
                    $gatewayData = json_decode((string) $existing->gateway_data, true) ?: [];
                    return ApiResponse::success([
                        'payment_id' => $existing->id,
                        'order_no' => $order->order_no,
                        'amount' => $existing->amount,
                        'currency' => $existing->currency_code,
                        'gateway' => $existing->gateway,
                        'method' => $existing->method,
                        'client_secret' => (string) ($gatewayData['client_secret'] ?? ''),
                        'txn_id' => (string) $existing->transaction_no,
                    ], '支付创建成功');
                }

                if ($existing) {
                    // 上次网关调用结果未知（超时/断连）留下的待支付单：复用同一记录与幂等键重试
                    $payment = $existing;
                    $gateway = (string) $payment->gateway;
                    $method = (string) $payment->method;
                } else {
                    // 创建支付记录
                    $payment = Payments::create([
                        'order_id' => $order->id,
                        'user_id' => $userId,
                        'gateway' => $gateway,
                        'method' => $method,
                        'amount' => $order->pay_amount,
                        'currency_code' => $order->currency_code,
                        'status' => 0,  // 待支付
                    ]);

                    // 风控旁路打分（支付事件，bypass 模式不阻断）
                    $riskContext = [
                        'user_id' => $userId,
                        'ip' => $request->getRealIp(),
                        'amount' => (string) $order->pay_amount, // 金额入参统一字符串（RiskEngine 内归一）
                        'order_id' => $order->id,
                    ];
                    RiskEngine::log('payment_create', $riskContext, RiskEngine::score('payment_create', $riskContext));
                }

                // 调用支付网关（payment_id 作为网关幂等键，重试复用同一交易）
                try {
                    $gatewayObj = Gateway::make($gateway);
                    $result = $gatewayObj->createPayment([
                        'amount' => $order->pay_amount,
                        'currency' => $order->currency_code,
                        'order_id' => $order->id,
                        'order_no' => $order->order_no,
                        'payment_id' => (string) $payment->id,
                        'methods' => [$method],
                    ]);
                } catch (\InvalidArgumentException $e) {
                    $payment->status = 3;
                    $payment->save();
                    return ApiResponse::fail('不支持的支付网关: ' . $gateway, 422);
                } catch (CircuitBreakerOpenException $e) {
                    // 熔断中：未调用网关，保留待支付单以便稍后重试（同一记录/幂等键）
                    return ApiResponse::fail('支付服务暂不可用，请稍后重试', 503);
                } catch (\Throwable $e) {
                    if (self::isAmbiguousGatewayError($e)) {
                        // 结果未知（超时/断连）：保持待支付并保留幂等键，重试复用同一网关交易
                        $payment->gateway_data = json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
                        $payment->save();
                        \support\Log::warning('支付创建结果未知，保留待支付重试 [gateway=' . $gateway . ', order=' . $order->order_no . ']: ' . $e->getMessage(), [
                            'payment_id' => $payment->id,
                        ]);
                        return ApiResponse::fail('支付服务响应超时，请稍后重试', 503);
                    }
                    $payment->status = 3;
                    $payment->save();
                    \support\Log::error('支付创建失败 [gateway=' . $gateway . ', order=' . $order->order_no . ']: ' . $e->getMessage(), [
                        'payment_id' => $payment->id,
                        'trace' => $e->getTraceAsString(),
                    ]);
                    return ApiResponse::fail('支付网关错误，请稍后重试', 500);
                }

                // 网关调用期间订单可能被取消/驳回：撤销刚创建的网关交易，避免已取消订单仍可支付
                $order->refresh();
                if ((int) $order->status !== 0) {
                    try {
                        $gatewayObj->cancelPayment((string) $result['txn_id']);
                    } catch (\Throwable $e) {
                        \support\Log::warning('订单状态已变化，撤销网关支付失败 [order=' . $order->order_no . ']: ' . $e->getMessage(), [
                            'payment_id' => $payment->id,
                        ]);
                    }
                    $payment->status = 3;
                    $payment->transaction_no = $result['txn_id'];
                    $payment->gateway_data = json_encode([
                        'reason' => 'order_status_changed',
                        'status' => $result['status'] ?? '',
                    ], JSON_UNESCAPED_UNICODE);
                    $payment->save();
                    return ApiResponse::fail('订单状态已变化，请刷新后重试', 422);
                }

                // 记录网关交易号与创建结果（client_secret 供重试/前端确认复用）
                $payment->transaction_no = $result['txn_id'];
                $payment->gateway_data = json_encode([
                    'client_secret' => $result['client_secret'] ?? '',
                    'status' => $result['status'] ?? '',
                    'txn_id' => $result['txn_id'],
                ], JSON_UNESCAPED_UNICODE);
                $payment->save();

                return ApiResponse::success([
                    'payment_id' => $payment->id,
                    'order_no' => $order->order_no,
                    'amount' => $order->pay_amount,
                    'currency' => $order->currency_code,
                    'gateway' => $payment->gateway,
                    'method' => $payment->method,
                    'client_secret' => $result['client_secret'] ?? '',
                    'txn_id' => $result['txn_id'],
                ], '支付创建成功');
            }, 120, 5);
        } catch (LockTimeoutException $e) {
            return ApiResponse::fail('操作繁忙，请稍后重试', 429);
        } catch (\Throwable $e) {
            // 数据库/系统异常不向客户端泄露细节
            \support\Log::error('支付创建失败 [order=' . $order->order_no . ']: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);
            return ApiResponse::fail('支付创建失败，请稍后重试', 500);
        }
    }

    /**
     * 网关调用结果是否未知（连接超时/中断/5xx）：远端可能已创建交易，不能按失败处理
     */
    private static function isAmbiguousGatewayError(\Throwable $e): bool
    {
        return $e instanceof \GuzzleHttp\Exception\ConnectException
            || $e instanceof \GuzzleHttp\Exception\ServerException
            || $e instanceof \Stripe\Exception\ApiConnectionException;
    }

    /**
     * 查询支付状态
     * GET /api/payment/status/{id}
     */
    public function status(Request $request, string $id): \support\Response
    {
        $id = $this->decodedId($id);
        // 限定当前用户，防止越权查询他人支付记录
        $payment = Payments::where('id', $id)->where('user_id', $request->userId)->first();
        if (!$payment) {
            return ApiResponse::fail('支付记录不存在', 404);
        }

        $statusText = ['待支付', '已支付', '已退款', '失败'][$payment->status] ?? '未知';

        return ApiResponse::success([
            'status' => $payment->status,
            'status_text' => $statusText,
            'transaction_no' => $payment->transaction_no,
        ]);
    }

    /**
     * 支付Webhook回调
     * POST /webhook/payment/{gateway}
     * 覆盖成功/退款/失败事件，未识别事件显式记录支付日志
     */
    public function webhook(Request $request, string $gateway): \support\Response
    {
        $payload = $request->rawBody();
        $signature = $request->header('Stripe-Signature', '');
        $headers = $request->header();   // webman 以小写键返回全部 header，PayPal 验签字段从这读取

        try {
            $gatewayObj = Gateway::make($gateway);
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::fail('未知支付网关', 404);
        }

        try {
            $verified = $gatewayObj->verifyWebhook($payload, $signature, $headers);
        } catch (\Throwable $e) {
            \support\Log::error("支付 webhook 验签异常 [{$gateway}]: " . $e->getMessage());
            return ApiResponse::fail('签名验证失败', 403);
        }
        if (!$verified) {
            return ApiResponse::fail('签名验证失败', 403);
        }

        // 解析事件并按类型分发：成功/退款/失败显式处理，未识别事件记录日志
        $event = json_decode($payload, true);
        $eventType = $event['type'] ?? '';
        $eventId = $event['id'] ?? '';

        try {
            switch ($eventType) {
                case 'payment_intent.succeeded':
                case 'PAYMENT.CAPTURE.COMPLETED':
                    $this->handlePaymentSucceeded($event, $eventType);
                    break;
                case 'payment_intent.refunded':
                case 'PAYMENT.CAPTURE.REFUNDED':
                    $this->handlePaymentRefunded($event, $eventType);
                    break;
                case 'payment_intent.payment_failed':
                case 'PAYMENT.CAPTURE.DENIED':
                    $this->handlePaymentFailed($event, $eventType);
                    break;
                default:
                    \support\Log::info("支付 webhook 未处理事件 [{$gateway}] id={$eventId} type={$eventType}");
            }
        } catch (\Throwable $e) {
            \support\Log::error('支付 webhook 处理失败: ' . $e->getMessage(), [
                'gateway' => $gateway,
                'event' => $eventId,
                'trace' => $e->getTraceAsString(),
            ]);
            return ApiResponse::fail('webhook 处理失败', 500);
        }

        return ApiResponse::success(null, 'ok');
    }

    /**
     * 支付成功事件：订单置已付款 + 支付记录 + 分账（幂等：仅待付款记录可入账）
     */
    private function handlePaymentSucceeded(array $event, string $eventType): void
    {
        $txnId = '';
        if ($eventType === 'payment_intent.succeeded') {
            $txnId = $event['data']['object']['id'] ?? '';
        } elseif ($eventType === 'PAYMENT.CAPTURE.COMPLETED') {
            // PayPal 捕获完成：优先按订单号匹配（create 时保存的 transaction_no 为订单号）
            $txnId = $event['data']['resource']['supplementary_data']['related_ids']['order_id'] ?? '';
            if ($txnId === '') {
                $txnId = $event['data']['resource']['id'] ?? '';
            }
        }
        if ($txnId === '') {
            return;
        }

        $payment = Payments::where('transaction_no', $txnId)->first();
        if (!$payment) {
            return; // 未知支付单，忽略
        }

        // 订单/支付/分账/销量统一由 PaymentSuccessService 入账（与对账补单共用）
        PaymentSuccessService::apply($payment, $txnId);
    }

    /**
     * 退款事件：落退款记录 + 联动支付/订单状态（同一事件重复投递不重复入账）
     */
    private function handlePaymentRefunded(array $event, string $eventType): void
    {
        $eventId = $event['id'] ?? '';
        if ($eventType === 'payment_intent.refunded') {
            // Stripe：amount_refunded 为累计已退金额（分），先 ÷100 还原为元级字符串
            $object = $event['data']['object'] ?? [];
            $txnId = (string) ($object['id'] ?? '');
            $refundedTotal = Money::fromCents((string) ($object['amount_refunded'] ?? 0));
        } else {
            // PayPal：resource.amount 为单笔退款金额（元）
            $resource = $event['data']['resource'] ?? [];
            $txnId = (string) ($resource['supplementary_data']['related_ids']['order_id'] ?? $resource['capture_id'] ?? $resource['id'] ?? '');
            $refundedTotal = Money::round((string) ($resource['amount']['value'] ?? '0'));
        }
        if ($txnId === '' || Money::cmp($refundedTotal, '0') <= 0 || $eventId === '') {
            return;
        }

        $payment = Payments::where('transaction_no', $txnId)->first();
        if (!$payment || (int) $payment->status !== 1) {
            return; // 无支付记录或未支付完成，忽略
        }

        // 增量口径：Stripe 累计值取差值，PayPal 单笔金额直接用（十进制差后 round 2 位）
        $amount = $eventType === 'payment_intent.refunded'
            ? Money::round(Money::sub($refundedTotal, (string) $payment->refunded_amount))
            : $refundedTotal;

        // 事件幂等：refund_no 由事件 ID 派生，重复投递跳过（uk_refund_no 兜底防并发重复插入）
        $refundNo = 'WH' . substr(md5($eventId), 0, 29);
        if (Money::cmp($amount, '0') <= 0 || Refunds::where('refund_no', $refundNo)->exists()) {
            return;
        }

        Db::transaction(function () use ($payment, $refundNo, $amount) {
            $refund = Refunds::create([
                'order_id' => $payment->order_id,
                'user_id' => $payment->user_id,
                'refund_no' => $refundNo,
                'type' => 1,
                'amount' => $amount,
                'reason' => '网关退款回调',
                'status' => 3,
                'refunded_at' => date('Y-m-d H:i:s'),
            ]);
            RefundHelper::markRefunded($refund, $payment, $amount, 'system', '网关退款回调入账');
        });
    }

    /**
     * 支付失败事件：支付记录标记失败 + 订单日志（订单保持待付款，用户可重试）
     */
    private function handlePaymentFailed(array $event, string $eventType): void
    {
        if ($eventType === 'payment_intent.payment_failed') {
            $object = $event['data']['object'] ?? [];
            $txnId = (string) ($object['id'] ?? '');
            $error = (string) ($object['last_payment_error']['message'] ?? '');
        } else {
            // PAYMENT.CAPTURE.DENIED
            $resource = $event['data']['resource'] ?? [];
            $txnId = (string) ($resource['supplementary_data']['related_ids']['order_id'] ?? $resource['id'] ?? '');
            $error = (string) ($resource['status_details']['reason'] ?? '');
        }
        if ($txnId === '') {
            return;
        }

        $payment = Payments::where('transaction_no', $txnId)->first();
        if (!$payment || (int) $payment->status !== 0) {
            return; // 未知或非待支付状态，忽略（幂等）
        }

        $payment->status = 3;
        $payment->gateway_data = json_encode(['error' => $error], JSON_UNESCAPED_UNICODE);
        $payment->save();

        OrderLogs::create([
            'order_id' => $payment->order_id,
            'from_status' => 0,
            'to_status' => 0,
            'operator' => 'system',
            'remark' => '支付失败：' . ($error !== '' ? $error : '网关返回失败事件'),
        ]);
    }

    private function methodName(string $code): string
    {
        return [
            'card' => '信用卡/借记卡',
            'ideal' => 'iDEAL',
            'sofort' => 'SOFORT',
            'klarna_paylater' => 'Klarna先买后付',
            'afterpay' => 'Afterpay分期',
            'paypal' => 'PayPal',
            'bancontact' => 'Bancontact',
            'giropay' => 'Giropay',
            'eps' => 'EPS',
            'alipay' => '支付宝',
            'wechat_pay' => '微信支付',
        ][$code] ?? $code;
    }
}
