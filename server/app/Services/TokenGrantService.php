<?php

namespace App\Services;

use App\Models\TokenGrant;
use App\Models\User;
use Carbon\CarbonInterface;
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
            'priority' => $user->billing_priority === 'points' ? 'points' : 'balance',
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
        ?int $sourceId = null
    ): ?TokenGrant {
        $amount = max(0, $amount);

        if ($amount === 0) {
            return null;
        }

        return TokenGrant::query()->create([
            'user_id' => $user->id,
            'subscription_id' => $subscriptionId,
            'source' => $source,
            'source_id' => $sourceId,
            'amount' => $amount,
            'remaining' => $amount,
            'starts_at' => $startsAt,
            'expires_at' => $expiresAt,
        ]);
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
