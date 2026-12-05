<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PaymentOrder;
use App\Models\RelayLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class BillingController extends Controller
{
    public function summary(Request $request): JsonResponse
    {
        [$user, $start, $end] = $this->context($request);
        $base = RelayLog::query()
            ->where('user_id', $user->id)
            ->where('created_at', '>=', $start)
            ->where('created_at', '<=', $end);

        $total = (clone $base)
            ->selectRaw('COUNT(*) as requests, COALESCE(SUM(total_tokens),0) as tokens, COALESCE(SUM(quota),0) as quota, COALESCE(SUM(quota_charged),0) as quota_charged, COALESCE(SUM(token_quota),0) as token_quota, COALESCE(SUM(points_charged),0) as points_charged')
            ->first();
        $success = (clone $base)->where('status', '<', 400)->count();

        $seriesRows = (clone $base)
            ->selectRaw('DATE(created_at) as d, COUNT(*) as requests, COALESCE(SUM(total_tokens),0) as tokens, COALESCE(SUM(quota),0) as quota, COALESCE(SUM(quota_charged),0) as quota_charged, COALESCE(SUM(token_quota),0) as token_quota, COALESCE(SUM(points_charged),0) as points_charged')
            ->groupBy('d')
            ->get()
            ->keyBy('d');

        $series = [];
        $cursor = $start->copy()->startOfDay();
        while ($cursor->lte($end)) {
            $date = $cursor->toDateString();
            $row = $seriesRows->get($date);
            $series[] = [
                'date' => $date,
                'requests' => (int) ($row->requests ?? 0),
                'tokens' => (int) ($row->tokens ?? 0),
                'quota' => (int) ($row->quota ?? 0),
                'quota_charged' => (int) ($row->quota_charged ?? 0),
                'token_quota' => (int) ($row->token_quota ?? 0),
                'points_charged' => (int) ($row->points_charged ?? 0),
            ];
            $cursor->addDay();
        }

        $models = (clone $base)
            ->selectRaw('model, COUNT(*) as requests, COALESCE(SUM(total_tokens),0) as tokens, COALESCE(SUM(quota),0) as quota, COALESCE(SUM(quota_charged),0) as quota_charged, COALESCE(SUM(token_quota),0) as token_quota, COALESCE(SUM(points_charged),0) as points_charged')
            ->groupBy('model')
            ->orderByDesc('requests')
            ->limit(50)
            ->get()
            ->map(fn ($row) => [
                'model' => $row->model,
                'requests' => (int) $row->requests,
                'tokens' => (int) $row->tokens,
                'quota' => (int) $row->quota,
                'quota_charged' => (int) $row->quota_charged,
                'token_quota' => (int) $row->token_quota,
                'points_charged' => (int) $row->points_charged,
            ]);

        $totalRequests = (int) ($total->requests ?? 0);

        return response()->json([
            'data' => [
                'start' => $start->toDateString(),
                'end' => $end->toDateString(),
                'summary' => [
                    'requests' => $totalRequests,
                    'tokens' => (int) ($total->tokens ?? 0),
                    'quota' => (int) ($total->quota ?? 0),
                    'quota_charged' => (int) ($total->quota_charged ?? 0),
                    'token_quota' => (int) ($total->token_quota ?? 0),
                    'points_charged' => (int) ($total->points_charged ?? 0),
                    'success_rate' => $totalRequests > 0 ? round($success * 100 / $totalRequests, 1) : 100,
                ],
                'series' => $series,
                'models' => $models,
            ],
        ]);
    }

    public function recharges(Request $request): JsonResponse
    {
        [$user, $start, $end] = $this->context($request);
        $query = PaymentOrder::query()
            ->where('user_id', $user->id)
            ->where('status', 'delivered')
            ->where('created_at', '>=', $start)
            ->where('created_at', '<=', $end)
            ->latest('id');

        $total = (clone $query)
            ->selectRaw("COUNT(*) as count, COALESCE(SUM(pay_amount),0) as amount, COALESCE(SUM(quota),0) as quota, COALESCE(SUM(points_amount),0) as points, SUM(CASE WHEN order_type = 'plan' THEN 1 ELSE 0 END) as plan_count")
            ->first();

        $paginator = $query->paginate((int) $request->query('per_page', 20));

        return response()->json([
            'data' => collect($paginator->items())->map->toAdminArray(),
            'summary' => [
                'count' => (int) ($total->count ?? 0),
                'amount' => (float) ($total->amount ?? 0),
                'quota' => (int) ($total->quota ?? 0),
                'points' => (int) ($total->points ?? 0),
                'plan_count' => (int) ($total->plan_count ?? 0),
            ],
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
        ]);
    }

    public function export(Request $request)
    {
        [$user, $start, $end] = $this->context($request);
        $type = $request->query('type') === 'recharge' ? 'recharge' : 'usage';

        if ($type === 'recharge') {
            return $this->exportRecharges($user, $start, $end);
        }

        $query = RelayLog::query()
            ->where('user_id', $user->id)
            ->where('created_at', '>=', $start)
            ->where('created_at', '<=', $end)
            ->with('token')
            ->orderByDesc('id');

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['时间', '模型', '令牌', '输入 Token', '输出 Token', '总 Token', '调用价值', '实扣余额', '实扣套餐余额', '实扣额度', '耗时 ms', '状态']);
            $query->chunk(300, function ($logs) use ($out) {
                foreach ($logs as $log) {
                    fputcsv($out, [
                        $log->created_at?->toDateTimeString(),
                        $log->model,
                        $log->token?->name,
                        $log->prompt_tokens,
                        $log->completion_tokens,
                        $log->total_tokens,
                        $log->quota,
                        $log->quota_charged,
                        $log->token_quota,
                        $log->points_charged,
                        $log->latency_ms,
                        $log->status < 400 ? '成功' : '失败',
                    ]);
                }
            });
            fclose($out);
        }, 'zz-billing-usage-'.date('Ymd-His').'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function exportRecharges($user, Carbon $start, Carbon $end)
    {
        $query = PaymentOrder::query()
            ->where('user_id', $user->id)
            ->where('status', 'delivered')
            ->where('created_at', '>=', $start)
            ->where('created_at', '<=', $end)
            ->orderByDesc('id');

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['订单号', '币种', '充值金额', '实付人民币', '到账额度', '支付方式', '创建时间', '支付时间']);
            $query->chunk(300, function ($orders) use ($out) {
                foreach ($orders as $order) {
                    fputcsv($out, [
                        $order->order_no,
                        $order->currency ?: 'CNY',
                        number_format((float) $order->amount, 2, '.', ''),
                        number_format($order->payableAmount(), 2, '.', ''),
                        $order->quota,
                        ['alipay' => '支付宝', 'wxpay' => '微信支付', 'qqpay' => 'QQ 钱包', 'bank' => '网银'][$order->pay_type] ?? $order->pay_type,
                        $order->created_at?->toDateTimeString(),
                        $order->paid_at?->toDateTimeString(),
                    ]);
                }
            });
            fclose($out);
        }, 'zz-billing-recharge-'.date('Ymd-His').'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function context(Request $request): array
    {
        $user = $request->attributes->get('auth_user');
        $start = $request->filled('start') ? Carbon::parse($request->query('start'))->startOfDay() : Carbon::now()->startOfMonth();
        $end = $request->filled('end') ? Carbon::parse($request->query('end'))->endOfDay() : Carbon::now()->endOfDay();

        if ($start->gt($end)) {
            [$start, $end] = [$end->copy()->startOfDay(), $start->copy()->endOfDay()];
        }
        if ($start->diffInDays($end) > 366) {
            $start = $end->copy()->subDays(366)->startOfDay();
        }

        return [$user, $start, $end];
    }
}
