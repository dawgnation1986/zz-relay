<?php

namespace App\Services;

use App\Models\TokenGrant;
use App\Models\User;
use App\Models\UserSubscription;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class TokenGrantService
{
    public function available(User $user): int
    {
        return (int) TokenGrant::query()
            ->where('user_id', $user->id)
            ->where('remaining', '>', 0)
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->sum('remaining');
    }

    public function summary(User $user): array
    {
        $grants = TokenGrant::query()
            ->where('user_id', $user->id)
            ->where('remaining', '>', 0)
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->orderByRaw('expires_at IS NULL')
            ->orderBy('expires_at')
            ->orderBy('id')
            ->get();

        return [
            'balance' => (int) $grants->sum('remaining'),
            'used' => (int) $user->token_used,
            'priority' => $user->primaryBillingSource() === 'points' ? 'points' : 'balance',
            'billing_order' => $user->billingOrder(),
            'next_expires_at' => $grants->first()?->expires_at?->toDateTimeString(),
            'grant_count' => $grants->count(),
        ];
    }

    public function grant(
        User $user,
        int $amount,
        ?CarbonInterface $startsAt,
        ?CarbonInterface $expiresAt,
        ?int $subscriptionId = null,
        string $source = 'plan',
        ?int $sourceId = null,
        ?string $idempotencyKey = null
    ): ?TokenGrant {
        $amount = max(0, $amount);

        if ($amount === 0) {
            return null;
        }

        if ($idempotencyKey) {
            $existing = TokenGrant::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existing) {
                if ((int) $existing->user_id !== (int) $user->id) {
                    throw new \RuntimeException('幂等键已被其他用户占用');
                }

                return $existing;
            }
        }

        try {
            return TokenGrant::query()->create([
                'user_id' => $user->id,
                'subscription_id' => $subscriptionId,
                'source' => $source,
                'source_id' => $sourceId,
                'idempotency_key' => $idempotencyKey,
                'amount' => $amount,
                'remaining' => $amount,
                'starts_at' => $startsAt,
                'expires_at' => $expiresAt,
            ]);
        } catch (QueryException $e) {
            if ($idempotencyKey) {
                $existing = TokenGrant::query()->where('idempotency_key', $idempotencyKey)->first();
                if ($existing) {
                    return $existing;
                }
            }

            throw $e;
        }
    }

    /**
     * 单笔订阅下尚未过期的剩余套餐余额，包含后续周期。升级抵扣用它计算剩余价值。
     */
    public function remainingForSubscription(UserSubscription $subscription): int
    {
        return (int) TokenGrant::query()
            ->where('subscription_id', $subscription->id)
            ->where('remaining', '>', 0)
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->sum('remaining');
    }

    /**
     * 当前已经生效、可立即使用的订阅余额。
     */
    public function availableForSubscription(UserSubscription $subscription): int
    {
        return (int) TokenGrant::query()
            ->where('subscription_id', $subscription->id)
            ->where('remaining', '>', 0)
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->sum('remaining');
    }

    /**
     * 升级或取消时，旧套餐剩余发放作废。作废金额保留在发放台账里，便于对账。
     */
    public function forfeitSubscription(UserSubscription $subscription, string $reason): int
    {
        return DB::transaction(function () use ($subscription, $reason) {
            $grants = TokenGrant::query()
                ->where('subscription_id', $subscription->id)
                ->where('remaining', '>', 0)
                ->lockForUpdate()
                ->get();

            $total = 0;
            foreach ($grants as $grant) {
                $remaining = (int) $grant->remaining;
                $total += $remaining;
                $grant->forceFill([
                    'remaining' => 0,
                    'forfeited_amount' => (int) $grant->forfeited_amount + $remaining,
                    'forfeited_at' => now(),
                    'forfeit_reason' => mb_substr($reason, 0, 120),
                ])->save();
            }

            return $total;
        });
    }

    /**
     * 用户侧套餐余额明细：本期、下一期与全部发放周期。
     */
    public function breakdown(User $user, ?int $subscriptionId = null): array
    {
        $query = TokenGrant::query()
            ->where('user_id', $user->id)
            ->where('amount', '>', 0)
            ->when($subscriptionId, fn ($query) => $query->where('subscription_id', $subscriptionId))
            ->orderBy('starts_at')
            ->orderBy('id');

        $grants = $query->get();
        $now = now();

        $periods = $grants->map(function (TokenGrant $grant) use ($now) {
            $status = 'active';
            if ($grant->forfeited_at) {
                $status = 'forfeited';
            } elseif ($grant->expires_at && $grant->expires_at->isPast()) {
                $status = 'expired';
            } elseif ($grant->starts_at && $grant->starts_at->isFuture()) {
                $status = 'queued';
            }

            return [
                'id' => $grant->id,
                'subscription_id' => $grant->subscription_id,
                'amount' => (int) $grant->amount,
                'used' => max(0, (int) $grant->amount - (int) $grant->remaining - (int) $grant->forfeited_amount),
                'remaining' => (int) $grant->remaining,
                'forfeited_amount' => (int) $grant->forfeited_amount,
                'starts_at' => $grant->starts_at?->toDateTimeString(),
                'expires_at' => $grant->expires_at?->toDateTimeString(),
                'status' => $status,
                'forfeit_reason' => $grant->forfeit_reason,
            ];
        })->values()->all();

        $current = collect($periods)->first(fn ($item) => $item['status'] === 'active' && $item['remaining'] > 0);
        $next = collect($periods)->first(fn ($item) => $item['status'] === 'queued' && $item['remaining'] > 0);

        return [
            'available' => (int) collect($periods)->where('status', 'active')->sum('remaining'),
            'issued' => (int) collect($periods)->sum('amount'),
            'used' => (int) collect($periods)->sum('used'),
            'remaining' => (int) collect($periods)->whereIn('status', ['active', 'queued'])->sum('remaining'),
            'current' => $current,
            'next' => $next,
            'periods' => $periods,
        ];
    }

    /**
     * 按订阅周期补建缺失的套餐余额发放记录。
     *
     * 历史订单可能只生成了订阅、没有生成首期 grant，或者续费时从错误的
     * 到期日往后推。这里以订阅自身的起止时间为准逐周期对账，已存在的
     * 周期不重复发放，也不会把已经消耗过的 grant 重新补满。
     *
     * @return array{created:int,amount:int}
     */
    public function reconcile(UserSubscription $subscription): array
    {
        if ($subscription->status !== 'active' || ! $subscription->expires_at || $subscription->expires_at->isPast()) {
            return ['created' => 0, 'amount' => 0];
        }

        $totalQuota = (int) $subscription->token_quota;
        if ($totalQuota <= 0) {
            return ['created' => 0, 'amount' => 0];
        }

        $startsAt = $subscription->starts_at ?: $subscription->created_at ?: now();
        if ($startsAt->isAfter($subscription->expires_at)) {
            return ['created' => 0, 'amount' => 0];
        }

        $plan = $subscription->plan;
        $periodDays = max(1, (int) ($plan?->duration_days ?: 30));
        $totalDays = max(1, (int) $startsAt->diffInDays($subscription->expires_at));
        $periods = max(1, (int) round($totalDays / $periodDays));

        $defaultAmount = (int) ($plan?->token_quota ?: 0);
        $periodAmount = $defaultAmount > 0 && $defaultAmount * $periods <= $totalQuota
            ? $defaultAmount
            : intdiv($totalQuota, $periods);
        $periodAmount = max(0, $periodAmount);

        if ($periodAmount <= 0) {
            return ['created' => 0, 'amount' => 0];
        }

        $created = 0;
        $amount = 0;
        $cursor = $startsAt->copy();

        while ($cursor->lessThan($subscription->expires_at)) {
            $periodEnd = $cursor->copy()->addDays($periodDays);
            if ($periodEnd->greaterThan($subscription->expires_at)) {
                $periodEnd = $subscription->expires_at->copy();
            }

            $exists = $subscription->tokenGrants()
                ->whereBetween('starts_at', [
                    $cursor->copy()->subSecond(),
                    $cursor->copy()->addSecond(),
                ])
                ->exists();

            if (! $exists) {
                $grant = $this->grant(
                    User::query()->findOrFail($subscription->user_id),
                    $periodAmount,
                    $cursor->copy(),
                    $periodEnd->copy(),
                    $subscription->id,
                    'reconcile',
                    $subscription->payment_order_id,
                    'reconcile:sub:'.$subscription->id.':start:'.$cursor->getTimestamp()
                );

                if ($grant) {
                    $created++;
                    $amount += $periodAmount;
                }
            }

            $cursor = $periodEnd;
        }

        return ['created' => $created, 'amount' => $amount];
    }

    /**
     * @return array{created:int,amount:int,subscriptions:int}
     */
    public function reconcileAll(?int $userId = null): array
    {
        $query = UserSubscription::query()
            ->with('plan')
            ->where('status', 'active')
            ->where('expires_at', '>', now())
            ->where('token_quota', '>', 0)
            ->orderBy('id');

        if ($userId) {
            $query->where('user_id', $userId);
        }

        $created = 0;
        $amount = 0;
        $count = 0;

        foreach ($query->get() as $subscription) {
            $result = DB::transaction(fn () => $this->reconcile($subscription));
            $created += $result['created'];
            $amount += $result['amount'];
            $count++;
        }

        return ['created' => $created, 'amount' => $amount, 'subscriptions' => $count];
    }

    /**
     * 按到期时间从早到晚消耗 Token 包，返回实际消耗量和各订阅的消耗明细。
     *
     * @return array{used: int, by_subscription: array<int, int>}
     */
    public function consume(User $user, int $tokens): array
    {
        $tokens = max(0, $tokens);
        if ($tokens === 0) {
            return ['used' => 0, 'by_subscription' => []];
        }

        return DB::transaction(function () use ($user, $tokens) {
            $grants = TokenGrant::query()
                ->where('user_id', $user->id)
                ->where('remaining', '>', 0)
                ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->orderByRaw('expires_at IS NULL')
                ->orderBy('expires_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $left = $tokens;
            $used = 0;
            $bySubscription = [];

            foreach ($grants as $grant) {
                if ($left <= 0) {
                    break;
                }

                $take = min($left, (int) $grant->remaining);
                if ($take <= 0) {
                    continue;
                }

                $grant->forceFill(['remaining' => (int) $grant->remaining - $take])->save();
                $left -= $take;
                $used += $take;

                if ($grant->subscription_id) {
                    $bySubscription[(int) $grant->subscription_id] = ($bySubscription[(int) $grant->subscription_id] ?? 0) + $take;
                }
            }

            return ['used' => $used, 'by_subscription' => $bySubscription];
        });
    }

    public function expire(?User $user = null): int
    {
        $query = TokenGrant::query()
            ->where('remaining', '>', 0)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now());

        if ($user) {
            $query->where('user_id', $user->id);
        }

        return $query->update(['remaining' => 0]);
    }
}
