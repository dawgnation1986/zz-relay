<?php

namespace App\Services;

use App\Models\ModelPrice;
use App\Models\RelayLog;
use App\Models\Setting;
use App\Models\Token;
use App\Models\User;
use App\Models\UserSubscription;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class BillingService
{
    public function __construct(
        private readonly TokenGrantService $tokenGrants,
        private readonly WalletService $wallet,
        private readonly PointsService $points
    ) {
    }

    public function calculate(ModelPrice $price, int $promptTokens, int $completionTokens): int
    {
        if ((int) $price->fixed_quota > 0) {
            return (int) $price->fixed_quota;
        }

        $cost = $promptTokens * (float) $price->prompt_ratio
            + $completionTokens * (float) $price->completion_ratio;

        return max(0, (int) round($cost));
    }

    public function preflightError(Token $token): ?string
    {
        $user = $token->user;

        if (! $user) {
            return '账号不存在';
        }

        $planBalance = $this->tokenGrants->available($user);
        if ((int) $user->quota <= 0 && $planBalance <= 0 && (int) $user->points <= 0) {
            return '账户余额、套餐余额和额度均已用完，请先充值、转入或购买套餐';
        }

        if (! $token->unlimited && $token->quota_limit !== null && (int) $token->used_quota >= (int) $token->quota_limit) {
            return '该 API Key 的额度已用完';
        }

        return null;
    }

    /**
     * 按用户自定义的三项顺序扣费。顺序由用户在套餐页拖动排列，
     * 例如 套餐余额 → 额度 → 账户余额；前一项不足才扣下一项。
     * 1 额度 = 1 内部计量单位。
     *
     * @return array{
     *   quota_cost: int, quota_charged: int, quota_remaining: int,
     *   token_used: int, token_remaining: int, points_charged: int, points_remaining: int,
     *   billing_source: string, billing_priority: string, billing_order: array<int, string>
     * }
     */
    public function charge(User $user, Token $token, int $cost, int $totalTokens = 0, ?string $idempotencyKey = null): array
    {
        $cost = max(0, $cost);

        return DB::transaction(function () use ($user, $token, $cost, $idempotencyKey) {
            $fresh = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $order = $fresh->billingOrder();
            $availableQuota = max(0, (int) $fresh->quota);
            $availablePlan = $this->tokenGrants->available($fresh);
            $availablePoints = max(0, (int) $fresh->points);

            $remaining = $cost;
            $quotaCharged = 0;
            $planUsed = 0;
            $pointsCharged = 0;

            foreach ($order as $source) {
                if ($remaining <= 0) {
                    break;
                }

                if ($source === 'points') {
                    $take = min($availablePoints, $remaining);
                    $pointsCharged += $take;
                    $remaining -= $take;
                } elseif ($source === 'plan') {
                    $take = min($availablePlan, $remaining);
                    $planUsed += $take;
                    $remaining -= $take;
                } else {
                    $take = min($availableQuota, $remaining);
                    $quotaCharged += $take;
                    $remaining -= $take;
                }
            }

            $consumed = $planUsed > 0
                ? $this->tokenGrants->consume($fresh, $planUsed)
                : ['used' => 0, 'by_subscription' => []];
            $actualPlanUsed = (int) $consumed['used'];

            // 并发下套餐余额可能少扣；按用户顺序继续补扣套餐之后的来源。
            if ($actualPlanUsed < $planUsed) {
                $short = $planUsed - $actualPlanUsed;
                $planUsed = $actualPlanUsed;
                $planIndex = array_search('plan', $order, true);
                $afterPlan = $planIndex === false ? [] : array_slice($order, $planIndex + 1);
                $fallback = array_merge($afterPlan, $planIndex === false ? [] : array_slice($order, 0, $planIndex));

                foreach ($fallback as $source) {
                    if ($short <= 0) {
                        break;
                    }
                    if ($source === 'balance') {
                        $add = min($short, max(0, $availableQuota - $quotaCharged));
                        $quotaCharged += $add;
                        $short -= $add;
                    } elseif ($source === 'points') {
                        $add = min($short, max(0, $availablePoints - $pointsCharged));
                        $pointsCharged += $add;
                        $short -= $add;
                    }
                }
            }

            $quotaCharged = min($quotaCharged, $availableQuota);
            $pointsCharged = min($pointsCharged, $availablePoints);
            $idempotencyKey = $idempotencyKey ?: 'consume:'.Str::uuid();

            if ($quotaCharged > 0) {
                $this->wallet->debit(
                    $fresh,
                    $quotaCharged,
                    'consume',
                    'api',
                    $token->id,
                    'API 调用扣费',
                    null,
                    $idempotencyKey.':balance',
                    ['token_id' => $token->id, 'quota_cost' => $cost]
                );
            }

            if ($pointsCharged > 0) {
                $this->points->spend(
                    $fresh,
                    $pointsCharged,
                    'API 调用扣费',
                    $idempotencyKey.':points',
                    $token->id
                );
            }

            User::query()->whereKey($fresh->id)->update([
                'used_quota' => DB::raw('used_quota + '.(int) $cost),
                'points_used' => DB::raw('points_used + '.(int) $pointsCharged),
                'token_used' => DB::raw('token_used + '.(int) $planUsed),
            ]);

            Token::query()->whereKey($token->id)->update([
                'used_quota' => DB::raw('used_quota + '.(int) $cost),
            ]);

            foreach ($consumed['by_subscription'] as $subscriptionId => $units) {
                UserSubscription::query()
                    ->whereKey($subscriptionId)
                    ->update(['token_used' => DB::raw('token_used + '.(int) $units)]);
            }

            $fresh->refresh();

            $sources = [];
            if ($planUsed > 0) {
                $sources[] = 'plan_balance';
            }
            if ($quotaCharged > 0) {
                $sources[] = 'balance';
            }
            if ($pointsCharged > 0) {
                $sources[] = 'points';
            }
            $source = count($sources) === 0 ? 'none' : (count($sources) === 1 ? $sources[0] : 'mixed');

            return [
                'quota_cost' => $cost,
                'quota_charged' => $quotaCharged,
                'quota_remaining' => (int) $fresh->quota,
                'token_used' => $planUsed,
                'token_remaining' => $this->tokenGrants->available($fresh),
                'points_charged' => $pointsCharged,
                'points_remaining' => (int) $fresh->points,
                'billing_source' => $source,
                'billing_priority' => $order[0] === 'points' ? 'points' : 'balance',
                'billing_order' => $order,
            ];
        });
    }

    public function log(array $data): ?RelayLog
    {
        try {
            return RelayLog::query()->create(array_merge([
                'created_at' => now(),
            ], $data));
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    public function amount(int $quota): float
    {
        return round($quota / max(1, Setting::quotaPerUsd()), 6);
    }

    public function availableTokens(?User $user): int
    {
        return $user ? $this->tokenGrants->available($user) : 0;
    }
}
