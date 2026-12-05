<?php

namespace App\Services;

use App\Models\PaymentOrder;
use App\Models\TokenGrant;
use App\Models\UserSubscription;

class SubscriptionAuditService
{
    /**
     * 已支付套餐订单的发放异常。只检查套餐余额大于 0 的订单，
     * 避免把早期纯账户余额套餐误报成缺发放。
     *
     * @return list<array<string,mixed>>
     */
    public function issues(): array
    {
        $orders = PaymentOrder::query()
            ->with('user')
            ->where('order_type', 'plan')
            ->where('status', 'delivered')
            ->where('token_quota', '>', 0)
            ->orderByDesc('id')
            ->get();

        $issues = [];

        foreach ($orders as $order) {
            $subscriptions = UserSubscription::query()
                ->where('payment_order_id', $order->id)
                ->orderBy('id')
                ->get();

            if ($subscriptions->isEmpty()) {
                // 续费订单通常沿用首笔订单创建的订阅，payment_order_id 不会更新。
                // 只要同一用户、同一套餐仍有有效订阅，就不算“未找到订阅”。
                $samePlanSubscription = UserSubscription::query()
                    ->where('user_id', $order->user_id)
                    ->where('plan_id', $order->plan_id)
                    ->where('status', 'active')
                    ->where('expires_at', '>', now())
                    ->exists();

                if (! $samePlanSubscription) {
                    $issues[] = $this->issue($order, 'missing_subscription', '已支付但未找到对应订阅');
                }

                continue;
            }

            foreach ($subscriptions as $subscription) {
                if ((int) $subscription->token_quota <= 0) {
                    continue;
                }

                $grants = TokenGrant::query()
                    ->where('subscription_id', $subscription->id)
                    ->where('amount', '>', 0)
                    ->orderBy('starts_at')
                    ->orderBy('id')
                    ->get();

                if ($grants->isEmpty()) {
                    $issues[] = $this->issue($order, 'missing_grant', '订阅存在，但没有任何套餐余额发放记录');

                    continue;
                }

                $startsAt = $subscription->starts_at;
                $now = now();

                if ($startsAt && $startsAt->isFuture()) {
                    $hasFirstGrant = $grants->contains(function (TokenGrant $grant) use ($startsAt) {
                        return $grant->starts_at
                            && abs($grant->starts_at->getTimestamp() - $startsAt->getTimestamp()) <= 2;
                    });

                    if (! $hasFirstGrant) {
                        $issues[] = $this->issue($order, 'missing_queued_grant', '待生效订阅缺少首期发放记录');
                    }

                    continue;
                }

                $hasCoveringGrant = $grants->contains(function (TokenGrant $grant) use ($now) {
                    return ($grant->starts_at === null || $grant->starts_at->lessThanOrEqualTo($now))
                        && ($grant->expires_at === null || $grant->expires_at->greaterThan($now));
                });

                if (! $hasCoveringGrant) {
                    $issues[] = $this->issue($order, 'no_active_grant', '订阅已生效，但没有覆盖当前时间的发放记录');
                }
            }
        }

        return $issues;
    }

    public function summary(): array
    {
        $issues = $this->issues();

        return [
            'count' => count($issues),
            'items' => array_slice($issues, 0, 10),
        ];
    }

    private function issue(PaymentOrder $order, string $type, string $message): array
    {
        return [
            'type' => $type,
            'message' => $message,
            'order_id' => $order->id,
            'order_no' => $order->order_no,
            'user_id' => $order->user_id,
            'username' => $order->user?->username,
            'plan_name' => $order->plan_name,
            'token_quota' => (int) $order->token_quota,
            'delivered_at' => $order->delivered_at?->toDateTimeString(),
        ];
    }
}
