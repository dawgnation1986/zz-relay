<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ModelPrice;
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

        $aggregate = 'COUNT(*) as requests, COALESCE(SUM(quota),0) as quota, COALESCE(SUM(total_tokens),0) as tokens, COALESCE(SUM(context_tokens),0) as context_tokens, COALESCE(SUM(cached_tokens),0) as cached_tokens, COALESCE(SUM(cache_creation_tokens),0) as cache_creation_tokens, COALESCE(SUM(token_quota),0) as token_quota, COALESCE(SUM(quota_charged),0) as quota_charged, COALESCE(SUM(points_charged),0) as points_charged';

        $total = (clone $base)->selectRaw($aggregate)->first();
        $today = (clone $base)->where('created_at', '>=', Carbon::today())->selectRaw($aggregate)->first();
        $week = (clone $base)->where('created_at', '>=', Carbon::today()->subDays(6))->selectRaw($aggregate)->first();
        $month = (clone $base)->where('created_at', '>=', $start)->selectRaw($aggregate)->first();

        $seriesRows = (clone $base)
            ->where('created_at', '>=', $start)
            ->selectRaw('DATE(created_at) as d, '.$aggregate)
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
                'context_tokens' => (int) ($row->context_tokens ?? 0),
                'cached_tokens' => (int) ($row->cached_tokens ?? 0),
                'cache_creation_tokens' => (int) ($row->cache_creation_tokens ?? 0),
                'token_quota' => (int) ($row->token_quota ?? 0),
                'quota_charged' => (int) ($row->quota_charged ?? 0),
            ];
        }

        $models = (clone $base)
            ->where('created_at', '>=', $start)
            ->selectRaw('model, COUNT(*) as requests, COALESCE(SUM(total_tokens),0) as tokens, COALESCE(SUM(quota),0) as quota, COALESCE(SUM(quota_charged),0) as quota_charged, COALESCE(SUM(cached_tokens),0) as cached_tokens, MAX(created_at) as last_called_at')
            ->groupBy('model')
            ->orderByDesc('requests')
            ->limit(20)
            ->get()
            ->map(fn ($row) => [
                'model' => $row->model,
                'requests' => (int) $row->requests,
                'tokens' => (int) $row->tokens,
                'quota' => (int) $row->quota,
                'quota_charged' => (int) $row->quota_charged,
                'cached_tokens' => (int) $row->cached_tokens,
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
                'total_quota_charged' => (int) ($total->quota_charged ?? 0),
                'total_points_charged' => (int) ($total->points_charged ?? 0),
                'total_context_tokens' => (int) ($total->context_tokens ?? 0),
                'total_cached_tokens' => (int) ($total->cached_tokens ?? 0),
                'total_cache_creation_tokens' => (int) ($total->cache_creation_tokens ?? 0),
                'total_token_quota' => (int) ($total->token_quota ?? 0),
                'today_requests' => (int) ($today->requests ?? 0),
                'today_tokens' => (int) ($today->tokens ?? 0),
                'today_quota' => (int) ($today->quota ?? 0),
                'today_quota_charged' => (int) ($today->quota_charged ?? 0),
                'week_requests' => (int) ($week->requests ?? 0),
                'week_tokens' => (int) ($week->tokens ?? 0),
                'week_quota' => (int) ($week->quota ?? 0),
                'week_quota_charged' => (int) ($week->quota_charged ?? 0),
                'month_requests' => $monthTotal,
                'month_tokens' => (int) ($month->tokens ?? 0),
                'month_quota' => (int) ($month->quota ?? 0),
                'month_quota_charged' => (int) ($month->quota_charged ?? 0),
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

        $aggregate = 'COUNT(*) as requests, COALESCE(SUM(CASE WHEN status < 400 THEN 1 ELSE 0 END),0) as success_requests, COALESCE(SUM(prompt_tokens),0) as prompt_tokens, COALESCE(SUM(completion_tokens),0) as completion_tokens, COALESCE(SUM(context_tokens),0) as context_tokens, COALESCE(SUM(cached_tokens),0) as cached_tokens, COALESCE(SUM(cache_creation_tokens),0) as cache_creation_tokens, COALESCE(SUM(total_tokens),0) as tokens, COALESCE(SUM(token_quota),0) as token_quota, COALESCE(SUM(quota),0) as quota, COALESCE(SUM(quota_charged),0) as quota_charged, COALESCE(SUM(points_charged),0) as points_charged';

        $all = (clone $base)->selectRaw($aggregate)->first();
        $today = (clone $base)->where('created_at', '>=', Carbon::today())->selectRaw($aggregate)->first();

        $periodQuery = clone $base;
        if ($start) {
            $periodQuery->where('created_at', '>=', $start);
        }
        $period = (clone $periodQuery)->selectRaw($aggregate)->first();

        $seriesRows = (clone $base)
            ->where('created_at', '>=', $chartStart)
            ->selectRaw('DATE(created_at) as d, '.$aggregate)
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
                'context_tokens' => (int) ($row->context_tokens ?? 0),
                'cached_tokens' => (int) ($row->cached_tokens ?? 0),
                'cache_creation_tokens' => (int) ($row->cache_creation_tokens ?? 0),
                'tokens' => (int) ($row->tokens ?? 0),
                'token_quota' => (int) ($row->token_quota ?? 0),
                'quota' => (int) ($row->quota ?? 0),
                'quota_charged' => (int) ($row->quota_charged ?? 0),
            ];
        }

        $modelQuery = clone $periodQuery;
        if ($model = $request->query('model')) {
            $modelQuery->where('model', 'like', '%'.$model.'%');
        }
        $models = $modelQuery
            ->selectRaw('model, COUNT(*) as requests, COALESCE(SUM(prompt_tokens),0) as prompt_tokens, COALESCE(SUM(completion_tokens),0) as completion_tokens, COALESCE(SUM(context_tokens),0) as context_tokens, COALESCE(SUM(cached_tokens),0) as cached_tokens, COALESCE(SUM(cache_creation_tokens),0) as cache_creation_tokens, COALESCE(SUM(total_tokens),0) as tokens, COALESCE(SUM(token_quota),0) as token_quota, COALESCE(SUM(quota),0) as quota, COALESCE(SUM(quota_charged),0) as quota_charged, COALESCE(SUM(points_charged),0) as points_charged, MAX(created_at) as last_called_at')
            ->groupBy('model')
            ->orderByDesc('tokens')
            ->limit(100)
            ->get()
            ->map(fn ($row) => [
                'model' => $row->model,
                'requests' => (int) $row->requests,
                'prompt_tokens' => (int) $row->prompt_tokens,
                'completion_tokens' => (int) $row->completion_tokens,
                'context_tokens' => (int) $row->context_tokens,
                'cached_tokens' => (int) $row->cached_tokens,
                'cache_creation_tokens' => (int) $row->cache_creation_tokens,
                'tokens' => (int) $row->tokens,
                'token_quota' => (int) $row->token_quota,
                'quota' => (int) $row->quota,
                'quota_charged' => (int) $row->quota_charged,
                'points_charged' => (int) $row->points_charged,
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

        $priceMap = ModelPrice::query()
            ->whereIn('model', collect($paginator->items())->pluck('model')->filter()->unique()->values())
            ->get()
            ->keyBy('model');

        $logRows = collect($paginator->items())->map(function (RelayLog $log) use ($priceMap) {
            $row = $log->toApiArray();
            $price = $priceMap->get($log->model);

            $row['prompt_ratio'] = (float) ($price->prompt_ratio ?? 0);
            $row['completion_ratio'] = (float) ($price->completion_ratio ?? 0);

            return $row;
        });

        return response()->json([
            'range' => $days ? (string) $days : 'all',
            'scope' => $admin ? 'site' : 'user',
            'summary' => [
                'total_requests' => (int) ($all->requests ?? 0),
                'total_success_requests' => (int) ($all->success_requests ?? 0),
                'total_prompt_tokens' => (int) ($all->prompt_tokens ?? 0),
                'total_completion_tokens' => (int) ($all->completion_tokens ?? 0),
                'total_context_tokens' => (int) ($all->context_tokens ?? 0),
                'total_cached_tokens' => (int) ($all->cached_tokens ?? 0),
                'total_cache_creation_tokens' => (int) ($all->cache_creation_tokens ?? 0),
                'total_tokens' => (int) ($all->tokens ?? 0),
                'total_token_quota' => (int) ($all->token_quota ?? 0),
                'total_quota' => (int) ($all->quota ?? 0),
                'total_quota_charged' => (int) ($all->quota_charged ?? 0),
                'total_points_charged' => (int) ($all->points_charged ?? 0),
                'today_requests' => (int) ($today->requests ?? 0),
                'today_prompt_tokens' => (int) ($today->prompt_tokens ?? 0),
                'today_completion_tokens' => (int) ($today->completion_tokens ?? 0),
                'today_context_tokens' => (int) ($today->context_tokens ?? 0),
                'today_cached_tokens' => (int) ($today->cached_tokens ?? 0),
                'today_cache_creation_tokens' => (int) ($today->cache_creation_tokens ?? 0),
                'today_tokens' => (int) ($today->tokens ?? 0),
                'today_token_quota' => (int) ($today->token_quota ?? 0),
                'today_quota' => (int) ($today->quota ?? 0),
                'today_quota_charged' => (int) ($today->quota_charged ?? 0),
                'period_requests' => (int) ($period->requests ?? 0),
                'period_success_requests' => (int) ($period->success_requests ?? 0),
                'period_prompt_tokens' => (int) ($period->prompt_tokens ?? 0),
                'period_completion_tokens' => (int) ($period->completion_tokens ?? 0),
                'period_context_tokens' => (int) ($period->context_tokens ?? 0),
                'period_cached_tokens' => (int) ($period->cached_tokens ?? 0),
                'period_cache_creation_tokens' => (int) ($period->cache_creation_tokens ?? 0),
                'period_tokens' => (int) ($period->tokens ?? 0),
                'period_token_quota' => (int) ($period->token_quota ?? 0),
                'period_quota' => (int) ($period->quota ?? 0),
                'period_quota_charged' => (int) ($period->quota_charged ?? 0),
                'period_points_charged' => (int) ($period->points_charged ?? 0),
                'today_success_requests' => (int) ($today->success_requests ?? 0),
                'today_points_charged' => (int) ($today->points_charged ?? 0),
            ],
            'series' => $series,
            'models' => $models,
            'logs' => [
                'data' => $logRows,
                'total' => $paginator->total(),
                'page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }
}
