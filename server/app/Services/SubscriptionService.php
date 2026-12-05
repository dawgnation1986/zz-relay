<?php

namespace App\Services;

use App\Models\PaymentOrder;
use App\Models\Plan;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserSubscription;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SubscriptionService
{
    public function plans(): Collection
    {
        return Plan::query()
            ->where('status', true)
            ->orderBy('sort')
            ->orderBy('price_cny')
            ->get();
    }

    public function current(User $user): ?UserSubscription
    {
        return UserSubscription::query()
            ->where('user_id', $user->id)
            ->orderByDesc('expires_at')
            ->orderByDesc('id')
            ->first();
    }

    public function summary(User $user): array
    {
        $subscription = $this->current($user);
        $reminderDays = max(1, (int) Setting::get('subscription_reminder_days', 7));

        if (! $subscription) {
            return [
                'active' => false,
                'plan_name' => null,
                'expires_at' => null,
                'days_left' => 0,
                'expiring' => false,
                'reminder_days' => $reminderDays,
                'card_theme' => 'white',
                'card_effect' => 'none',
            ];
        }

        $active = $subscription->isActive();
        $daysLeft = $subscription->daysLeft();
        $plan = $subscription->plan;

        return [
            'active' => $active,
            'plan_name' => $subscription->plan_name,
            'expires_at' => $subscription->expires_at?->toDateTimeString(),
            'days_left' => $daysLeft,
            'expiring' => $active && $daysLeft <= $reminderDays,
            'reminder_days' => $reminderDays,
            'quota' => (int) $subscription->quota,
            'card_theme' => $plan?->card_theme ?: 'white',
            'card_effect' => $plan?->card_effect ?: 'none',
        ];
    }

    /**
     * 套餐支付成功后生效。已有未到期套餐时从原到期时间顺延，不开自动续费。
     */
    public function activateFromOrder(PaymentOrder $order): ?UserSubscription
    {
        if ($order->order_type !== 'plan') {
            return null;
        }

        $plan = $order->plan_id ? Plan::query()->find($order->plan_id) : null;
        $days = max(1, (int) ($order->subscription_days ?: $plan?->duration_days ?: 30));

        return DB::transaction(function () use ($order, $plan, $days) {
            $latest = UserSubscription::query()
                ->where('user_id', $order->user_id)
                ->orderByDesc('expires_at')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            $start = $latest && $latest->expires_at && $latest->expires_at->isFuture()
                ? $latest->expires_at->copy()
                : now();

            return UserSubscription::query()->create([
                'user_id' => $order->user_id,
                'plan_id' => $order->plan_id,
                'plan_name' => $order->plan_name ?: ($plan?->name ?: '套餐'),
                'price_cny' => (float) $order->pay_amount,
                'quota' => (int) $order->quota,
                'starts_at' => $start,
                'expires_at' => $start->copy()->addDays($days),
                'payment_order_id' => $order->id,
            ]);
        });
    }

    /**
     * 管理员直接发放套餐：立即增加额度，并创建或顺延订阅，不生成支付订单。
     */
    public function grant(User $user, Plan $plan, int $days, ?int $quota = null): UserSubscription
    {
        $days = max(1, min(3650, $days));
        $quota = max(0, (int) ($quota ?? $plan->quota));

        return DB::transaction(function () use ($user, $plan, $days, $quota) {
            if ($quota > 0) {
                User::query()->whereKey($user->id)->increment('quota', $quota);
            }

            $latest = UserSubscription::query()
                ->where('user_id', $user->id)
                ->orderByDesc('expires_at')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            $start = $latest && $latest->expires_at && $latest->expires_at->isFuture()
                ? $latest->expires_at->copy()
                : now();

            return UserSubscription::query()->create([
                'user_id' => $user->id,
                'plan_id' => $plan->id,
                'plan_name' => $plan->name,
                'price_cny' => 0,
                'quota' => $quota,
                'starts_at' => $start,
                'expires_at' => $start->copy()->addDays($days),
                'payment_order_id' => null,
            ]);
        });
    }
}
