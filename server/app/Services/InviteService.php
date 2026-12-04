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

        $inviterQuota = max(0, (int) Setting::get('invite_reward_inviter', 0));
        $inviteeQuota = max(0, (int) Setting::get('invite_reward_invitee', 0));

        if ($inviterQuota === 0 && $inviteeQuota === 0) {
            return;
        }

        DB::transaction(function () use ($invitee, $inviter, $inviterQuota, $inviteeQuota) {
            if ($inviterQuota > 0) {
                User::query()->whereKey($inviter->id)->increment('quota', $inviterQuota);
            }
            if ($inviteeQuota > 0) {
                User::query()->whereKey($invitee->id)->increment('quota', $inviteeQuota);
            }

            InviteReward::query()->create([
                'inviter_id' => $inviter->id,
                'invitee_id' => $invitee->id,
                'inviter_quota' => $inviterQuota,
                'invitee_quota' => $inviteeQuota,
                'status' => 'granted',
                'note' => '注册邀请奖励',
            ]);
        });
    }
}
