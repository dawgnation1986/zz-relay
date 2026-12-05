<?php

namespace App\Services;

use App\Models\PointTransaction;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class PointsService
{
    public function __construct(private readonly WalletService $wallet)
    {
    }

    public function grant(
        User $user,
        int $amount,
        string $type = 'admin',
        ?string $remark = null,
        ?int $operatorId = null,
        ?string $idempotencyKey = null,
        string $source = 'admin',
        ?int $sourceId = null,
        array $metadata = []
    ): ?PointTransaction {
        $amount = (int) $amount;
        if ($amount === 0) {
            throw new \InvalidArgumentException('额度数量不能为 0');
        }

        return DB::transaction(function () use ($user, $amount, $type, $remark, $operatorId, $idempotencyKey, $source, $sourceId, $metadata) {
            $fresh = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            if ($idempotencyKey) {
                $existing = PointTransaction::query()->where('idempotency_key', $idempotencyKey)->first();
                if ($existing) {
                    if ((int) $existing->user_id !== (int) $fresh->id) {
                        throw new \RuntimeException('幂等键已被其他用户占用');
                    }

                    return $existing;
                }
            }

            $before = (int) $fresh->points;
            $after = $before + $amount;

            if ($after < 0) {
                throw new \InvalidArgumentException('额度余额不足');
            }

            $fresh->forceFill(['points' => $after])->save();

            try {
                return PointTransaction::query()->create([
                    'user_id' => $fresh->id,
                    'type' => $type,
                    'source' => $source,
                    'source_id' => $sourceId,
                    'amount' => $amount,
                    'balance_before' => $before,
                    'balance_after' => $after,
                    'remark' => $remark,
                    'operator_id' => $operatorId,
                    'idempotency_key' => $idempotencyKey,
                    'metadata' => $metadata ?: null,
                ]);
            } catch (QueryException $e) {
                if ($idempotencyKey) {
                    $existing = PointTransaction::query()->where('idempotency_key', $idempotencyKey)->first();
                    if ($existing) {
                        return $existing;
                    }
                }

                throw $e;
            }
        });
    }

    public function spend(
        User $user,
        int $amount,
        ?string $remark = null,
        ?string $idempotencyKey = null,
        ?int $sourceId = null
    ): ?PointTransaction {
        $amount = max(0, (int) $amount);
        if ($amount === 0) {
            return null;
        }

        return DB::transaction(function () use ($user, $amount, $remark, $idempotencyKey, $sourceId) {
            $fresh = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            if ($idempotencyKey) {
                $existing = PointTransaction::query()->where('idempotency_key', $idempotencyKey)->first();
                if ($existing) {
                    return $existing;
                }
            }

            $before = (int) $fresh->points;
            $after = $before - $amount;

            if ($after < 0) {
                throw new \InvalidArgumentException('额度余额不足');
            }

            $fresh->forceFill(['points' => $after])->save();

            return PointTransaction::query()->create([
                'user_id' => $fresh->id,
                'type' => 'consume',
                'source' => 'api',
                'source_id' => $sourceId,
                'amount' => -1 * $amount,
                'balance_before' => $before,
                'balance_after' => $after,
                'remark' => $remark ?: 'API 调用扣费',
                'idempotency_key' => $idempotencyKey,
            ]);
        });
    }

    public function convertFromBalance(User $user, float $amount, string $currency = 'CNY'): array
    {
        $currency = strtoupper($currency) === 'USD' ? 'USD' : 'CNY';
        $amount = round($amount, 2);
        if ($amount < 1) {
            throw new \InvalidArgumentException('最低转入 1 元');
        }

        $rate = $currency === 'USD'
            ? max(1, (int) Setting::quotaPerUsd())
            : max(1, (int) Setting::get('payment_quota_per_cny', 70000));
        $points = (int) round($amount * $rate);

        return DB::transaction(function () use ($user, $amount, $currency, $points, $rate) {
            $fresh = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            if ((int) $fresh->quota < $points) {
                throw new \InvalidArgumentException('账户余额不足');
            }

            $beforePoints = (int) $fresh->points;
            $fresh->forceFill(['points' => $beforePoints + $points])->save();
            $tx = PointTransaction::query()->create([
                'user_id' => $fresh->id,
                'type' => 'convert',
                'source' => 'wallet_convert',
                'source_id' => null,
                'amount' => $points,
                'balance_before' => $beforePoints,
                'balance_after' => $beforePoints + $points,
                'remark' => number_format($amount, 2, '.', '').' '.$currency.' 账户余额转入额度',
                'metadata' => ['input_amount' => $amount, 'input_currency' => $currency, 'rate' => $rate],
            ]);

            $walletTx = $this->wallet->debit(
                $fresh,
                $points,
                'convert',
                'points_convert',
                $tx->id,
                number_format($amount, 2, '.', '').' '.$currency.' 转入额度',
                null,
                'points_convert:'.$tx->id,
                ['point_transaction_id' => $tx->id, 'input_amount' => $amount, 'input_currency' => $currency],
                $currency
            );

            $fresh->refresh();

            return [
                'points' => $points,
                'quota' => (int) $fresh->quota,
                'point_balance' => (int) $fresh->points,
                'transaction' => $tx,
                'wallet_transaction' => $walletTx,
            ];
        });
    }
}
