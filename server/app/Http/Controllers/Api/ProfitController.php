<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ModelPrice;
use App\Models\PaymentOrder;
use App\Models\RelayLog;
use App\Models\Setting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class ProfitController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $range = (string) $request->query('range', '30');
        $days = in_array($range, ['7', '30', '90', '180'], true) ? (int) $range : 30;
        $start = Carbon::today()->subDays($days - 1);
        $quotaPerCny = max(1, (int) Setting::get('payment_quota_per_cny', 70000));
        $usdRate = max(0.01, (float) Setting::get('payment_usd_rate', 7.2));

        $logs = RelayLog::query()->where('created_at', '>=', $start);
        $summary = (clone $logs)->selectRaw('COUNT(*) as requests, COALESCE(SUM(prompt_tokens),0) as prompt_tokens, COALESCE(SUM(completion_tokens),0) as completion_tokens, COALESCE(SUM(total_tokens),0) as tokens, COALESCE(SUM(quota),0) as quota')->first();

        $prices = ModelPrice::query()->get()->keyBy('model');
        $rows = (clone $logs)
            ->selectRaw('model, COUNT(*) as requests, COALESCE(SUM(prompt_tokens),0) as prompt_tokens, COALESCE(SUM(completion_tokens),0) as completion_tokens, COALESCE(SUM(total_tokens),0) as tokens, COALESCE(SUM(quota),0) as quota')
            ->groupBy('model')
            ->orderByDesc('quota')
            ->get()
            ->map(function ($row) use ($prices, $quotaPerCny, $usdRate) {
                $price = $prices->get($row->model);
                $costCurrency = strtoupper((string) ($price?->cost_currency ?: 'USD'));
                $costPrompt = (float) ($price?->cost_prompt_per_m ?? 0);
                $costCompletion = (float) ($price?->cost_completion_per_m ?? 0);
                $configured = $costPrompt > 0 || $costCompletion > 0;
                $revenue = (float) $row->quota / $quotaPerCny;
                $nativeCost = ($row->prompt_tokens / 1000000) * $costPrompt
                    + ($row->completion_tokens / 1000000) * $costCompletion;
                $cost = $costCurrency === 'USD' ? $nativeCost * $usdRate : $nativeCost;
                $profit = $revenue - $cost;

                return [
                    'model' => $row->model,
                    'requests' => (int) $row->requests,
                    'prompt_tokens' => (int) $row->prompt_tokens,
                    'completion_tokens' => (int) $row->completion_tokens,
                    'tokens' => (int) $row->tokens,
                    'quota' => (int) $row->quota,
                    'revenue_cny' => round($revenue, 2),
                    'cost_cny' => round($cost, 2),
                    'profit_cny' => round($profit, 2),
                    'margin' => $revenue > 0 ? round($profit * 100 / $revenue, 1) : null,
                    'cost_configured' => $configured,
                    'cost_currency' => $costCurrency,
                    'cost_prompt_per_m' => $costPrompt,
                    'cost_completion_per_m' => $costCompletion,
                ];
            });

        $revenue = (float) ($summary->quota ?? 0) / $quotaPerCny;
        $cost = (float) $rows->sum('cost_cny');
        $profit = $revenue - $cost;
        $cash = (float) PaymentOrder::query()
            ->where('status', 'delivered')
            ->where('paid_at', '>=', $start)
            ->sum('pay_amount');

        return response()->json([
            'range' => (string) $days,
            'rate' => [
                'quota_per_cny' => $quotaPerCny,
                'usd_cny' => $usdRate,
            ],
            'summary' => [
                'requests' => (int) ($summary->requests ?? 0),
                'prompt_tokens' => (int) ($summary->prompt_tokens ?? 0),
                'completion_tokens' => (int) ($summary->completion_tokens ?? 0),
                'tokens' => (int) ($summary->tokens ?? 0),
                'quota' => (int) ($summary->quota ?? 0),
                'revenue_cny' => round($revenue, 2),
                'cash_received_cny' => round($cash, 2),
                'cost_cny' => round($cost, 2),
                'profit_cny' => round($profit, 2),
                'margin' => $revenue > 0 ? round($profit * 100 / $revenue, 1) : null,
                'unconfigured_models' => $rows->where('cost_configured', false)->count(),
            ],
            'models' => $rows->values(),
        ]);
    }
}
