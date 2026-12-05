<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Models\UserSubscription;
use App\Services\PaymentService;
use App\Services\SubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SubscriptionController extends Controller
{
    public function __construct(
        private readonly SubscriptionService $subscriptions,
        private readonly PaymentService $payment
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->attributes->get('auth_user');

        return response()->json([
            'data' => $this->subscriptions->plans()->map->toApiArray(),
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
                'pay_amount' => (float) $order->pay_amount,
                'quota' => $order->quota,
                'pay_url' => $this->payment->checkoutUrl($order),
            ],
        ], 201);
    }

    public function adminIndex(): JsonResponse
    {
        $plans = Plan::query()->orderBy('sort')->orderBy('id')->get();
        $activeUsers = UserSubscription::query()
            ->where('expires_at', '>', now())
            ->distinct('user_id')
            ->count('user_id');

        return response()->json([
            'data' => $plans->map->toApiArray(),
            'summary' => [
                'plan_count' => $plans->count(),
                'active_subscribers' => $activeUsers,
                'expiring_7d' => UserSubscription::query()
                    ->where('expires_at', '>', now())
                    ->where('expires_at', '<=', now()->addDays(7))
                    ->distinct('user_id')
                    ->count('user_id'),
            ],
            'expiring' => UserSubscription::query()
                ->with('user')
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
        ]);
    }

    public function adminUpdate(Request $request, Plan $plan): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:60'],
            'description' => ['nullable', 'string', 'max:255'],
            'price_cny' => ['sometimes', 'numeric', 'min:0', 'max:1000000'],
            'quota' => ['sometimes', 'integer', 'min:0'],
            'duration_days' => ['sometimes', 'integer', 'min:1', 'max:3650'],
            'features' => ['nullable'],
            'status' => ['sometimes', 'boolean'],
            'sort' => ['sometimes', 'integer', 'min:0'],
        ]);

        if (array_key_exists('features', $data)) {
            $features = $data['features'];
            $data['features'] = is_array($features)
                ? json_encode(array_values(array_filter($features, 'is_string')), JSON_UNESCAPED_UNICODE)
                : (string) $features;
        }

        $plan->fill($data)->save();

        return response()->json(['data' => $plan->fresh()->toApiArray(), 'message' => '套餐已更新']);
    }
}
