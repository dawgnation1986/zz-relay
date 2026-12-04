<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Channel;
use App\Models\RelayLog;
use App\Models\Setting;
use App\Models\Token;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function user(Request $request): JsonResponse
    {
        $user = $request->attributes->get('auth_user')->fresh();
        $start = Carbon::today()->subDays(6);

        $base = RelayLog::query()->where('user_id', $user->id);

        $totals = (clone $base)->selectRaw('COUNT(*) as requests, COALESCE(SUM(quota),0) as quota, COALESCE(SUM(total_tokens),0) as tokens')->first();
        $today = (clone $base)->where('created_at', '>=', Carbon::today())->selectRaw('COUNT(*) as requests, COALESCE(SUM(quota),0) as quota, COALESCE(SUM(total_tokens),0) as tokens')->first();

        $seriesRows = (clone $base)
            ->where('created_at', '>=', $start)
            ->selectRaw('DATE(created_at) as d, COUNT(*) as requests, COALESCE(SUM(quota),0) as quota, COALESCE(SUM(total_tokens),0) as tokens')
            ->groupBy('d')
            ->get()
            ->keyBy('d');

        $series = [];

        for ($i = 6; $i >= 0; $i--) {
            $date = Carbon::today()->subDays($i)->toDateString();
            $row = $seriesRows->get($date);
            $series[] = [
                'date' => $date,
                'requests' => (int) ($row->requests ?? 0),
                'quota' => (int) ($row->quota ?? 0),
                'tokens' => (int) ($row->tokens ?? 0),
            ];
        }

        $models = (clone $base)
            ->where('created_at', '>=', $start)
            ->selectRaw('model, COUNT(*) as requests, COALESCE(SUM(quota),0) as quota')
            ->groupBy('model')
            ->orderByDesc('requests')
            ->limit(8)
            ->get()
            ->map(fn ($row) => ['model' => $row->model, 'requests' => (int) $row->requests, 'quota' => (int) $row->quota]);

        $recent = (clone $base)->orderByDesc('id')->limit(10)->get()->map->toApiArray();

        return response()->json([
            'user' => $user->toPublicArray(),
            'total_requests' => (int) ($totals->requests ?? 0),
            'total_quota' => (int) ($totals->quota ?? 0),
            'total_tokens' => (int) ($totals->tokens ?? 0),
            'today' => [
                'requests' => (int) ($today->requests ?? 0),
                'quota' => (int) ($today->quota ?? 0),
                'tokens' => (int) ($today->tokens ?? 0),
            ],
            'series' => $series,
            'models' => $models,
            'recent' => $recent,
            'token_count' => Token::query()->where('user_id', $user->id)->count(),
            'quota_per_usd' => Setting::quotaPerUsd(),
        ]);
    }

    public function admin(Request $request): JsonResponse
    {
        $start = Carbon::today()->subDays(6);
        $base = RelayLog::query();

        $totals = (clone $base)->selectRaw('COUNT(*) as requests, COALESCE(SUM(quota),0) as quota, COALESCE(SUM(total_tokens),0) as tokens')->first();
        $today = (clone $base)->where('created_at', '>=', Carbon::today())->selectRaw('COUNT(*) as requests, COALESCE(SUM(quota),0) as quota, COALESCE(SUM(total_tokens),0) as tokens')->first();

        $seriesRows = (clone $base)
            ->where('created_at', '>=', $start)
            ->selectRaw('DATE(created_at) as d, COUNT(*) as requests, COALESCE(SUM(quota),0) as quota, COALESCE(SUM(total_tokens),0) as tokens')
            ->groupBy('d')
            ->get()
            ->keyBy('d');

        $series = [];

        for ($i = 6; $i >= 0; $i--) {
            $date = Carbon::today()->subDays($i)->toDateString();
            $row = $seriesRows->get($date);
            $series[] = [
                'date' => $date,
                'requests' => (int) ($row->requests ?? 0),
                'quota' => (int) ($row->quota ?? 0),
                'tokens' => (int) ($row->tokens ?? 0),
            ];
        }

        $models = (clone $base)
            ->where('created_at', '>=', $start)
            ->selectRaw('model, COUNT(*) as requests, COALESCE(SUM(quota),0) as quota')
            ->groupBy('model')
            ->orderByDesc('requests')
            ->limit(8)
            ->get()
            ->map(fn ($row) => ['model' => $row->model, 'requests' => (int) $row->requests, 'quota' => (int) $row->quota]);

        $channelRows = (clone $base)
            ->where('created_at', '>=', $start)
            ->selectRaw('channel_id, COUNT(*) as requests')
            ->groupBy('channel_id')
            ->orderByDesc('requests')
            ->limit(8)
            ->get();

        $channelNames = Channel::query()->pluck('name', 'id');
        $channels = $channelRows->map(fn ($row) => [
            'name' => $channelNames[$row->channel_id] ?? '未知',
            'requests' => (int) $row->requests,
        ]);

        $recent = (clone $base)->with(['user', 'channel', 'token'])->orderByDesc('id')->limit(10)->get()->map->toApiArray();

        return response()->json([
            'users' => User::query()->count(),
            'channel_count' => Channel::query()->where('status', true)->count(),
            'total_requests' => (int) ($totals->requests ?? 0),
            'total_quota' => (int) ($totals->quota ?? 0),
            'total_tokens' => (int) ($totals->tokens ?? 0),
            'today' => [
                'requests' => (int) ($today->requests ?? 0),
                'quota' => (int) ($today->quota ?? 0),
                'tokens' => (int) ($today->tokens ?? 0),
            ],
            'series' => $series,
            'models' => $models,
            'channels' => $channels,
            'recent' => $recent,
            'quota_per_usd' => Setting::quotaPerUsd(),
        ]);
    }
}
