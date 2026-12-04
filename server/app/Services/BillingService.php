<?php

namespace App\Services;

use App\Models\ModelPrice;
use App\Models\RelayLog;
use App\Models\Setting;
use App\Models\Token;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class BillingService
{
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

        if ((int) $user->quota <= 0) {
            return '账户额度不足，请先充值或兑换兑换码';
        }

        if (! $token->unlimited && $token->quota_limit !== null && (int) $token->used_quota >= (int) $token->quota_limit) {
            return '该 API Key 的额度已用完';
        }

        return null;
    }

    public function charge(User $user, Token $token, int $cost): void
    {
        DB::transaction(function () use ($user, $token, $cost) {
            User::query()->whereKey($user->id)->update([
                'quota' => DB::raw('quota - '.(int) $cost),
                'used_quota' => DB::raw('used_quota + '.(int) $cost),
            ]);

            Token::query()->whereKey($token->id)->update([
                'used_quota' => DB::raw('used_quota + '.(int) $cost),
            ]);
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
}
