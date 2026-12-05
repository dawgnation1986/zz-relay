<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PaymentOrder;
use App\Models\Plan;
use App\Models\PointTransaction;
use App\Models\Setting;
use App\Models\UserSubscription;
use App\Models\RelayLog;
use App\Models\Token;
use App\Models\TokenGrant;
use App\Models\User;
use App\Services\InviteService;
use App\Services\PointsService;
use App\Services\SubscriptionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = User::query()->withCount('tokens');

        if ($search = $request->query('search')) {
            $query->where(fn ($q) => $q->where('username', 'like', '%'.$search.'%')->orWhere('email', 'like', '%'.$search.'%'));
        }

        if ($request->filled('role')) {
            $query->where('role', $request->query('role'));
        }

        $paginator = $query->orderByDesc('id')->paginate((int) $request->query('per_page', 20));

        return response()->json([
            'data' => collect($paginator->items())->map(fn (User $user) => array_merge($user->toPublicArray(), [
                'tokens_count' => $user->tokens_count,
            ])),
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
        ]);
    }

    public function export(Request $request)
    {
        $query = User::query()->withCount('tokens');

        if ($search = $request->query('search')) {
            $query->where(fn ($q) => $q->where('username', 'like', '%'.$search.'%')->orWhere('email', 'like', '%'.$search.'%'));
        }

        if ($request->filled('role')) {
            $query->where('role', $request->query('role'));
        }

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['ID', '用户名', '邮箱', '角色', '分组', '余额额度', '已用额度', '令牌数', '状态', '注册时间']);
            $query->orderByDesc('id')->chunk(300, function ($users) use ($out) {
                foreach ($users as $user) {
                    fputcsv($out, [
                        $user->id,
                        $user->username,
                        $user->email,
                        $user->role === 'admin' ? '管理员' : '普通用户',
                        $user->group,
                        $user->quota,
                        $user->used_quota,
                        $user->tokens_count,
                        $user->status ? '启用' : '禁用',
                        $user->created_at?->toDateTimeString(),
                    ]);
                }
            });
            fclose($out);
        }, 'zz-relay-users-'.date('Ymd-His').'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'username' => ['required', 'string', 'min:3', 'max:24', 'regex:/^[A-Za-z0-9_\-]+$/', 'unique:users,username'],
            'email' => ['nullable', 'email', 'max:120', 'unique:users,email'],
            'password' => ['required', 'string', 'min:6', 'max:64'],
            'role' => ['required', Rule::in(['admin', 'user'])],
            'group' => ['nullable', 'string', 'max:40'],
            'quota' => ['nullable', 'integer', 'min:0'],
            'points' => ['nullable', 'integer', 'min:0'],
            'billing_priority' => ['nullable', Rule::in(['balance', 'points', 'token', 'quota'])],
            'status' => ['nullable', 'boolean'],
        ]);

        $user = User::query()->create([
            'username' => $data['username'],
            'email' => $data['email'] ?? null,
            'password' => $data['password'],
            'role' => $data['role'],
            'group' => $data['group'] ?? 'default',
            'quota' => (int) ($data['quota'] ?? 0),
            'points' => (int) ($data['points'] ?? 0),
            'billing_priority' => in_array(($data['billing_priority'] ?? 'balance'), ['points'], true) ? 'points' : 'balance',
            'status' => $data['status'] ?? true,
            'invite_code' => InviteService::uniqueCode(),
        ]);

        return response()->json(['data' => $user->toPublicArray(), 'message' => '用户已创建'], 201);
    }

    public function show(User $user): JsonResponse
    {
        $start = Carbon::today()->subDays(6);
        $base = RelayLog::query()->where('user_id', $user->id);

        $totals = (clone $base)
            ->selectRaw('COUNT(*) as requests, COALESCE(SUM(quota),0) as quota, COALESCE(SUM(quota_charged),0) as quota_charged, COALESCE(SUM(points_charged),0) as points_charged, COALESCE(SUM(total_tokens),0) as tokens')
            ->first();
        $todayStart = Carbon::today();
        $today = (clone $base)
            ->where('created_at', '>=', $todayStart)
            ->selectRaw('COUNT(*) as requests, COALESCE(SUM(quota),0) as quota, COALESCE(SUM(quota_charged),0) as quota_charged, COALESCE(SUM(points_charged),0) as points_charged, COALESCE(SUM(total_tokens),0) as tokens')
            ->first();

        $seriesRows = (clone $base)
            ->where('created_at', '>=', $start)
            ->selectRaw('DATE(created_at) as d, COUNT(*) as requests, COALESCE(SUM(quota),0) as quota, COALESCE(SUM(quota_charged),0) as quota_charged, COALESCE(SUM(points_charged),0) as points_charged, COALESCE(SUM(total_tokens),0) as tokens')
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
            ->map(fn ($row) => [
                'model' => $row->model,
                'requests' => (int) $row->requests,
                'quota' => (int) $row->quota,
                'quota_charged' => (int) $row->quota_charged,
                'points_charged' => (int) $row->points_charged,
            ]);

        $recent = (clone $base)->with(['channel', 'token'])->orderByDesc('id')->limit(10)->get()->map->toApiArray();

        $tokens = Token::query()
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->limit(30)
            ->get()
            ->map(fn (Token $token) => [
                'id' => $token->id,
                'name' => $token->name,
                'key' => $this->maskKey((string) $token->key),
                'quota_limit' => $token->unlimited ? null : $token->quota_limit,
                'used_quota' => $token->used_quota,
                'unlimited' => $token->unlimited,
                'status' => $token->status,
                'expires_at' => $token->expires_at?->toDateTimeString(),
                'last_used_at' => $token->last_used_at?->toDateTimeString(),
                'created_at' => $token->created_at?->toDateTimeString(),
            ]);

        $orders = PaymentOrder::query()
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->map->toAdminArray();

        $subscriptions = UserSubscription::query()
            ->with('plan')
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->get()
            ->map(fn (UserSubscription $subscription) => array_merge($subscription->toApiArray(), [
                'plan_code' => $subscription->plan?->code,
                'plan_sort' => $subscription->plan?->sort,
            ]));

        $pointTransactions = PointTransaction::query()
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->limit(30)
            ->get()
            ->map->toApiArray();

        $tokenGrants = TokenGrant::query()
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->limit(30)
            ->get()
            ->map(fn (TokenGrant $grant) => [
                'id' => $grant->id,
                'subscription_id' => $grant->subscription_id,
                'source' => $grant->source,
                'amount' => (int) $grant->amount,
                'remaining' => (int) $grant->remaining,
                'starts_at' => $grant->starts_at?->toDateTimeString(),
                'expires_at' => $grant->expires_at?->toDateTimeString(),
                'status' => $grant->expires_at && $grant->expires_at->isPast()
                    ? 'expired'
                    : ($grant->starts_at && $grant->starts_at->isFuture() ? 'queued' : 'active'),
                'created_at' => $grant->created_at?->toDateTimeString(),
            ]);

        $orderSummary = PaymentOrder::query()
            ->where('user_id', $user->id)
            ->selectRaw("COUNT(*) as count, COALESCE(SUM(amount),0) as amount, COALESCE(SUM(CASE WHEN status = 'delivered' THEN quota ELSE 0 END),0) as quota")
            ->first();

        return response()->json([
            'data' => array_merge($user->toPublicArray(), [
                'last_login_ip' => $user->last_login_ip,
                'stats' => [
                    'total_requests' => (int) ($totals->requests ?? 0),
                    'total_quota' => (int) ($totals->quota ?? 0),
                    'total_quota_charged' => (int) ($totals->quota_charged ?? 0),
                    'total_points_charged' => (int) ($totals->points_charged ?? 0),
                    'total_tokens' => (int) ($totals->tokens ?? 0),
                    'today' => [
                        'requests' => (int) ($today->requests ?? 0),
                        'quota' => (int) ($today->quota ?? 0),
                        'quota_charged' => (int) ($today->quota_charged ?? 0),
                        'points_charged' => (int) ($today->points_charged ?? 0),
                        'tokens' => (int) ($today->tokens ?? 0),
                    ],
                    'series' => $series,
                    'models' => $models,
                    'recent' => $recent,
                    'token_count' => Token::query()->where('user_id', $user->id)->count(),
                    'orders' => [
                        'count' => (int) ($orderSummary->count ?? 0),
                        'amount' => (float) ($orderSummary->amount ?? 0),
                        'quota' => (int) ($orderSummary->quota ?? 0),
                    ],
                ],
                'tokens' => $tokens,
                'orders' => $orders,
                'subscriptions' => $subscriptions,
                'token_grants' => $tokenGrants,
                'point_transactions' => $pointTransactions,
                'wallet' => [
                    'quota' => (int) $user->quota,
                    'balance' => (int) $user->quota,
                    'quota_per_usd' => Setting::quotaPerUsd(),
                    'quota_per_cny' => max(1, (int) Setting::get('payment_quota_per_cny', 70000)),
                    'points' => (int) $user->points,
                    'plan_balance' => $user->tokenBalance(),
                ],
            ]),
        ]);
    }

    private function maskKey(string $key): string
    {
        if ($key === '') {
            return '';
        }
        if (strlen($key) <= 12) {
            return substr($key, 0, 4).'****';
        }

        return substr($key, 0, 8).'****'.substr($key, -4);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        $data = $request->validate([
            'email' => ['nullable', 'email', 'max:120', Rule::unique('users', 'email')->ignore($user->id)],
            'password' => ['nullable', 'string', 'min:6', 'max:64'],
            'role' => ['nullable', Rule::in(['admin', 'user'])],
            'group' => ['nullable', 'string', 'max:40'],
            'quota' => ['nullable', 'integer', 'min:0'],
            'points' => ['nullable', 'integer', 'min:0'],
            'billing_priority' => ['nullable', Rule::in(['balance', 'points', 'token', 'quota'])],
            'status' => ['nullable', 'boolean'],
        ]);

        $me = $request->attributes->get('auth_user');

        if ($user->id === $me->id && isset($data['role']) && $data['role'] !== 'admin') {
            return response()->json(['message' => '不能取消自己的管理员身份'], 422);
        }

        if ($user->id === $me->id && isset($data['status']) && ! filter_var($data['status'], FILTER_VALIDATE_BOOLEAN)) {
            return response()->json(['message' => '不能禁用自己'], 422);
        }

        foreach (['email', 'password', 'role', 'group', 'quota', 'points'] as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== null) {
                $user->{$field} = $data[$field];
            }
        }

        if (array_key_exists('billing_priority', $data) && $data['billing_priority'] !== null) {
            $user->billing_priority = $data['billing_priority'] === 'points' ? 'points' : 'balance';
        }

        if (array_key_exists('status', $data) && $data['status'] !== null) {
            $user->status = filter_var($data['status'], FILTER_VALIDATE_BOOLEAN);
        }

        $user->save();

        return response()->json(['data' => $user->fresh()->toPublicArray(), 'message' => '用户已更新']);
    }

    public function destroy(Request $request, User $user): JsonResponse
    {
        $me = $request->attributes->get('auth_user');

        if ($user->id === $me->id) {
            return response()->json(['message' => '不能删除自己'], 422);
        }

        if ($user->isAdmin() && User::query()->where('role', 'admin')->count() <= 1) {
            return response()->json(['message' => '至少保留一名管理员'], 422);
        }

        $user->delete();

        return response()->json(['message' => '用户已删除']);
    }

    public function adjustQuota(Request $request, User $user): JsonResponse
    {
        $data = $request->validate([
            'delta' => ['required', 'integer'],
        ]);

        $quota = max(0, (int) $user->quota + (int) $data['delta']);
        $user->forceFill(['quota' => $quota])->save();

        return response()->json(['data' => $user->fresh()->toPublicArray(), 'message' => '额度已调整']);
    }

    public function adjustBalance(Request $request, User $user): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:-1000000', 'max:1000000'],
            'currency' => ['required', 'in:CNY,USD'],
            'remark' => ['nullable', 'string', 'max:100'],
        ]);

        $currency = strtoupper((string) $data['currency']);
        $rate = $currency === 'USD'
            ? max(1, (int) Setting::quotaPerUsd())
            : max(1, (int) Setting::get('payment_quota_per_cny', 70000));
        $delta = (int) round((float) $data['amount'] * $rate);
        $quota = (int) $user->quota + $delta;

        if ($quota < 0) {
            return response()->json(['message' => '扣减后余额不能为负数'], 422);
        }

        $user->forceFill(['quota' => $quota])->save();

        return response()->json([
            'data' => array_merge($user->fresh()->toPublicArray(), [
                'wallet' => [
                    'quota' => (int) $user->fresh()->quota,
                    'quota_per_usd' => Setting::quotaPerUsd(),
                    'quota_per_cny' => max(1, (int) Setting::get('payment_quota_per_cny', 70000)),
                ],
            ]),
            'message' => '余额已调整',
            'detail' => [
                'currency' => $currency,
                'amount' => (float) $data['amount'],
                'delta_quota' => $delta,
                'quota' => $quota,
            ],
        ]);
    }

    public function adjustPoints(Request $request, User $user, PointsService $points): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:-1000000000', 'max:1000000000'],
            'remark' => ['nullable', 'string', 'max:100'],
        ]);

        try {
            $points->grant($user, (int) $data['amount'], 'admin', $data['remark'] ?? '管理员调整', $request->attributes->get('auth_user')->id);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'data' => $user->fresh()->toPublicArray(),
            'message' => '奇点已调整',
        ]);
    }

    public function resetPassword(Request $request, User $user): JsonResponse
    {
        $data = $request->validate([
            'password' => ['required', 'string', 'min:6', 'max:64'],
        ]);

        $user->forceFill(['password' => $data['password']])->save();

        return response()->json(['message' => '密码已重置']);
    }

    public function grantSubscription(Request $request, User $user, SubscriptionService $subscriptions): JsonResponse
    {
        $data = $request->validate([
            'plan_id' => ['required', 'integer', 'exists:plans,id'],
            'days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'token_quota' => ['nullable', 'integer', 'min:0'],
        ]);

        $plan = Plan::query()->findOrFail($data['plan_id']);

        try {
            $subscription = $subscriptions->grant(
                $user,
                $plan,
                (int) ($data['days'] ?? $plan->duration_days),
                array_key_exists('token_quota', $data) ? (int) $data['token_quota'] : null
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'data' => $subscription->toApiArray(),
            'message' => '套餐已发放',
        ], 201);
    }

    public function cancelSubscription(Request $request, User $user, UserSubscription $subscription): JsonResponse
    {
        if ((int) $subscription->user_id !== (int) $user->id) {
            return response()->json(['message' => '订阅不属于该用户'], 422);
        }

        DB::transaction(function () use ($subscription) {
            $subscription->forceFill([
                'status' => 'cancelled',
                'expires_at' => now(),
                'superseded_at' => now(),
            ])->save();

            $subscription->tokenGrants()->update(['remaining' => 0]);
        });

        return response()->json(['message' => '订阅已取消']);
    }

    public function extendSubscription(Request $request, User $user, UserSubscription $subscription): JsonResponse
    {
        if ((int) $subscription->user_id !== (int) $user->id) {
            return response()->json(['message' => '订阅不属于该用户'], 422);
        }

        $data = $request->validate([
            'days' => ['required', 'integer', 'min:1', 'max:3650'],
        ]);

        $base = $subscription->expires_at && $subscription->expires_at->isFuture()
            ? $subscription->expires_at->copy()
            : now();
        $subscription->forceFill([
            'status' => 'active',
            'expires_at' => $base->addDays((int) $data['days']),
        ])->save();

        app(\App\Services\TokenGrantService::class)->reconcile($subscription->fresh());

        return response()->json([
            'data' => $subscription->fresh()->toApiArray(),
            'message' => '订阅已续期',
        ]);
    }

}
