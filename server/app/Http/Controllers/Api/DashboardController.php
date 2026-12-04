<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Channel;
use App\Models\ModelPrice;
use App\Models\PaymentOrder;
use App\Models\RelayLog;
use App\Models\Setting;
use App\Models\Token;
use App\Models\User;
use App\Services\BalanceAlertService;
use App\Services\SiteHealthService;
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

    public function admin(Request $request, BalanceAlertService $balances, SiteHealthService $siteHealth): JsonResponse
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

        $todayStart = Carbon::today();
        $activeUsersToday = (clone $base)->where('created_at', '>=', $todayStart)->distinct()->count('user_id');
        $enabledModelCount = ModelPrice::query()->where('enabled', true)->count();
        $avgLatencyToday = (clone $base)
            ->where('created_at', '>=', $todayStart)
            ->where('status', '<', 400)
            ->where('latency_ms', '>', 0)
            ->avg('latency_ms');
        $weekTotal = (clone $base)->where('created_at', '>=', $start)->count();
        $weekSuccess = (clone $base)->where('created_at', '>=', $start)->where('status', '<', 400)->count();
        $successRate = $weekTotal > 0 ? round($weekSuccess * 100 / $weekTotal, 1) : 100;

        $todayRevenue = (float) PaymentOrder::query()
            ->where('status', 'delivered')
            ->where('delivered_at', '>=', $todayStart)
            ->sum('pay_amount');
        $todayOrders = PaymentOrder::query()
            ->where('status', 'delivered')
            ->where('delivered_at', '>=', $todayStart)
            ->count();
        $pendingOrders = PaymentOrder::query()->where('status', 'pending')->count();

        $recentOrders = PaymentOrder::query()
            ->with('user')
            ->orderByDesc('id')
            ->limit(6)
            ->get()
            ->map(fn (PaymentOrder $order) => $order->toAdminArray());

        $channelHealth = Channel::query()
            ->orderByDesc('status')
            ->orderBy('priority')
            ->limit(6)
            ->get()
            ->map(fn (Channel $channel) => [
                'id' => $channel->id,
                'name' => $channel->name,
                'status' => $channel->status,
                'auto_disabled' => $channel->auto_disabled,
                'balance' => $channel->balance,
                'balance_currency' => $channel->balance_currency ?: 'CNY',
                'balance_source' => $channel->balance_source ?: 'manual',
                'balance_error' => $channel->balance_error,
                'balance_expires_at' => $channel->balance_expires_at?->toDateTimeString(),
                'test_result' => $channel->test_result,
                'tested_at' => $channel->tested_at?->toDateTimeString(),
                'fail_count' => $channel->fail_count,
            ]);

        $balanceSummary = $balances->summary();
        $siteReport = $siteHealth->report($balanceSummary, (float) $successRate, (int) $pendingOrders);

        return response()->json([
            'users' => User::query()->count(),
            'channel_count' => Channel::query()->where('status', true)->count(),
            'balance_summary' => $balanceSummary,
            'health' => $siteReport['health'],
            'warnings' => $siteReport['warnings'],
            'errors' => $siteReport['errors'],
            'total_requests' => (int) ($totals->requests ?? 0),
            'total_quota' => (int) ($totals->quota ?? 0),
            'total_tokens' => (int) ($totals->tokens ?? 0),
            'today' => [
                'requests' => (int) ($today->requests ?? 0),
                'quota' => (int) ($today->quota ?? 0),
                'tokens' => (int) ($today->tokens ?? 0),
            ],
            'today_revenue' => $todayRevenue,
            'today_orders' => $todayOrders,
            'pending_orders' => $pendingOrders,
            'new_users_today' => User::query()->where('created_at', '>=', $todayStart)->count(),
            'active_users_today' => $activeUsersToday,
            'model_count' => $enabledModelCount,
            'avg_latency_ms' => (int) round((float) $avgLatencyToday),
            'success_rate' => $successRate,
            'series' => $series,
            'models' => $models,
            'channels' => $channels,
            'channel_health' => $channelHealth,
            'recent' => $recent,
            'recent_orders' => $recentOrders,
            'quota_per_usd' => Setting::quotaPerUsd(),
        ]);
    }
}
