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
    public function __construct(
        private readonly TokenGrantService $tokenGrants,
        private readonly WalletService $wallet
    ) {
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
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where('expires_at', '>', now())
            ->orderByDesc('expires_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * 尚未到生效时间的套餐。付费续费、后台发放都必须基于它继续顺延，
     * 不能把它当成“当前套餐”，否则会出现套餐显示已生效但余额为 0。
     */
    public function queued(User $user): Collection
    {
        return UserSubscription::query()
            ->with('plan')
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->whereNotNull('starts_at')
            ->where('starts_at', '>', now())
            ->where('expires_at', '>', now())
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get();
    }

    public function summary(User $user): array
    {
        $subscription = $this->current($user);
        $queued = $this->queued($user);
        $queuedPlans = $this->queuedPayload($queued);
        $reminderDays = max(1, (int) Setting::get('subscription_reminder_days', 7));
        $tokenSummary = $this->tokenGrants->summary($user);
        $planBalance = $this->tokenGrants->breakdown($user);
        if ($subscription) {
            $planBalance['current'] = collect($planBalance['periods'])->first(
                fn ($item) => (int) $item['subscription_id'] === (int) $subscription->id && $item['status'] === 'active'
            ) ?: $planBalance['current'];
        }
        if ($queued->isNotEmpty()) {
            $planBalance['next'] = collect($planBalance['periods'])->first(
                fn ($item) => (int) $item['subscription_id'] === (int) $queued->first()->id && $item['status'] === 'queued'
            ) ?: $planBalance['next'];
        }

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
                'billing_order' => $tokenSummary['billing_order'],
                'next_token_expires_at' => $tokenSummary['next_expires_at'],
                'queued_plans' => $queuedPlans,
                'next_plan' => $queuedPlans[0] ?? null,
                'plan_balance' => $planBalance,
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
            'billing_order' => $tokenSummary['billing_order'],
            'next_token_expires_at' => $tokenSummary['next_expires_at'],
            'queued_plans' => $queuedPlans,
            'next_plan' => $queuedPlans[0] ?? null,
            'plan_balance' => $planBalance,
            'card_theme' => $plan?->card_theme ?: 'white',
            'card_effect' => $plan?->card_effect ?: 'none',
        ];
    }

    private function queuedPayload(Collection $queued): array
    {
        return $queued->map(function (UserSubscription $subscription) {
            $days = $subscription->starts_at && $subscription->expires_at
                ? max(0, (int) $subscription->starts_at->diffInDays($subscription->expires_at))
                : 0;

            return [
                'id' => $subscription->id,
                'plan_id' => (int) $subscription->plan_id,
                'plan_name' => $subscription->plan_name,
                'starts_at' => $subscription->starts_at?->toDateTimeString(),
                'expires_at' => $subscription->expires_at?->toDateTimeString(),
                'days' => $days,
                'token_quota' => (int) $subscription->token_quota,
                'card_theme' => $subscription->plan?->card_theme ?: 'white',
                'card_effect' => $subscription->plan?->card_effect ?: 'none',
            ];
        })->values()->all();
    }

    /**
     * 套餐变更预览：升级立即生效并按剩余价值抵扣；降级到期后生效；续费从到期日顺延。
     */
    public function previewChange(User $user, Plan $plan): array
    {
        $current = $this->current($user);
        $queued = $this->queued($user);
        $price = round((float) $plan->price_cny, 2);

        // 已有待生效套餐时，只允许对同一套餐继续顺延，避免把不同套餐
        // 混在一条订阅时间线上，造成到期日与发放记录对不上。
        $queuedSame = $queued->firstWhere('plan_id', (int) $plan->id);
        if ($queuedSame) {
            return [
                'type' => 'renew',
                'allowed' => true,
                'queued' => true,
                'current_plan_name' => $current?->plan_name,
                'credit_cny' => 0,
                'payable_cny' => $price,
                'effective_at' => $queuedSame->expires_at?->toDateTimeString(),
                'remaining_days' => $queuedSame->daysLeft(),
                'message' => '该套餐待生效，本次续费将顺延到 '.$queuedSame->expires_at?->toDateTimeString().' 生效',
            ];
        }

        if ($queued->isNotEmpty()) {
            $next = $queued->first();
            return [
                'type' => 'blocked',
                'allowed' => false,
                'queued' => true,
                'current_plan_name' => $current?->plan_name,
                'credit_cny' => 0,
                'payable_cny' => 0,
                'effective_at' => $next->starts_at?->toDateTimeString(),
                'remaining_days' => $next->daysLeft(),
                'message' => '已有待生效套餐 '.$next->plan_name.'，请等待生效或联系管理员取消后再变更',
            ];
        }

        if (! $current) {
            return [
                'type' => 'new',
                'allowed' => true,
                'queued' => false,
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
                'queued' => false,
                'current_plan_name' => $current->plan_name,
                'credit_cny' => 0,
                'payable_cny' => $price,
                'effective_at' => $current->expires_at?->toDateTimeString(),
                'remaining_days' => $remainingDays,
                'message' => '续费从当前到期日顺延',
            ];
        }

        if ($this->isHigherPlan($plan, $currentPlan, $currentPrice)) {
            $remainingValue = $this->upgradeCredit($current, $currentPrice);
            if ($remainingValue > $price + 0.01) {
                return [
                    'type' => 'blocked',
                    'allowed' => false,
                    'queued' => false,
                    'current_plan_name' => $current->plan_name,
                    'credit_cny' => $remainingValue,
                    'payable_cny' => 0,
                    'effective_at' => $current->expires_at?->toDateTimeString(),
                    'remaining_days' => $remainingDays,
                    'message' => '当前套餐剩余价值 '.number_format($remainingValue, 2).' 元，高于目标套餐 '.number_format($price, 2).' 元；立即升级会损失差额，请等到期后再变更',
                ];
            }

            return [
                'type' => 'upgrade',
                'allowed' => true,
                'queued' => false,
                'current_plan_name' => $current->plan_name,
                'credit_cny' => min($price, $remainingValue),
                'remaining_value_cny' => $remainingValue,
                'payable_cny' => max(0, round($price - $remainingValue, 2)),
                'effective_at' => now()->toDateTimeString(),
                'remaining_days' => $remainingDays,
                'message' => '升级立即生效，当前套餐剩余价值抵扣；旧套餐剩余套餐余额同时作废',
            ];
        }

        return [
            'type' => 'downgrade',
            'allowed' => false,
            'queued' => false,
            'current_plan_name' => $current->plan_name,
            'credit_cny' => 0,
            'payable_cny' => 0,
            'effective_at' => $current->expires_at?->toDateTimeString(),
            'remaining_days' => $remainingDays,
            'message' => '当前套餐到期后才能购买更低档套餐',
        ];
    }

    /**
     * 套餐支付成功后生效。升级立即生效；续费从原到期时间顺延；
     * 待生效套餐的续费必须继续顺延该套餐，不能误续当前套餐。
     */
    public function activateFromOrder(PaymentOrder $order): ?UserSubscription
    {
        if ($order->order_type !== 'plan') {
            return null;
        }

        $plan = $order->plan_id ? Plan::query()->find($order->plan_id) : null;
        $days = max(1, (int) ($order->subscription_days ?: $plan?->duration_days ?: 30));

        return DB::transaction(function () use ($order, $plan, $days) {
            $latest = $this->currentForUpdate($order->user_id);
            $queuedSame = $this->queuedForUpdate($order->user_id, (int) $order->plan_id);
            $queuedOther = $this->queuedForUpdate($order->user_id);
            if ($queuedOther && ! $queuedSame) {
                throw new \InvalidArgumentException('该用户已有其他待生效套餐，不能直接升级；请先处理待生效套餐');
            }

            $legacyPlanOrder = (int) $order->token_quota === 0 && (int) $order->quota > 0;
            $tokenQuota = $legacyPlanOrder
                ? (int) $order->quota
                : (int) ($order->token_quota ?: $plan?->token_quota ?: 0);
            $bonusQuota = $legacyPlanOrder ? 0 : (int) $order->quota;
            $user = User::query()->findOrFail($order->user_id);

            // 同一套餐已经在排队：本次付款继续顺延该队列，不能续到当前套餐上。
            if ($queuedSame) {
                return $this->extendSubscription($queuedSame, $days, $tokenQuota, $bonusQuota, 'renew', $order->id);
            }

            // 当前生效套餐就是同一套餐：从当前到期日顺延。
            if ($latest && (int) $latest->plan_id === (int) $order->plan_id) {
                return $this->extendSubscription($latest, $days, $tokenQuota, $bonusQuota, 'renew', $order->id);
            }

            // 有当前套餐但买了不同套餐：按价格/排序判断升级，降级必须等当前套餐到期。
            if ($latest) {
                $currentPlan = $latest->plan;
                $currentPrice = (float) ($currentPlan?->price_cny ?? $latest->price_cny);
                if (! $plan || ! $this->isHigherPlan($plan, $currentPlan, $currentPrice)) {
                    throw new \InvalidArgumentException('当前套餐未到期，不能购买更低档套餐');
                }

                if ((float) $order->credit_cny > (float) $order->amount + 0.01) {
                    throw new \InvalidArgumentException('升级抵扣金额高于订单套餐价格，请管理员核对后处理');
                }

                // 价格已经按剩余价值抵扣，旧套餐剩余发放必须同时作废，
                // 否则会出现“抵扣了旧套餐价值，旧余额还能继续用”的双份额度。
                $this->tokenGrants->forfeitSubscription($latest, 'upgrade:order:'.$order->id);

                $latest->forceFill([
                    'status' => 'superseded',
                    'superseded_at' => now(),
                ])->save();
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
                'previous_subscription_id' => $latest?->id,
            ]);

            if ($bonusQuota > 0) {
                $this->wallet->credit(
                    $user,
                    $bonusQuota,
                    'plan_bonus',
                    'plan_subscription',
                    $subscription->id,
                    ($order->plan_name ?: '套餐').' 赠送余额',
                    null,
                    'plan_bonus:sub:'.$subscription->id.':create',
                    ['order_id' => $order->id]
                );
            }

            $this->tokenGrants->grant(
                $user,
                $tokenQuota,
                $start,
                $expires,
                $subscription->id,
                $latest ? 'upgrade' : 'plan',
                $order->id,
                'plan:sub:'.$subscription->id.':create'
            );

            return $subscription;
        });
    }

    private function extendSubscription(
        UserSubscription $subscription,
        int $days,
        int $tokenQuota,
        int $bonusQuota,
        string $source,
        ?int $sourceId
    ): UserSubscription {
        $start = $subscription->expires_at && $subscription->expires_at->isFuture()
            ? $subscription->expires_at->copy()
            : now();
        $expires = $start->copy()->addDays($days);

        $subscription->forceFill([
            'expires_at' => $expires,
            'token_quota' => (int) $subscription->token_quota + $tokenQuota,
        ])->save();

        if ($bonusQuota > 0) {
            $this->wallet->credit(
                User::query()->findOrFail($subscription->user_id),
                $bonusQuota,
                'plan_bonus',
                'plan_subscription',
                $subscription->id,
                $subscription->plan_name.' 续费赠送余额',
                null,
                'plan_bonus:sub:'.$subscription->id.':expires:'.$expires->getTimestamp().':'.$source.':'.($sourceId ?: 0)
            );
        }

        $this->tokenGrants->grant(
            User::query()->findOrFail($subscription->user_id),
            $tokenQuota,
            $start,
            $expires,
            $subscription->id,
            $source,
            $sourceId,
            'plan:sub:'.$subscription->id.':expires:'.$expires->getTimestamp().':'.$source.':'.($sourceId ?: 0)
        );

        return $subscription->fresh();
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
            $queuedSame = $this->queuedForUpdate($user->id, (int) $plan->id);
            $queuedOther = $this->queuedForUpdate($user->id);
            $changeType = 'new';

            if ($queuedSame) {
                return $this->extendSubscription(
                    $queuedSame,
                    $days,
                    $tokenQuota,
                    (int) $plan->quota,
                    'admin',
                    null
                );
            }

            if ($queuedOther) {
                throw new \InvalidArgumentException('该用户已有待生效套餐 '.$queuedOther->plan_name.'，请先取消后再发放');
            }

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
                $this->tokenGrants->forfeitSubscription($latest, 'admin_upgrade');
                $latest->forceFill([
                    'status' => 'superseded',
                    'superseded_at' => now(),
                ])->save();
            }

            if ($changeType === 'renew' && $latest) {
                return $this->extendSubscription(
                    $latest,
                    $days,
                    $tokenQuota,
                    (int) $plan->quota,
                    'admin',
                    null
                );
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
                $this->wallet->credit(
                    $user,
                    (int) $plan->quota,
                    'plan_bonus',
                    'plan_subscription',
                    $subscription->id,
                    $plan->name.' 后台发放赠送余额',
                    null,
                    'plan_bonus:sub:'.$subscription->id.':admin:create'
                );
            }

            $this->tokenGrants->grant(
                $user,
                $tokenQuota,
                $start,
                $expires,
                $subscription->id,
                $changeType === 'upgrade' ? 'upgrade' : 'admin',
                null,
                'plan:sub:'.$subscription->id.':admin:create'
            );

            return $subscription;
        });
    }

    /**
     * 当前套餐剩余价值：优先按剩余套餐余额占月发放量的比例计算，
     * 这样多期续费、部分消耗都能正确折算；没有套餐余额时退回按时间折算。
     */
    private function upgradeCredit(UserSubscription $current, float $currentPrice): float
    {
        $plan = $current->plan;
        $monthlyTokens = (int) ($plan?->token_quota ?: 0);
        $remainingTokens = $this->tokenGrants->remainingForSubscription($current);

        if ($monthlyTokens > 0 && $remainingTokens > 0) {
            $periods = max(1, (int) round((int) $current->token_quota / $monthlyTokens));
            $totalValue = $currentPrice * $periods;
            $remainingValue = $currentPrice * ($remainingTokens / $monthlyTokens);

            return round(min($totalValue, $remainingValue), 2);
        }

        $starts = $current->starts_at?->getTimestamp() ?? now()->getTimestamp();
        $ends = $current->expires_at?->getTimestamp() ?? now()->getTimestamp();
        $total = max(1, $ends - $starts);
        $remaining = max(0, min($total, $ends - now()->getTimestamp()));

        return round($currentPrice * ($remaining / $total), 2);
    }

    private function currentForUpdate(int $userId): ?UserSubscription
    {
        return UserSubscription::query()
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where('expires_at', '>', now())
            ->orderByDesc('expires_at')
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();
    }

    private function queuedForUpdate(int $userId, ?int $planId = null): ?UserSubscription
    {
        return UserSubscription::query()
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->when($planId, fn ($query) => $query->where('plan_id', $planId))
            ->whereNotNull('starts_at')
            ->where('starts_at', '>', now())
            ->where('expires_at', '>', now())
            ->orderBy('starts_at')
            ->orderBy('id')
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
