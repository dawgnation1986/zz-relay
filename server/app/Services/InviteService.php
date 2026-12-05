<?php

namespace App\Services;

use App\Models\InviteReward;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class InviteService
{
    public static function uniqueCode(): string
    {
        do {
            $code = strtoupper(Str::random(8));
        } while (User::query()->where('invite_code', $code)->exists());

        return $code;
    }

    public static function ensureCode(User $user): string
    {
        if (! $user->invite_code) {
            $user->forceFill(['invite_code' => self::uniqueCode()])->save();
        }

        return (string) $user->invite_code;
    }

    public static function grant(User $invitee, ?User $inviter): void
    {
        if (! $inviter
            || $inviter->id === $invitee->id
            || (string) Setting::get('invite_reward_enabled', '0') !== '1') {
            return;
        }

        if (InviteReward::query()->where('invitee_id', $invitee->id)->exists()) {
            return;
        }

        $unit = self::rewardUnit();
        $inviterAmount = max(0, (float) Setting::get('invite_reward_inviter', 0));
        $inviteeAmount = max(0, (float) Setting::get('invite_reward_invitee', 0));
        $inviterQuota = self::rewardQuota($inviterAmount, $unit);
        $inviteeQuota = self::rewardQuota($inviteeAmount, $unit);

        if ($inviterQuota === 0 && $inviteeQuota === 0) {
            return;
        }

        DB::transaction(function () use ($invitee, $inviter, $inviterQuota, $inviteeQuota, $inviterAmount, $inviteeAmount, $unit) {
            $wallet = app(WalletService::class);

            if ($inviterQuota > 0) {
                $wallet->credit(
                    $inviter,
                    $inviterQuota,
                    'invite',
                    'invite',
                    $invitee->id,
                    '邀请新用户奖励',
                    null,
                    'invite:'.$invitee->id.':inviter',
                    ['invitee_id' => $invitee->id, 'unit' => $unit, 'input_amount' => $inviterAmount]
                );
            }
            if ($inviteeQuota > 0) {
                $wallet->credit(
                    $invitee,
                    $inviteeQuota,
                    'invite',
                    'invite',
                    $inviter->id,
                    '注册邀请奖励',
                    null,
                    'invite:'.$invitee->id.':invitee',
                    ['inviter_id' => $inviter->id, 'unit' => $unit, 'input_amount' => $inviteeAmount]
                );
            }

            InviteReward::query()->create([
                'inviter_id' => $inviter->id,
                'invitee_id' => $invitee->id,
                'inviter_quota' => $inviterQuota,
                'invitee_quota' => $inviteeQuota,
                'reward_unit' => $unit,
                'inviter_amount' => $inviterAmount,
                'invitee_amount' => $inviteeAmount,
                'status' => 'granted',
                'note' => '注册邀请奖励',
            ]);
        });
    }

    public static function rewardUnit(): string
    {
        $unit = strtoupper(trim((string) Setting::get('invite_reward_unit', 'quota')));

        return in_array($unit, ['CNY', 'USD'], true) ? $unit : 'quota';
    }

    public static function rewardQuota(float $amount, string $unit): int
    {
        if ($amount <= 0) {
            return 0;
        }

        $unit = strtoupper($unit);

        if ($unit === 'CNY') {
            return (int) round($amount * max(1, (int) Setting::get('payment_quota_per_cny', 70000)));
        }

        if ($unit === 'USD') {
            return (int) round($amount * Setting::quotaPerUsd());
        }

        return (int) round($amount);
    }

    public static function rewardConfig(): array
    {
        $unit = self::rewardUnit();
        $inviterAmount = max(0, (float) Setting::get('invite_reward_inviter', 0));
        $inviteeAmount = max(0, (float) Setting::get('invite_reward_invitee', 0));

        return [
            'unit' => $unit,
            'inviter_amount' => $inviterAmount,
            'invitee_amount' => $inviteeAmount,
            'inviter_quota' => self::rewardQuota($inviterAmount, $unit),
            'invitee_quota' => self::rewardQuota($inviteeAmount, $unit),
        ];
    }
}
