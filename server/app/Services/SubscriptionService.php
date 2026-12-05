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
    public function __construct(private readonly TokenGrantService $tokenGrants)
    {
    }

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
            ->where('status', 'active')
            ->where('expires_at', '>', now())
            ->orderByDesc('expires_at')
            ->orderByDesc('id')
            ->first();
    }

    public function summary(User $user): array
    {
        $subscription = $this->current($user);
        $reminderDays = max(1, (int) Setting::get('subscription_reminder_days', 7));
        $tokenSummary = $this->tokenGrants->summary($user);

        if (! $subscription) {
            return [
                'active' => false,
                'plan_name' => null,
                'expires_at' => null,
                'days_left' => 0,
                'expiring' => false,
                'reminder_days' => $reminderDays,
                'token_quota' => 0,
                'token_used' => 0,
                'token_remaining' => 0,
                'legacy_token' => false,
                'token_balance' => $tokenSummary['balance'],
                'billing_priority' => $tokenSummary['priority'],
                'next_token_expires_at' => $tokenSummary['next_expires_at'],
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
            'token_quota' => (int) $subscription->token_quota,
            'token_used' => (int) $subscription->token_used,
            'token_remaining' => $subscription->tokenRemaining(),
            'legacy_token' => (int) $subscription->token_quota > 0 && ! $subscription->tokenGrants()->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->exists(),
            'token_balance' => $tokenSummary['balance'],
            'billing_priority' => $tokenSummary['priority'],
            'next_token_expires_at' => $tokenSummary['next_expires_at'],
            'card_theme' => $plan?->card_theme ?: 'white',
            'card_effect' => $plan?->card_effect ?: 'none',
        ];
    }

    /**
     * 套餐变更预览：升级立即生效并按剩余价值抵扣；降级到期后生效；续费从到期日顺延。
     */
    public function previewChange(User $user, Plan $plan): array
    {
        $current = $this->current($user);
        $price = round((float) $plan->price_cny, 2);

        if (! $current) {
            return [
                'type' => 'new',
                'allowed' => true,
                'current_plan_name' => null,
                'credit_cny' => 0,
                'payable_cny' => $price,
                'effective_at' => now()->toDateTimeString(),
                'remaining_days' => 0,
            ];
        }

        $currentPlan = $current->plan;
        $currentPrice = round((float) ($currentPlan?->price_cny ?? $current->price_cny), 2);
        $remainingDays = $current->daysLeft();

        if ((int) $current->plan_id === (int) $plan->id) {
            return [
                'type' => 'renew',
                'allowed' => true,
                'current_plan_name' => $current->plan_name,
                'credit_cny' => 0,
                'payable_cny' => $price,
                'effective_at' => $current->expires_at?->toDateTimeString(),
                'remaining_days' => $remainingDays,
            ];
        }

        if ($this->isHigherPlan($plan, $currentPlan, $currentPrice)) {
            $starts = $current->starts_at?->getTimestamp() ?? now()->getTimestamp();
            $ends = $current->expires_at?->getTimestamp() ?? now()->getTimestamp();
            $total = max(1, $ends - $starts);
            $remaining = max(0, min($total, $ends - now()->getTimestamp()));
            $credit = round($currentPrice * ($remaining / $total), 2);

            return [
                'type' => 'upgrade',
                'allowed' => true,
                'current_plan_name' => $current->plan_name,
                'credit_cny' => $credit,
                'payable_cny' => max(0, round($price - $credit, 2)),
                'effective_at' => now()->toDateTimeString(),
                'remaining_days' => $remainingDays,
            ];
        }

        return [
            'type' => 'downgrade',
            'allowed' => false,
            'current_plan_name' => $current->plan_name,
            'credit_cny' => 0,
            'payable_cny' => 0,
            'effective_at' => $current->expires_at?->toDateTimeString(),
            'remaining_days' => $remainingDays,
        ];
    }

    /**
     * 套餐支付成功后生效。升级立即生效；续费从原到期时间顺延；旧 Token 包保留到自己的到期日。
     */
    public function activateFromOrder(PaymentOrder $order): ?UserSubscription
    {
        if ($order->order_type !== 'plan') {
            return null;
        }

        $plan = $order->plan_id ? Plan::query()->find($order->plan_id) : null;
        $days = max(1, (int) ($order->subscription_days ?: $plan?->duration_days ?: 30));
        $changeType = $order->change_type ?: 'new';

        return DB::transaction(function () use ($order, $plan, $days, $changeType) {
            $latest = $this->currentForUpdate($order->user_id);

            if (! $latest && $changeType === 'renew') {
                $changeType = 'new';
            }

            if ($changeType === 'upgrade' && $latest) {
                $latest->forceFill([
                    'status' => 'superseded',
                    'superseded_at' => now(),
                ])->save();
            }

            $legacyPlanOrder = (int) $order->token_quota === 0 && (int) $order->quota > 0;
            $tokenQuota = $legacyPlanOrder
                ? (int) $order->quota
                : (int) ($order->token_quota ?: $plan?->token_quota ?: 0);
            $bonusQuota = $legacyPlanOrder ? 0 : (int) $order->quota;

            // 续费不新建订阅，直接在原订阅上顺延，新 Token 包从原到期日开始。
            if ($changeType === 'renew' && $latest) {
                $start = $latest->expires_at->copy();
                $expires = $start->copy()->addDays($days);

                $latest->forceFill([
                    'expires_at' => $expires,
                    'token_quota' => (int) $latest->token_quota + $tokenQuota,
                ])->save();

                if ($bonusQuota > 0) {
                    User::query()->whereKey($latest->user_id)->increment('quota', $bonusQuota);
                }

                $this->tokenGrants->grant(
                    User::query()->findOrFail($latest->user_id),
                    $tokenQuota,
                    $start,
                    $expires,
                    $latest->id,
                    'renew',
                    $order->id
                );

                return $latest->fresh();
            }

            $start = now();
            $expires = $start->copy()->addDays($days);

            $subscription = UserSubscription::query()->create([
                'user_id' => $order->user_id,
                'plan_id' => $order->plan_id,
                'plan_name' => $order->plan_name ?: ($plan?->name ?: '套餐'),
                'status' => 'active',
                'price_cny' => (float) ($plan?->price_cny ?? $order->amount),
                'quota' => $bonusQuota,
                'token_quota' => $tokenQuota,
                'token_used' => 0,
                'starts_at' => $start,
                'expires_at' => $expires,
                'payment_order_id' => $order->id,
                'previous_subscription_id' => $changeType === 'upgrade' ? $latest?->id : null,
            ]);

            $user = User::query()->findOrFail($order->user_id);

            if ($bonusQuota > 0) {
                User::query()->whereKey($user->id)->increment('quota', $bonusQuota);
            }

            $this->tokenGrants->grant(
                $user,
                $tokenQuota,
                $start,
                $expires,
                $subscription->id,
                $changeType === 'upgrade' ? 'upgrade' : 'plan',
                $order->id
            );

            return $subscription;
        });
    }

    /**
     * 管理员直接发放套餐。高于当前套餐时立即升级，同级顺延，低于当前套餐时拒绝。
     */
    public function grant(User $user, Plan $plan, int $days, ?int $tokenQuota = null): UserSubscription
    {
        $days = max(1, min(3650, $days));
        $tokenQuota = max(0, (int) ($tokenQuota ?? $plan->token_quota));

        return DB::transaction(function () use ($user, $plan, $days, $tokenQuota) {
            $latest = $this->currentForUpdate($user->id);
            $changeType = 'new';

            if ($latest) {
                $currentPlan = $latest->plan;
                $currentPrice = (float) ($currentPlan?->price_cny ?? $latest->price_cny);

                if ((int) $latest->plan_id === (int) $plan->id) {
                    $changeType = 'renew';
                } elseif ($this->isHigherPlan($plan, $currentPlan, $currentPrice)) {
                    $changeType = 'upgrade';
                } else {
                    throw new \InvalidArgumentException('不能向有更高套餐的用户发放低档套餐，请等到当前套餐到期后再发放');
                }
            }

            if ($changeType === 'upgrade' && $latest) {
                $latest->forceFill([
                    'status' => 'superseded',
                    'superseded_at' => now(),
                ])->save();
            }

            if ($changeType === 'renew' && $latest) {
                $start = $latest->expires_at->copy();
                $expires = $start->copy()->addDays($days);

                $latest->forceFill([
                    'expires_at' => $expires,
                    'token_quota' => (int) $latest->token_quota + $tokenQuota,
                ])->save();

                if ((int) $plan->quota > 0) {
                    User::query()->whereKey($user->id)->increment('quota', (int) $plan->quota);
                }

                $this->tokenGrants->grant(
                    $user,
                    $tokenQuota,
                    $start,
                    $expires,
                    $latest->id,
                    'admin',
                    null
                );

                return $latest->fresh();
            }

            $start = now();
            $expires = $start->copy()->addDays($days);

            $subscription = UserSubscription::query()->create([
                'user_id' => $user->id,
                'plan_id' => $plan->id,
                'plan_name' => $plan->name,
                'status' => 'active',
                'price_cny' => 0,
                'quota' => (int) $plan->quota,
                'token_quota' => $tokenQuota,
                'token_used' => 0,
                'starts_at' => $start,
                'expires_at' => $expires,
                'payment_order_id' => null,
                'previous_subscription_id' => $changeType === 'upgrade' ? $latest?->id : null,
            ]);

            if ((int) $plan->quota > 0) {
                User::query()->whereKey($user->id)->increment('quota', (int) $plan->quota);
            }

            $this->tokenGrants->grant(
                $user,
                $tokenQuota,
                $start,
                $expires,
                $subscription->id,
                $changeType === 'upgrade' ? 'upgrade' : 'admin',
                null
            );

            return $subscription;
        });
    }

    private function currentForUpdate(int $userId): ?UserSubscription
    {
        return UserSubscription::query()
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->where('expires_at', '>', now())
            ->orderByDesc('expires_at')
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();
    }

    private function isHigherPlan(Plan $new, ?Plan $current, float $currentPrice): bool
    {
        if (! $current) {
            return true;
        }

        $newSort = (int) $new->sort;
        $oldSort = (int) $current->sort;

        if ($newSort !== $oldSort) {
            return $newSort > $oldSort;
        }

        return (float) $new->price_cny > $currentPrice;
    }
}
