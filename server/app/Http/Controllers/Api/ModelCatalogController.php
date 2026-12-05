<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Channel;
use App\Models\ModelPrice;
use App\Models\RelayLog;
use App\Models\Setting;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;

class ModelCatalogController extends Controller
{
    public function index(): JsonResponse
    {
        $channels = Channel::query()->where('status', true)->get();
        $prices = ModelPrice::query()
            ->where('enabled', true)
            ->orderByRaw("case type when 'chat' then 0 when 'embedding' then 1 when 'image' then 2 else 3 end")
            ->orderBy('model')
            ->get();

        $providerLabels = collect(config('providers.providers', []))->pluck('name', 'id')->all();
        $totalCalls = RelayLog::query()
            ->selectRaw('model, COUNT(*) as calls, MAX(created_at) as last_called_at')
            ->groupBy('model')
            ->get()
            ->keyBy('model');
        $recentCalls = RelayLog::query()
            ->where('created_at', '>=', Carbon::now()->subDays(6)->startOfDay())
            ->selectRaw('model, COUNT(*) as calls')
            ->groupBy('model')
            ->pluck('calls', 'model');

        $models = $prices
            ->map(function (ModelPrice $price) use ($channels, $providerLabels, $totalCalls, $recentCalls) {
                $supporting = $channels
                    ->filter(fn (Channel $channel) => $channel->supportsModel($price->model))
                    ->values();

                if ($supporting->isEmpty()) {
                    return null;
                }

                $providers = $supporting
                    ->map(fn (Channel $channel) => $providerLabels[$channel->provider] ?? ($channel->provider ?: $channel->name))
                    ->unique()
                    ->values();
                $channelNames = $supporting->pluck('name')->unique()->values();
                $stats = $totalCalls->get($price->model);

                return array_merge($price->toApiArray(), [
                    'providers' => $providers,
                    'channels' => $channelNames,
                    'channel_count' => $supporting->count(),
                    'calls_total' => (int) ($stats->calls ?? 0),
                    'calls_7d' => (int) ($recentCalls[$price->model] ?? 0),
                    'last_called_at' => $stats && $stats->last_called_at ? (string) $stats->last_called_at : null,
                ]);
            })
            ->filter()
            ->values();

        return response()->json([
            'data' => $models,
            'summary' => [
                'model_count' => $models->count(),
                'provider_count' => $models->flatMap(fn ($model) => $model['providers'])->unique()->count(),
                'calls_total' => $models->sum('calls_total'),
            ],
            'site_name' => Setting::get('site_name', 'ZZ 中转站'),
            'announcement' => (string) Setting::get('announcement', ''),
            'quota_per_usd' => Setting::quotaPerUsd(),
        ]);
    }
}
