<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RelayLog;
use App\Models\Token;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class UsageController extends Controller
{
    public function stats(Request $request): JsonResponse
    {
        $user = $request->attributes->get('auth_user')->fresh();
        $start = Carbon::today()->subDays(29);
        $base = RelayLog::query()->where('user_id', $user->id);

        $total = (clone $base)->selectRaw('COUNT(*) as requests, COALESCE(SUM(quota),0) as quota, COALESCE(SUM(total_tokens),0) as tokens')->first();
        $today = (clone $base)->where('created_at', '>=', Carbon::today())->selectRaw('COUNT(*) as requests, COALESCE(SUM(quota),0) as quota, COALESCE(SUM(total_tokens),0) as tokens')->first();
        $week = (clone $base)->where('created_at', '>=', Carbon::today()->subDays(6))->selectRaw('COUNT(*) as requests, COALESCE(SUM(quota),0) as quota, COALESCE(SUM(total_tokens),0) as tokens')->first();
        $month = (clone $base)->where('created_at', '>=', $start)->selectRaw('COUNT(*) as requests, COALESCE(SUM(quota),0) as quota, COALESCE(SUM(total_tokens),0) as tokens')->first();

        $seriesRows = (clone $base)
            ->where('created_at', '>=', $start)
            ->selectRaw('DATE(created_at) as d, COUNT(*) as requests, COALESCE(SUM(quota),0) as quota, COALESCE(SUM(total_tokens),0) as tokens')
            ->groupBy('d')
            ->get()
            ->keyBy('d');

        $series = [];
        for ($i = 29; $i >= 0; $i--) {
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
            ->selectRaw('model, COUNT(*) as requests, COALESCE(SUM(total_tokens),0) as tokens, COALESCE(SUM(quota),0) as quota, MAX(created_at) as last_called_at')
            ->groupBy('model')
            ->orderByDesc('requests')
            ->limit(20)
            ->get()
            ->map(fn ($row) => [
                'model' => $row->model,
                'requests' => (int) $row->requests,
                'tokens' => (int) $row->tokens,
                'quota' => (int) $row->quota,
                'last_called_at' => (string) $row->last_called_at,
            ]);

        $monthTotal = (int) ($month->requests ?? 0);
        $monthSuccess = (clone $base)
            ->where('created_at', '>=', $start)
            ->where('status', '<', 400)
            ->count();

        return response()->json([
            'summary' => [
                'total_requests' => (int) ($total->requests ?? 0),
                'total_tokens' => (int) ($total->tokens ?? 0),
                'total_quota' => (int) ($total->quota ?? 0),
                'today_requests' => (int) ($today->requests ?? 0),
                'today_tokens' => (int) ($today->tokens ?? 0),
                'today_quota' => (int) ($today->quota ?? 0),
                'week_requests' => (int) ($week->requests ?? 0),
                'week_tokens' => (int) ($week->tokens ?? 0),
                'week_quota' => (int) ($week->quota ?? 0),
                'month_requests' => $monthTotal,
                'month_tokens' => (int) ($month->tokens ?? 0),
                'month_quota' => (int) ($month->quota ?? 0),
                'month_success_rate' => $monthTotal > 0 ? round($monthSuccess * 100 / $monthTotal, 1) : 100,
                'token_count' => Token::query()->where('user_id', $user->id)->count(),
            ],
            'series' => $series,
            'models' => $models,
        ]);
    }
}
