<?php

namespace App\Services;

use App\Models\PointTransaction;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class PointsService
{
    public function grant(User $user, int $amount, string $type = 'admin', ?string $remark = null, ?int $operatorId = null): PointTransaction
    {
        $amount = (int) $amount;
        if ($amount === 0) {
            throw new \InvalidArgumentException('奇点数量不能为 0');
        }

        return DB::transaction(function () use ($user, $amount, $type, $remark, $operatorId) {
            $fresh = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $before = (int) $fresh->points;
            $after = $before + $amount;

            if ($after < 0) {
                throw new \InvalidArgumentException('奇点余额不足');
            }

            $fresh->forceFill(['points' => $after])->save();

            return PointTransaction::query()->create([
                'user_id' => $fresh->id,
                'type' => $type,
                'amount' => $amount,
                'balance_after' => $after,
                'remark' => $remark,
                'operator_id' => $operatorId,
            ]);
        });
    }

    public function convertFromBalance(User $user, float $amount, string $currency = 'CNY'): array
    {
        $currency = strtoupper($currency) === 'USD' ? 'USD' : 'CNY';
        $amount = round($amount, 2);
        if ($amount < 1) {
            throw new \InvalidArgumentException('最低兑换 1 元');
        }

        $rate = $currency === 'USD'
            ? max(1, (int) Setting::quotaPerUsd())
            : max(1, (int) Setting::get('payment_quota_per_cny', 70000));
        $points = (int) round($amount * $rate);

        return DB::transaction(function () use ($user, $amount, $currency, $points) {
            $fresh = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            if ((int) $fresh->quota < $points) {
                throw new \InvalidArgumentException('账户余额不足');
            }

            $fresh->forceFill([
                'quota' => (int) $fresh->quota - $points,
                'points' => (int) $fresh->points + $points,
            ])->save();

            $tx = PointTransaction::query()->create([
                'user_id' => $fresh->id,
                'type' => 'convert',
                'amount' => $points,
                'balance_after' => (int) $fresh->points,
                'remark' => number_format($amount, 2, '.', '').' '.$currency.' 余额兑换奇点',
            ]);

            return [
                'points' => $points,
                'quota' => (int) $fresh->quota,
                'point_balance' => (int) $fresh->points,
                'transaction' => $tx,
            ];
        });
    }
}
