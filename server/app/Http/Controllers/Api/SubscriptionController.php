<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Models\User;
use App\Models\UserSubscription;
use App\Services\PaymentService;
use App\Services\SubscriptionAuditService;
use App\Services\SubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class SubscriptionController extends Controller
{
    public function __construct(
        private readonly SubscriptionService $subscriptions,
        private readonly PaymentService $payment,
        private readonly SubscriptionAuditService $audit
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->attributes->get('auth_user');

        return response()->json([
            'data' => $this->subscriptions->plans()->map(function (Plan $plan) use ($user) {
                return array_merge($plan->toApiArray(), [
                    'change' => $this->subscriptions->previewChange($user, $plan),
                ]);
            }),
            'subscription' => $this->subscriptions->summary($user),
            'payment' => [
                'enabled' => $this->payment->enabled(),
                'methods' => $this->payment->methods(),
                'type' => $this->payment->payType(),
            ],
        ]);
    }

    public function purchase(Request $request, Plan $plan): JsonResponse
    {
        $user = $request->attributes->get('auth_user');
        $data = $request->validate([
            'pay_type' => ['nullable', 'in:alipay,wxpay,qqpay,bank'],
        ]);

        try {
            $order = $this->payment->createPlanOrder($user, $plan, $data['pay_type'] ?? null);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'data' => [
                'order_no' => $order->order_no,
                'plan_name' => $order->plan_name,
                'pay_amount' => $order->payableAmount(),
                'credit_cny' => (float) $order->credit_cny,
                'token_quota' => (int) $order->token_quota,
                'quota' => (int) $order->quota,
                'change_type' => $order->change_type,
                'delivered' => $order->status === 'delivered',
                'pay_url' => $order->status === 'delivered' ? null : $this->payment->checkoutUrl($order),
                'message' => $order->status === 'delivered' ? '抵扣后无需支付，套餐已生效' : null,
            ],
        ], 201);
    }

    public function adminIndex(): JsonResponse
    {
        $plans = Plan::query()->orderBy('sort')->orderBy('id')->get();
        $activeUsers = UserSubscription::query()
            ->where('status', 'active')
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where('expires_at', '>', now())
            ->distinct('user_id')
            ->count('user_id');

        return response()->json([
            'data' => $plans->map->toApiArray(),
            'summary' => [
                'plan_count' => $plans->count(),
                'active_subscribers' => $activeUsers,
                'queued_subscribers' => UserSubscription::query()
                    ->where('status', 'active')
                    ->where('starts_at', '>', now())
                    ->where('expires_at', '>', now())
                    ->distinct('user_id')
                    ->count('user_id'),
                'expiring_7d' => UserSubscription::query()
                    ->where('status', 'active')
                    ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
                    ->where('expires_at', '>', now())
                    ->where('expires_at', '<=', now()->addDays(7))
                    ->distinct('user_id')
                    ->count('user_id'),
            ],
            'expiring' => UserSubscription::query()
                ->with('user')
                ->where('status', 'active')
                ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
                ->where('expires_at', '>', now())
                ->where('expires_at', '<=', now()->addDays(7))
                ->orderBy('expires_at')
                ->limit(50)
                ->get()
                ->map(fn ($subscription) => [
                    'id' => $subscription->id,
                    'username' => $subscription->user?->username,
                    'plan_name' => $subscription->plan_name,
                    'expires_at' => $subscription->expires_at?->toDateTimeString(),
                    'days_left' => $subscription->daysLeft(),
                ]),
            'audit' => $this->audit->summary(),
        ]);
    }

    public function adminUpdate(Request $request, Plan $plan): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:60'],
            'description' => ['nullable', 'string', 'max:255'],
            'price_cny' => ['sometimes', 'numeric', 'min:0', 'max:1000000'],
            'quota' => ['sometimes', 'integer', 'min:0'],
            'token_quota' => ['sometimes', 'integer', 'min:0'],
            'duration_days' => ['sometimes', 'integer', 'min:1', 'max:3650'],
            'features' => ['nullable'],
            'status' => ['sometimes', 'boolean'],
            'sort' => ['sometimes', 'integer', 'min:0'],
            'card_theme' => ['sometimes', 'in:white,blue,gold,red'],
            'card_effect' => ['sometimes', 'in:none,sand'],
        ]);

        if (array_key_exists('features', $data)) {
            $data['features'] = $this->normalizeFeatures($data['features']);
        }

        $plan->fill($data)->save();

        return response()->json(['data' => $plan->fresh()->toApiArray(), 'message' => '套餐已更新']);
    }

    public function adminStore(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'code' => ['nullable', 'string', 'max:30', 'regex:/^[a-z0-9][a-z0-9_-]*$/', 'unique:plans,code'],
            'description' => ['nullable', 'string', 'max:255'],
            'price_cny' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'quota' => ['nullable', 'integer', 'min:0'],
            'token_quota' => ['nullable', 'integer', 'min:0'],
            'duration_days' => ['required', 'integer', 'min:1', 'max:3650'],
            'features' => ['nullable'],
            'status' => ['nullable', 'boolean'],
            'sort' => ['nullable', 'integer', 'min:0'],
            'card_theme' => ['nullable', 'in:white,blue,gold,red'],
            'card_effect' => ['nullable', 'in:none,sand'],
        ]);

        $code = trim((string) ($data['code'] ?? ''));
        if ($code === '') {
            do {
                $code = 'custom-'.Str::lower(Str::random(8));
            } while (Plan::query()->where('code', $code)->exists());
        }

        $plan = Plan::query()->create([
            'code' => $code,
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'price_cny' => $data['price_cny'],
            'quota' => $data['quota'] ?? 0,
            'token_quota' => $data['token_quota'] ?? ($data['quota'] ?? 0),
            'duration_days' => $data['duration_days'],
            'features' => $this->normalizeFeatures($data['features'] ?? []),
            'status' => $data['status'] ?? true,
            'sort' => $data['sort'] ?? 0,
            'card_theme' => $data['card_theme'] ?? 'white',
            'card_effect' => $data['card_effect'] ?? 'none',
        ]);

        return response()->json(['data' => $plan->toApiArray(), 'message' => '套餐已创建'], 201);
    }

    public function adminGrant(Request $request, Plan $plan): JsonResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'token_quota' => ['nullable', 'integer', 'min:0'],
            'quota' => ['nullable', 'integer', 'min:0'],
        ]);

        $user = User::query()->findOrFail($data['user_id']);

        try {
            $subscription = $this->subscriptions->grant(
                $user,
                $plan,
                (int) ($data['days'] ?? $plan->duration_days),
                array_key_exists('token_quota', $data)
                    ? (int) $data['token_quota']
                    : (array_key_exists('quota', $data) ? (int) $data['quota'] : null)
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'data' => $subscription->toApiArray(),
            'user' => [
                'id' => $user->id,
                'username' => $user->username,
                'quota' => (int) $user->fresh()->quota,
                'token_balance' => $user->fresh()->tokenBalance(),
            ],
            'message' => '套餐已发放',
        ], 201);
    }

    private function normalizeFeatures($features): string
    {
        if (is_array($features)) {
            return json_encode(array_values(array_filter($features, 'is_string')), JSON_UNESCAPED_UNICODE);
        }

        return (string) $features;
    }
}
