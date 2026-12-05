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

    public function tokens(Request $request): JsonResponse
    {
        $user = $request->attributes->get('auth_user');

        return $this->report($request, RelayLog::query()->where('user_id', $user->id), false);
    }

    public function adminTokens(Request $request): JsonResponse
    {
        $query = RelayLog::query();

        if ($userId = $request->query('user_id')) {
            $query->where('user_id', (int) $userId);
        }

        if ($username = $request->query('username')) {
            $query->whereHas('user', fn ($q) => $q->where('username', 'like', '%'.$username.'%'));
        }

        return $this->report($request, $query, true);
    }

    private function report(Request $request, $base, bool $admin): JsonResponse
    {
        $range = (string) $request->query('range', '30');
        $days = in_array($range, ['7', '30', '90', '180'], true) ? (int) $range : null;
        $start = $days ? Carbon::today()->subDays($days - 1) : null;
        $chartStart = $start ?: Carbon::today()->subDays(29);

        $all = (clone $base)->selectRaw('COUNT(*) as requests, COALESCE(SUM(prompt_tokens),0) as prompt_tokens, COALESCE(SUM(completion_tokens),0) as completion_tokens, COALESCE(SUM(total_tokens),0) as tokens, COALESCE(SUM(quota),0) as quota')->first();
        $today = (clone $base)->where('created_at', '>=', Carbon::today())->selectRaw('COUNT(*) as requests, COALESCE(SUM(prompt_tokens),0) as prompt_tokens, COALESCE(SUM(completion_tokens),0) as completion_tokens, COALESCE(SUM(total_tokens),0) as tokens, COALESCE(SUM(quota),0) as quota')->first();

        $periodQuery = clone $base;
        if ($start) {
            $periodQuery->where('created_at', '>=', $start);
        }
        $period = (clone $periodQuery)->selectRaw('COUNT(*) as requests, COALESCE(SUM(prompt_tokens),0) as prompt_tokens, COALESCE(SUM(completion_tokens),0) as completion_tokens, COALESCE(SUM(total_tokens),0) as tokens, COALESCE(SUM(quota),0) as quota')->first();

        $seriesRows = (clone $base)
            ->where('created_at', '>=', $chartStart)
            ->selectRaw('DATE(created_at) as d, COUNT(*) as requests, COALESCE(SUM(prompt_tokens),0) as prompt_tokens, COALESCE(SUM(completion_tokens),0) as completion_tokens, COALESCE(SUM(total_tokens),0) as tokens, COALESCE(SUM(quota),0) as quota')
            ->groupBy('d')
            ->get()
            ->keyBy('d');

        $series = [];
        $chartDays = $days ?: 30;
        for ($i = $chartDays - 1; $i >= 0; $i--) {
            $date = Carbon::today()->subDays($i)->toDateString();
            $row = $seriesRows->get($date);
            $series[] = [
                'date' => $date,
                'requests' => (int) ($row->requests ?? 0),
                'prompt_tokens' => (int) ($row->prompt_tokens ?? 0),
                'completion_tokens' => (int) ($row->completion_tokens ?? 0),
                'tokens' => (int) ($row->tokens ?? 0),
                'quota' => (int) ($row->quota ?? 0),
            ];
        }

        $modelQuery = clone $periodQuery;
        if ($model = $request->query('model')) {
            $modelQuery->where('model', 'like', '%'.$model.'%');
        }
        $models = $modelQuery
            ->selectRaw('model, COUNT(*) as requests, COALESCE(SUM(prompt_tokens),0) as prompt_tokens, COALESCE(SUM(completion_tokens),0) as completion_tokens, COALESCE(SUM(total_tokens),0) as tokens, COALESCE(SUM(quota),0) as quota, MAX(created_at) as last_called_at')
            ->groupBy('model')
            ->orderByDesc('tokens')
            ->limit(100)
            ->get()
            ->map(fn ($row) => [
                'model' => $row->model,
                'requests' => (int) $row->requests,
                'prompt_tokens' => (int) $row->prompt_tokens,
                'completion_tokens' => (int) $row->completion_tokens,
                'tokens' => (int) $row->tokens,
                'quota' => (int) $row->quota,
                'last_called_at' => (string) $row->last_called_at,
            ]);

        $logQuery = clone $periodQuery;
        if ($model = $request->query('model')) {
            $logQuery->where('model', 'like', '%'.$model.'%');
        }
        if ($status = $request->query('status')) {
            if ($status === 'success') $logQuery->where('status', '<', 400);
            if ($status === 'failed') $logQuery->where('status', '>=', 400);
        }

        $paginator = $logQuery->with($admin ? ['user', 'token', 'channel'] : ['token', 'channel'])
            ->orderByDesc('id')
            ->paginate((int) $request->query('per_page', 20));

        return response()->json([
            'range' => $days ? (string) $days : 'all',
            'scope' => $admin ? 'site' : 'user',
            'summary' => [
                'total_requests' => (int) ($all->requests ?? 0),
                'total_prompt_tokens' => (int) ($all->prompt_tokens ?? 0),
                'total_completion_tokens' => (int) ($all->completion_tokens ?? 0),
                'total_tokens' => (int) ($all->tokens ?? 0),
                'total_quota' => (int) ($all->quota ?? 0),
                'today_requests' => (int) ($today->requests ?? 0),
                'today_prompt_tokens' => (int) ($today->prompt_tokens ?? 0),
                'today_completion_tokens' => (int) ($today->completion_tokens ?? 0),
                'today_tokens' => (int) ($today->tokens ?? 0),
                'today_quota' => (int) ($today->quota ?? 0),
                'period_requests' => (int) ($period->requests ?? 0),
                'period_prompt_tokens' => (int) ($period->prompt_tokens ?? 0),
                'period_completion_tokens' => (int) ($period->completion_tokens ?? 0),
                'period_tokens' => (int) ($period->tokens ?? 0),
                'period_quota' => (int) ($period->quota ?? 0),
            ],
            'series' => $series,
            'models' => $models,
            'logs' => [
                'data' => collect($paginator->items())->map->toApiArray(),
                'total' => $paginator->total(),
                'page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }
}
