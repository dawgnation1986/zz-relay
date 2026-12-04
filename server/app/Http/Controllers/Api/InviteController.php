<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\InviteReward;
use App\Models\Setting;
use App\Models\User;
use App\Services\InviteService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InviteController extends Controller
{
    public function summary(Request $request): JsonResponse
    {
        $user = $request->attributes->get('auth_user')->fresh();
        $code = InviteService::ensureCode($user);
        $enabled = (string) Setting::get('invite_reward_enabled', '0') === '1';

        $rewards = InviteReward::query()
            ->where('inviter_id', $user->id)
            ->get()
            ->keyBy('invitee_id');

        $invitees = User::query()
            ->where('invited_by', $user->id)
            ->latest('id')
            ->limit(100)
            ->get()
            ->map(function (User $invitee) use ($rewards) {
                $reward = $rewards->get($invitee->id);

                return [
                    'id' => $invitee->id,
                    'username' => $invitee->username,
                    'created_at' => $invitee->created_at?->toDateTimeString(),
                    'reward_quota' => $reward ? (int) $reward->inviter_quota : 0,
                    'reward_status' => $reward ? $reward->status : 'pending',
                ];
            });

        return response()->json([
            'data' => [
                'enabled' => $enabled,
                'code' => $code,
                'link' => url('/console/#/register?invite='.$code),
                'inviter_quota' => (int) Setting::get('invite_reward_inviter', 0),
                'invitee_quota' => (int) Setting::get('invite_reward_invitee', 0),
                'invited_count' => User::query()->where('invited_by', $user->id)->count(),
                'total_reward_quota' => (int) $rewards->sum('inviter_quota'),
                'invitees' => $invitees,
            ],
            'quota_per_usd' => Setting::quotaPerUsd(),
        ]);
    }

    public function adminIndex(Request $request): JsonResponse
    {
        $query = InviteReward::query()->with(['inviter', 'invitee'])->latest('id');

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->whereHas('inviter', fn ($u) => $u->where('username', 'like', "%{$search}%"))
                    ->orWhereHas('invitee', fn ($u) => $u->where('username', 'like', "%{$search}%"));
            });
        }

        $paginator = $query->paginate((int) $request->query('per_page', 30));

        return response()->json([
            'data' => collect($paginator->items())->map(function (InviteReward $reward) {
                return [
                    'id' => $reward->id,
                    'inviter' => $reward->inviter?->username,
                    'invitee' => $reward->invitee?->username,
                    'inviter_quota' => (int) $reward->inviter_quota,
                    'invitee_quota' => (int) $reward->invitee_quota,
                    'status' => $reward->status,
                    'created_at' => $reward->created_at?->toDateTimeString(),
                ];
            }),
            'summary' => [
                'count' => InviteReward::query()->count(),
                'inviter_quota' => (int) InviteReward::query()->sum('inviter_quota'),
                'invitee_quota' => (int) InviteReward::query()->sum('invitee_quota'),
            ],
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
        ]);
    }
}
