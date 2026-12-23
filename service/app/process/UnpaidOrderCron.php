<?php
/**
 * Copyright (c) 2026 erik <erik@erik.xyz> — https://erik.xyz
 */

namespace app\process;

use app\common\BusinessException;
use app\common\DistributedLock;
use app\common\OrderCancellation;
use app\common\PendingPaymentGuard;
use app\model\Orders;
use support\Log;
use Workerman\Worker;

/**
 * 未付款订单超时自动取消（每 300 秒）
 * 超时分钟数由 cron.unpaid_cancel_minutes 配置，取消时恢复库存并退还优惠券；
 * 已发起网关支付的待支付单先撤销网关交易，撤销失败（已支付/处理中）则留待回调/对账入账。
 */
class UnpaidOrderCron
{
    private static int $interval = 300;

    public function onWorkerStart(Worker $worker): void
    {
        while (true) {
            $start = microtime(true);
            try {
                // 多实例互斥：同一时刻只允许一个实例执行
                DistributedLock::once('lock:cron:unpaid_order', fn () => self::run(), 240);
            } catch (\Throwable $e) {
                Log::error('UnpaidOrderCron 执行异常: ' . $e->getMessage());
            }
            $sleep = max(1, self::$interval - (int)(microtime(true) - $start));
            sleep($sleep);
        }
    }

    public static function run(): void
    {
        $minutes = max(1, (int) config('cron.unpaid_cancel_minutes', 30));
        $deadline = date('Y-m-d H:i:s', time() - $minutes * 60);
        $orders = Orders::where('status', 0)
            ->where('created_at', '<', $deadline)
            ->limit(200)
            ->get();
        if ($orders->isEmpty()) {
            return;
        }

        $canceled = 0;
        foreach ($orders as $order) {
            try {
                // 与 PaymentController::create 共用订单支付锁；拿不到锁说明支付创建中，下一轮再处理
                $done = DistributedLock::once('lock:payment:' . $order->id, function () use ($order) {
                    if (!PendingPaymentGuard::closePending($order)) {
                        return false; // 网关交易已完成/处理中，留给回调或对账入账
                    }
                    OrderCancellation::cancel($order, [0], 'system', '超时未付款自动取消');
                    return true;
                }, 120);
                if ($done === true) {
                    $canceled++;
                }
            } catch (BusinessException $e) {
                // 状态已变化（已支付/已取消），跳过
                continue;
            } catch (\Throwable $e) {
                // 单笔失败不影响其余订单
                Log::error("UnpaidOrderCron 取消失败 order_id={$order->id}: " . $e->getMessage());
            }
        }
        Log::info("UnpaidOrderCron 完成，自动取消 {$canceled} 个未付款订单");
    }
}
