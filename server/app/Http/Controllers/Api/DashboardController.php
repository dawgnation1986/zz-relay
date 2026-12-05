<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\Channel;
use App\Models\InvoiceRequest;
use App\Models\ModelPrice;
use App\Models\PaymentOrder;
use App\Models\RelayLog;
use App\Models\Setting;
use App\Models\Token;
use App\Models\User;
use App\Services\BalanceAlertService;
use App\Services\SiteHealthService;
use App\Services\SubscriptionAuditService;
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

        $totals = (clone $base)->selectRaw('COUNT(*) as requests, COALESCE(SUM(quota),0) as quota, COALESCE(SUM(quota_charged),0) as quota_charged, COALESCE(SUM(token_quota),0) as token_quota, COALESCE(SUM(points_charged),0) as points_charged, COALESCE(SUM(total_tokens),0) as tokens')->first();
        $today = (clone $base)->where('created_at', '>=', Carbon::today())->selectRaw('COUNT(*) as requests, COALESCE(SUM(quota),0) as quota, COALESCE(SUM(quota_charged),0) as quota_charged, COALESCE(SUM(token_quota),0) as token_quota, COALESCE(SUM(points_charged),0) as points_charged, COALESCE(SUM(total_tokens),0) as tokens')->first();

        $seriesRows = (clone $base)
            ->where('created_at', '>=', $start)
            ->selectRaw('DATE(created_at) as d, COUNT(*) as requests, COALESCE(SUM(quota),0) as quota, COALESCE(SUM(quota_charged),0) as quota_charged, COALESCE(SUM(token_quota),0) as token_quota, COALESCE(SUM(points_charged),0) as points_charged, COALESCE(SUM(total_tokens),0) as tokens')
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
                'quota_charged' => (int) ($row->quota_charged ?? 0),
                'token_quota' => (int) ($row->token_quota ?? 0),
                'points_charged' => (int) ($row->points_charged ?? 0),
                'tokens' => (int) ($row->tokens ?? 0),
            ];
        }

        $models = (clone $base)
            ->where('created_at', '>=', $start)
            ->selectRaw('model, COUNT(*) as requests, COALESCE(SUM(quota),0) as quota, COALESCE(SUM(quota_charged),0) as quota_charged')
            ->groupBy('model')
            ->orderByDesc('requests')
            ->limit(8)
            ->get()
            ->map(fn ($row) => ['model' => $row->model, 'requests' => (int) $row->requests, 'quota' => (int) $row->quota, 'quota_charged' => (int) $row->quota_charged]);

        $recent = (clone $base)->orderByDesc('id')->limit(10)->get()->map->toApiArray();

        return response()->json([
            'user' => $user->toPublicArray(),
            'total_requests' => (int) ($totals->requests ?? 0),
            'total_quota' => (int) ($totals->quota ?? 0),
            'total_quota_charged' => (int) ($totals->quota_charged ?? 0),
            'total_token_quota' => (int) ($totals->token_quota ?? 0),
            'total_points_charged' => (int) ($totals->points_charged ?? 0),
            'total_tokens' => (int) ($totals->tokens ?? 0),
            'today' => [
                'requests' => (int) ($today->requests ?? 0),
                'quota' => (int) ($today->quota ?? 0),
                'quota_charged' => (int) ($today->quota_charged ?? 0),
                'token_quota' => (int) ($today->token_quota ?? 0),
                'points_charged' => (int) ($today->points_charged ?? 0),
                'tokens' => (int) ($today->tokens ?? 0),
            ],
            'series' => $series,
            'models' => $models,
            'recent' => $recent,
            'token_count' => Token::query()->where('user_id', $user->id)->count(),
            'quota_per_usd' => Setting::quotaPerUsd(),
            'quota_per_cny' => max(1, (int) Setting::get('payment_quota_per_cny', 70000)),
            'wallet' => [
                'balance' => (int) $user->quota,
                'points' => (int) $user->points,
                'plan_balance' => $user->tokenBalance(),
                'billing_priority' => $user->primaryBillingSource() === 'points' ? 'points' : 'balance',
                'billing_order' => $user->billingOrder(),
            ],
        ]);
    }

    public function admin(Request $request, BalanceAlertService $balances, SiteHealthService $siteHealth, SubscriptionAuditService $subscriptionAudit): JsonResponse
    {
        $start = Carbon::today()->subDays(6);
        $base = RelayLog::query();

        $totals = (clone $base)->selectRaw('COUNT(*) as requests, COALESCE(SUM(quota),0) as quota, COALESCE(SUM(quota_charged),0) as quota_charged, COALESCE(SUM(token_quota),0) as token_quota, COALESCE(SUM(points_charged),0) as points_charged, COALESCE(SUM(total_tokens),0) as tokens')->first();
        $today = (clone $base)->where('created_at', '>=', Carbon::today())->selectRaw('COUNT(*) as requests, COALESCE(SUM(quota),0) as quota, COALESCE(SUM(quota_charged),0) as quota_charged, COALESCE(SUM(token_quota),0) as token_quota, COALESCE(SUM(points_charged),0) as points_charged, COALESCE(SUM(total_tokens),0) as tokens')->first();

        $seriesRows = (clone $base)
            ->where('created_at', '>=', $start)
            ->selectRaw('DATE(created_at) as d, COUNT(*) as requests, COALESCE(SUM(quota),0) as quota, COALESCE(SUM(quota_charged),0) as quota_charged, COALESCE(SUM(token_quota),0) as token_quota, COALESCE(SUM(points_charged),0) as points_charged, COALESCE(SUM(total_tokens),0) as tokens')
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
                'quota_charged' => (int) ($row->quota_charged ?? 0),
                'token_quota' => (int) ($row->token_quota ?? 0),
                'points_charged' => (int) ($row->points_charged ?? 0),
                'tokens' => (int) ($row->tokens ?? 0),
            ];
        }

        $models = (clone $base)
            ->where('created_at', '>=', $start)
            ->selectRaw('model, COUNT(*) as requests, COALESCE(SUM(quota),0) as quota, COALESCE(SUM(quota_charged),0) as quota_charged')
            ->groupBy('model')
            ->orderByDesc('requests')
            ->limit(8)
            ->get()
            ->map(fn ($row) => ['model' => $row->model, 'requests' => (int) $row->requests, 'quota' => (int) $row->quota, 'quota_charged' => (int) $row->quota_charged]);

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
        $subscriptionAuditSummary = $subscriptionAudit->summary();

        $pendingInvoiceQuery = InvoiceRequest::query()->with(['user', 'order'])->where('status', 'pending');
        $pendingInvoiceCount = (clone $pendingInvoiceQuery)->count();
        $pendingEventItems = [];

        foreach ((clone $pendingInvoiceQuery)->latest('id')->limit(10)->get() as $invoice) {
            $pendingEventItems[] = [
                'id' => 'invoice-'.$invoice->id,
                'type' => 'invoice',
                'level' => 'warning',
                'title' => '发票申请：'.$invoice->title,
                'description' => trim(($invoice->order?->order_no ?: '订单 #'.$invoice->payment_order_id).' · '.($invoice->user?->username ?: '用户').' · ¥'.number_format((float) $invoice->amount, 2)),
                'count' => 1,
                'path' => '/admin-invoices',
                'action' => '去开票',
            ];
        }

        $balanceIssueCount = (int) ($balanceSummary['low_count'] ?? 0) + (int) ($balanceSummary['expired_count'] ?? 0);
        $balanceIssueNames = collect($balanceSummary['channels'] ?? [])
            ->filter(fn ($channel) => ! empty($channel['low']) || ! empty($channel['expired']))
            ->pluck('name')
            ->filter()
            ->take(3)
            ->implode('、');

        if ($pendingOrders > 0) {
            $pendingEventItems[] = [
                'id' => 'orders',
                'type' => 'payment',
                'level' => 'primary',
                'title' => '待支付充值订单',
                'description' => '共有 '.$pendingOrders.' 笔订单等待支付或补单',
                'count' => (int) $pendingOrders,
                'path' => '/payments',
                'action' => '查看订单',
            ];
        }

        if ((int) $subscriptionAuditSummary['count'] > 0) {
            $firstIssue = $subscriptionAuditSummary['items'][0] ?? null;
            $pendingEventItems[] = [
                'id' => 'subscription-audit',
                'type' => 'subscription',
                'level' => 'danger',
                'title' => '套餐发放异常',
                'description' => $firstIssue
                    ? $firstIssue['order_no'].' · '.($firstIssue['username'] ?: '用户').' · '.$firstIssue['message']
                    : '有已支付套餐订单没有生效发放',
                'count' => (int) $subscriptionAuditSummary['count'],
                'path' => '/admin-plans',
                'action' => '查看套餐',
            ];
        }

        if ($balanceIssueCount > 0) {
            $pendingEventItems[] = [
                'id' => 'balances',
                'type' => 'balance',
                'level' => 'danger',
                'title' => '渠道余额需要处理',
                'description' => ($balanceIssueNames ?: '部分渠道').' 余额不足或已过期',
                'count' => $balanceIssueCount,
                'path' => '/balances',
                'action' => '查看余额',
            ];
        }

        $draftAnnouncementCount = Announcement::query()->where('status', false)->count();
        if ($draftAnnouncementCount > 0) {
            $pendingEventItems[] = [
                'id' => 'announcements',
                'type' => 'announcement',
                'level' => 'info',
                'title' => '公告尚未发布',
                'description' => '共有 '.$draftAnnouncementCount.' 条公告处于关闭状态',
                'count' => $draftAnnouncementCount,
                'path' => '/admin-announcements',
                'action' => '管理公告',
            ];
        }

        $pendingEventCount = $pendingInvoiceCount + (int) $pendingOrders + $balanceIssueCount + $draftAnnouncementCount + (int) $subscriptionAuditSummary['count'];
        $pendingSummary = collect([
            $pendingInvoiceCount > 0 ? '发票 '.$pendingInvoiceCount : null,
            $pendingOrders > 0 ? '充值 '.$pendingOrders : null,
            $balanceIssueCount > 0 ? '余额 '.$balanceIssueCount : null,
            $draftAnnouncementCount > 0 ? '公告 '.$draftAnnouncementCount : null,
            (int) $subscriptionAuditSummary['count'] > 0 ? '套餐异常 '.$subscriptionAuditSummary['count'] : null,
        ])->filter()->implode(' · ');

        $pendingEvents = [
            'count' => $pendingEventCount,
            'summary' => $pendingSummary ?: '当前没有待处理事项',
            'items' => $pendingEventItems,
        ];

        return response()->json([
            'users' => User::query()->count(),
            'channel_count' => Channel::query()->where('status', true)->count(),
            'balance_summary' => $balanceSummary,
            'health' => $siteReport['health'],
            'warnings' => $siteReport['warnings'],
            'errors' => $siteReport['errors'],
            'total_requests' => (int) ($totals->requests ?? 0),
            'total_quota' => (int) ($totals->quota ?? 0),
            'total_quota_charged' => (int) ($totals->quota_charged ?? 0),
            'total_token_quota' => (int) ($totals->token_quota ?? 0),
            'total_points_charged' => (int) ($totals->points_charged ?? 0),
            'total_tokens' => (int) ($totals->tokens ?? 0),
            'today' => [
                'requests' => (int) ($today->requests ?? 0),
                'quota' => (int) ($today->quota ?? 0),
                'quota_charged' => (int) ($today->quota_charged ?? 0),
                'token_quota' => (int) ($today->token_quota ?? 0),
                'points_charged' => (int) ($today->points_charged ?? 0),
                'tokens' => (int) ($today->tokens ?? 0),
            ],
            'today_revenue' => $todayRevenue,
            'today_orders' => $todayOrders,
            'pending_orders' => $pendingOrders,
            'pending_events' => $pendingEvents,
            'subscription_audit' => $subscriptionAuditSummary,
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
