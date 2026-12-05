<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PaymentOrder;
use App\Models\TokenGrant;
use App\Models\UserSubscription;
use App\Services\PaymentService;
use App\Services\TokenGrantService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class PaymentController extends Controller
{
    public function __construct(private readonly PaymentService $payment)
    {
    }

    public function options(): JsonResponse
    {
        return response()->json([
            'data' => [
                'enabled' => $this->payment->enabled(),
                'min' => $this->payment->minAmount(),
                'max' => $this->payment->maxAmount(),
                'quota_per_cny' => $this->payment->quotaPerCny(),
                'type' => $this->payment->payType(),
                'methods' => $this->payment->methods(),
                'currencies' => $this->payment->currencies(),
                'currency' => $this->payment->defaultCurrency(),
                'usd_rate' => $this->payment->usdRate(),
                'quota_per_usd' => \App\Models\Setting::quotaPerUsd(),
                'presets' => [10, 30, 50, 100, 200, 500],
            ],
        ]);
    }

    public function create(Request $request): JsonResponse
    {
        if (! $this->payment->enabled()) {
            return response()->json(['message' => '在线充值暂未开启'], 422);
        }

        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01', 'max:1000000'],
            'pay_type' => ['nullable', 'in:alipay,wxpay,qqpay,bank'],
            'currency' => ['nullable', 'in:CNY,USD'],
            'wallet' => ['nullable', 'in:balance,points'],
        ]);

        try {
            $order = $this->payment->createOrder($request->user(), (float) $data['amount'], $data['pay_type'] ?? null, $data['currency'] ?? null, $data['wallet'] ?? 'balance');
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'data' => [
                'id' => $order->id,
                'order_no' => $order->order_no,
                'amount' => (float) $order->amount,
                'currency' => $order->currency,
                'pay_amount' => (float) $order->pay_amount,
                'exchange_rate' => (float) $order->exchange_rate,
                'quota' => $order->quota,
                'points_amount' => (int) $order->points_amount,
                'order_type' => $order->order_type,
                'status' => $order->status,
                'pay_url' => $this->payment->checkoutUrl($order),
            ],
        ], 201);
    }

    public function orders(Request $request): JsonResponse
    {
        $orders = PaymentOrder::query()
            ->where('user_id', $request->user()->id)
            ->latest('id')
            ->limit(50)
            ->get()
            ->map(function (PaymentOrder $order) {
                $data = $order->toAdminArray();
                $data['pay_url'] = $this->payment->checkoutUrl($order);
                return $data;
            });

        return response()->json(['data' => $orders]);
    }

    public function adminOrders(Request $request): JsonResponse
    {
        $orders = $this->adminOrderQuery($request)->paginate(30);
        $orders->getCollection()->transform(fn (PaymentOrder $order) => $order->toAdminArray());

        return response()->json($orders);
    }

    public function adminSummary(): JsonResponse
    {
        $today = Carbon::today();

        return response()->json([
            'data' => [
                'today_revenue' => (float) PaymentOrder::query()
                    ->where('status', 'delivered')
                    ->where('delivered_at', '>=', $today)
                    ->sum('pay_amount'),
                'today_orders' => PaymentOrder::query()
                    ->where('status', 'delivered')
                    ->where('delivered_at', '>=', $today)
                    ->count(),
                'pending_orders' => PaymentOrder::query()->where('status', 'pending')->count(),
                'total_orders' => PaymentOrder::query()->count(),
                'total_revenue' => (float) PaymentOrder::query()->where('status', 'delivered')->sum('pay_amount'),
            ],
        ]);
    }

    public function exportAdminOrders(Request $request)
    {
        $query = $this->adminOrderQuery($request);

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['订单号', '用户', '币种', '充值金额', '实付人民币', '到账额度', '状态', '支付方式', '网关流水号', '创建时间', '支付时间', '到账时间']);
            $query->chunk(300, function ($orders) use ($out) {
                foreach ($orders as $order) {
                    $status = ['pending' => '待支付', 'paid' => '已支付', 'delivered' => '已到账', 'closed' => '已关闭'][$order->status] ?? $order->status;
                    $method = ['alipay' => '支付宝', 'wxpay' => '微信支付', 'qqpay' => 'QQ 钱包', 'bank' => '网银'][$order->pay_type] ?? $order->pay_type;
                    fputcsv($out, [
                        $order->order_no,
                        $order->user?->username,
                        $order->currency ?: 'CNY',
                        number_format((float) $order->amount, 2, '.', ''),
                        number_format($order->payableAmount(), 2, '.', ''),
                        $order->quota,
                        $status,
                        $method,
                        $order->trade_no,
                        $order->created_at?->toDateTimeString(),
                        $order->paid_at?->toDateTimeString(),
                        $order->delivered_at?->toDateTimeString(),
                    ]);
                }
            });
            fclose($out);
        }, 'zz-relay-orders-'.date('Ymd-His').'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function adminOrderQuery(Request $request)
    {
        $query = PaymentOrder::query()->with('user')->latest('id');

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('order_no', 'like', "%{$search}%")
                    ->orWhere('trade_no', 'like', "%{$search}%")
                    ->orWhereHas('user', fn ($u) => $u->where('username', 'like', "%{$search}%"));
            });
        }
        if ($status = trim((string) $request->query('status', ''))) {
            $query->where('status', $status);
        }

        return $query;
    }

    public function adminSettings(): JsonResponse
    {
        return response()->json(['data' => $this->payment->adminSettings()]);
    }

    public function saveSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'enabled' => ['nullable', 'boolean'],
            'gateway' => ['required', 'string', 'max:255'],
            'pid' => ['nullable', 'string', 'max:80'],
            'key' => ['nullable', 'string', 'max:255'],
            'type' => ['required', 'in:alipay,wxpay,qqpay,bank'],
            'methods' => ['nullable', 'array'],
            'methods.*' => ['in:alipay,wxpay,qqpay,bank'],
            'currencies' => ['nullable', 'array'],
            'currencies.*' => ['in:CNY,USD'],
            'usd_rate' => ['required', 'numeric', 'min:0.01', 'max:100'],
            'quota_per_cny' => ['required', 'integer', 'min:1'],
            'min' => ['required', 'numeric', 'min:1'],
            'max' => ['required', 'numeric', 'min:0.01'],
            'shop_name' => ['nullable', 'string', 'max:80'],
            'notify_url' => ['nullable', 'string', 'max:255'],
            'return_url' => ['nullable', 'string', 'max:255'],
        ]);

        if ((float) $data['max'] < (float) $data['min']) {
            return response()->json(['message' => '最大金额不能小于最小金额'], 422);
        }

        $this->payment->saveAdmin($data);

        return response()->json(['message' => '支付配置已保存', 'data' => $this->payment->adminSettings()]);
    }

    public function notify(Request $request): \Illuminate\Http\Response
    {
        $this->payment->log('notify', [
            'ip' => $request->ip(),
            'post' => $request->post(),
        ]);

        if ($request->isMethod('post')) {
            $orderNo = (string) $request->input('out_trade_no', '');
            if ($orderNo === '') {
                return response('fail', 200)->header('Content-Type', 'text/plain');
            }

            $status = strtoupper((string) $request->input('trade_status', 'TRADE_SUCCESS'));
            if ($status !== 'TRADE_SUCCESS' && $status !== 'SUCCESS') {
                // 非成功状态也回 success，避免网关无限重试。
                return response('success', 200)->header('Content-Type', 'text/plain');
            }

            $result = $this->payment->markPaid($orderNo, $request->post(), isset($request->post()['money']) ? (float) $request->post()['money'] : null);

            return response($result['ok'] ? 'success' : 'fail', 200)->header('Content-Type', 'text/plain');
        }

        return response('method not allowed', 405)->header('Content-Type', 'text/plain');
    }

    public function checkout(string $orderNo, Request $request)
    {
        $order = PaymentOrder::query()->where('order_no', $orderNo)->firstOrFail();
        if (! hash_equals((string) $order->pay_token, (string) $request->query('token', ''))) {
            abort(403, '支付链接无效');
        }

        return view('payment.checkout', [
            'order' => $order,
            'action' => $this->payment->gateway().'/submit.php',
            'params' => $this->payment->checkoutParams($order),
        ]);
    }

    public function returnPage(Request $request)
    {
        $params = $request->query();
        $orderNo = (string) ($params['out_trade_no'] ?? '');
        $order = $orderNo !== '' ? PaymentOrder::query()->where('order_no', $orderNo)->first() : null;

        // 易支付同步跳转本身带签名。本地/内网环境收不到异步通知时，
        // 用同步返回补一次验签入账，避免用户已付款但页面一直显示“等待确认”。
        if ($order && $order->status !== 'delivered') {
            $status = strtoupper((string) ($params['trade_status'] ?? ''));
            if ($status === 'TRADE_SUCCESS' || $status === 'SUCCESS') {
                $result = $this->payment->markPaid(
                    $orderNo,
                    $params,
                    isset($params['money']) ? (float) $params['money'] : null
                );
                $this->payment->log('return', [
                    'ip' => $request->ip(),
                    'order_no' => $orderNo,
                    'trade_no' => (string) ($params['trade_no'] ?? ''),
                    'result' => $result['code'],
                ]);
                $order = $order->fresh();
            }
        }

        $planSubscription = null;
        $planGrant = null;

        if ($order && $order->status === 'delivered' && $order->order_type === 'plan') {
            $planSubscription = UserSubscription::query()
                ->where('user_id', $order->user_id)
                ->where('plan_id', $order->plan_id)
                ->where('status', 'active')
                ->where('expires_at', '>', now())
                ->orderByDesc('expires_at')
                ->first();

            if ($planSubscription) {
                app(TokenGrantService::class)->reconcile($planSubscription);
            }

            $planGrant = TokenGrant::query()
                ->where('source_id', $order->id)
                ->whereIn('source', ['plan', 'renew', 'upgrade', 'reconcile'])
                ->orderByDesc('id')
                ->first();
        }

        return view('payment.return', [
            'order' => $order,
            'planSubscription' => $planSubscription,
            'planGrant' => $planGrant,
        ]);
    }

    public function simulate(PaymentOrder $order): JsonResponse
    {
        if ($order->status === 'delivered') {
            return response()->json(['message' => '订单已到账', 'data' => $order->toAdminArray()]);
        }

        $result = $this->payment->markPaid($order->order_no, [], $order->payableAmount(), true, true);
        if (! $result['ok']) {
            return response()->json(['message' => '补单失败：'.$result['code']], 422);
        }

        return response()->json(['message' => '已补单到账', 'data' => $order->fresh()->toAdminArray()]);
    }
}
