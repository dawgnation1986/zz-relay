<?php

namespace App\Services;

use App\Models\PaymentOrder;
use App\Models\Plan;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserSubscription;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class PaymentService
{
    public function __construct(private readonly WalletService $wallet)
    {
    }

    private const DEFAULTS = [
        'payment_enabled' => '0',
        'payment_gateway' => 'https://pay.cyru.cn',
        'payment_pid' => '',
        'payment_key' => '',
        'payment_type' => 'alipay',
        'payment_methods' => 'alipay',
        'payment_currencies' => 'CNY,USD',
        'payment_usd_rate' => '7.2',
        'payment_quota_per_cny' => '70000',
        'payment_min' => '0.01',
        'payment_max' => '10000',
        'payment_shop_name' => 'ZZ 中转站充值',
        'payment_notify_url' => '',
        'payment_return_url' => '',
    ];

    public function setting(string $key, ?string $default = null): string
    {
        $value = Setting::get($key);

        if ($value === null || $value === '') {
            return $default ?? (self::DEFAULTS[$key] ?? '');
        }

        return (string) $value;
    }

    public function enabled(): bool
    {
        return in_array($this->setting('payment_enabled'), ['1', 'true', 'on'], true);
    }

    public function gateway(): string
    {
        $url = rtrim(trim($this->setting('payment_gateway')), '/');

        return preg_replace('#/submit\.php$#i', '', $url) ?: 'https://pay.cyru.cn';
    }

    public function pid(): string
    {
        return trim($this->setting('payment_pid'));
    }

    public function key(): string
    {
        $value = (string) Setting::get('payment_key', '');

        if ($value === '') {
            return '';
        }

        if (str_starts_with($value, 'enc:')) {
            try {
                return Crypt::decryptString(substr($value, 4));
            } catch (\Throwable $e) {
                Log::warning('payment key decrypt failed');

                return '';
            }
        }

        return $value;
    }

    public function payType(): string
    {
        $methods = $this->methods();
        $type = $this->setting('payment_type');

        return in_array($type, $methods, true) ? $type : $methods[0];
    }

    /**
     * 当前网关实际开通的支付方式。
     *
     * @return list<string>
     */
    public function methods(): array
    {
        $allowed = ['alipay', 'wxpay', 'qqpay', 'bank'];
        $raw = $this->setting('payment_methods', 'alipay');

        $methods = array_values(array_unique(array_filter(
            array_map('trim', explode(',', $raw)),
            fn ($item) => in_array($item, $allowed, true)
        )));

        return $methods !== [] ? $methods : ['alipay'];
    }

    /**
     * 充值允许的币种，统一存成大写代码。
     *
     * @return list<string>
     */
    public function currencies(): array
    {
        $allowed = ['CNY', 'USD'];
        $raw = strtoupper($this->setting('payment_currencies', 'CNY,USD'));

        $currencies = array_values(array_unique(array_filter(
            array_map('trim', explode(',', $raw)),
            fn ($item) => in_array($item, $allowed, true)
        )));

        return $currencies !== [] ? $currencies : ['CNY'];
    }

    public function usdRate(): float
    {
        return max(0.01, (float) $this->setting('payment_usd_rate', '7.2'));
    }

    public function defaultCurrency(): string
    {
        $currencies = $this->currencies();

        return in_array('CNY', $currencies, true) ? 'CNY' : $currencies[0];
    }

    public function quotaPerCny(): int
    {
        return max(1, (int) $this->setting('payment_quota_per_cny'));
    }

    public function minAmount(): float
    {
        return max(1.0, (float) $this->setting('payment_min'));
    }

    public function maxAmount(): float
    {
        return max($this->minAmount(), (float) $this->setting('payment_max'));
    }

    public function notifyUrl(): string
    {
        return $this->normalizeLocalScheme($this->setting('payment_notify_url') ?: url('/api/pay/notify'));
    }

    public function returnUrl(): string
    {
        return $this->normalizeLocalScheme($this->setting('payment_return_url') ?: url('/pay/return'));
    }

    /**
     * PHP 内置服务 / Node 本地代理只提供 HTTP，本地回调强制用 http，
     * 避免浏览器或反向代理把 127.0.0.1、localhost 拼成 https。
     */
    private function normalizeLocalScheme(string $url): string
    {
        return (string) preg_replace(
            '#^https://(localhost|127\.0\.0\.1|\[::1\])(?=[:/]|$)#i',
            'http://$1',
            $url
        );
    }

    public function sign(array $params): string
    {
        ksort($params);
        unset($params['sign'], $params['sign_type']);

        $pairs = [];
        foreach ($params as $key => $value) {
            if ($value === '' || $value === null) {
                continue;
            }
            $pairs[] = $key.'='.$value;
        }

        return md5(implode('&', $pairs).$this->key());
    }

    public function verify(array $post): bool
    {
        $sign = (string) ($post['sign'] ?? '');
        if ($sign === '' || $this->key() === '') {
            return false;
        }

        return hash_equals($this->sign($post), strtolower($sign));
    }

    public function createOrder(User $user, float $amount, ?string $payType = null, ?string $currency = null, string $wallet = 'balance'): PaymentOrder
    {
        $amount = round($amount, 2);
        $currency = strtoupper($currency ?: $this->defaultCurrency());
        $wallet = $wallet === 'points' ? 'points' : 'balance';

        if (! in_array($currency, $this->currencies(), true)) {
            throw new \InvalidArgumentException('该充值币种未在后台开通');
        }

        $rate = $currency === 'USD' ? $this->usdRate() : 1;
        $payAmount = $currency === 'USD' ? round($amount * $rate, 2) : $amount;
        $payAmountCny = $currency === 'USD' ? round($amount * $rate, 2) : $amount;

        if ($payAmountCny < 1) {
            throw new \InvalidArgumentException('单笔最低 1 元，美元按汇率折算后不得低于 1 元');
        }
        if ($payAmount > $this->maxAmount()) {
            throw new \InvalidArgumentException('充值金额超出单笔上限');
        }

        $type = $payType ?: $this->payType();
        if (! in_array($type, $this->methods(), true)) {
            throw new \InvalidArgumentException('该支付方式未在后台开通');
        }

        $units = $currency === 'USD'
            ? (int) round($amount * Setting::quotaPerUsd())
            : (int) round($amount * $this->quotaPerCny());

        return PaymentOrder::query()->create([
            'order_no' => PaymentOrder::newOrderNo(),
            'user_id' => $user->id,
            'amount' => $amount,
            'currency' => $currency,
            'pay_amount' => $payAmount,
            'exchange_rate' => $rate,
            'quota' => $wallet === 'points' ? 0 : $units,
            'points_amount' => $wallet === 'points' ? $units : 0,
            'order_type' => $wallet === 'points' ? 'points' : 'recharge',
            'status' => 'pending',
            'pay_type' => $type,
            'pay_token' => Str::random(48),
        ]);
    }

    public function createPlanOrder(User $user, Plan $plan, ?string $payType = null): PaymentOrder
    {
        if (! $this->enabled()) {
            throw new \InvalidArgumentException('在线支付暂未开启');
        }

        if (! $plan->status) {
            throw new \InvalidArgumentException('该套餐已下架');
        }

        $change = app(SubscriptionService::class)->previewChange($user, $plan);
        if (! $change['allowed']) {
            throw new \InvalidArgumentException('当前套餐到期后才能购买更低档套餐');
        }

        $amount = round((float) $plan->price_cny, 2);
        $payAmount = round((float) $change['payable_cny'], 2);

        if ($payAmount > $this->maxAmount()) {
            throw new \InvalidArgumentException('套餐价格不在支付允许范围内');
        }
        if ($payAmount > 0 && $payAmount < $this->minAmount()) {
            throw new \InvalidArgumentException('本次升级应付金额低于支付渠道最低限额，请联系管理员处理');
        }

        $type = $payType ?: $this->payType();
        if (! in_array($type, $this->methods(), true)) {
            throw new \InvalidArgumentException('该支付方式未开通');
        }

        $order = PaymentOrder::query()->create([
            'order_no' => PaymentOrder::newOrderNo(),
            'user_id' => $user->id,
            'amount' => $amount,
            'currency' => 'CNY',
            'pay_amount' => $payAmount,
            'credit_cny' => (float) $change['credit_cny'],
            'exchange_rate' => 1,
            'quota' => (int) $plan->quota,
            'token_quota' => (int) $plan->token_quota,
            'order_type' => 'plan',
            'change_type' => $change['type'],
            'plan_id' => $plan->id,
            'plan_name' => $plan->name,
            'subscription_days' => (int) $plan->duration_days,
            'status' => 'pending',
            'pay_type' => $type,
            'pay_token' => Str::random(48),
        ]);

        // 抵扣后应付为 0（升级临近期末等）时无需跳转支付，直接生效。
        if ($payAmount <= 0) {
            $this->markPaid($order->order_no, [], 0.0, true, true);
            $order->refresh();
        }

        return $order;
    }

    public function checkoutParams(PaymentOrder $order): array
    {
        $subject = match ($order->order_type ?: 'recharge') {
            'plan' => (($order->plan_name ?: '订阅套餐').' 月付'),
            'points' => '额度充值',
            default => '余额充值',
        };

        $params = [
            'pid' => $this->pid(),
            'type' => $order->pay_type ?: $this->payType(),
            'out_trade_no' => $order->order_no,
            'notify_url' => $this->notifyUrl(),
            'return_url' => $this->returnUrl(),
            'name' => $this->setting('payment_shop_name').' '.$subject,
            'money' => number_format($order->payableAmount(), 2, '.', ''),
        ];

        $params['sign'] = $this->sign($params);
        $params['sign_type'] = 'MD5';

        return $params;
    }

    public function checkoutUrl(PaymentOrder $order): string
    {
        return $this->normalizeLocalScheme(url('/pay/checkout/'.$order->order_no)).'?token='.urlencode($order->pay_token);
    }

    /**
     * @return array{ok: bool, code: string}
     */
    public function markPaid(string $orderNo, array $post, ?float $paidMoney = null, bool $skipSign = false, bool $allowClosed = false): array
    {
        $order = PaymentOrder::query()->where('order_no', $orderNo)->first();
        if (! $order) {
            return ['ok' => false, 'code' => 'not_found'];
        }

        if (! $skipSign && ! $this->verify($post)) {
            return ['ok' => false, 'code' => 'bad_sign'];
        }

        if (! $skipSign && $this->pid() !== '' && (string) ($post['pid'] ?? '') !== $this->pid()) {
            return ['ok' => false, 'code' => 'bad_pid'];
        }

        $paidMoney = $paidMoney ?? (isset($post['money']) ? (float) $post['money'] : null);
        $expectedMoney = $order->payableAmount();
        if ($paidMoney === null || abs($paidMoney - $expectedMoney) > 0.001) {
            return ['ok' => false, 'code' => 'bad_money'];
        }

        if ($order->status === 'delivered') {
            if (($order->order_type ?: 'recharge') === 'plan') {
                $subscription = UserSubscription::query()
                    ->where('user_id', $order->user_id)
                    ->where('plan_id', $order->plan_id)
                    ->where('status', 'active')
                    ->where('expires_at', '>', now())
                    ->orderByDesc('expires_at')
                    ->first();

                if ($subscription) {
                    app(\App\Services\TokenGrantService::class)->reconcile($subscription);
                }
            }

            return ['ok' => true, 'code' => 'already'];
        }

        if ($order->status === 'closed' && ! $allowClosed) {
            return ['ok' => false, 'code' => 'closed'];
        }

        $tradeNo = (string) ($post['trade_no'] ?? '');
        $raw = $post ? json_encode($post, JSON_UNESCAPED_UNICODE) : null;

        try {
            DB::transaction(function () use ($order, $tradeNo, $raw, $allowClosed) {
                $fresh = PaymentOrder::query()->whereKey($order->id)->lockForUpdate()->first();
                if (! $fresh || $fresh->status === 'delivered') {
                    return;
                }
                if ($fresh->status === 'closed' && ! $allowClosed) {
                    throw new \RuntimeException('order closed');
                }

                $fresh->forceFill([
                    'status' => 'paid',
                    'trade_no' => $tradeNo ?: $fresh->trade_no,
                    'notify_raw' => $raw,
                    'paid_at' => $fresh->paid_at ?: now(),
                ])->save();

                $orderType = $fresh->order_type ?: 'recharge';
                if ($orderType === 'plan') {
                    $subscription = app(SubscriptionService::class)->activateFromOrder($fresh);
                    if ($subscription) {
                        app(\App\Services\TokenGrantService::class)->reconcile($subscription);
                    }
                } elseif ($orderType === 'points') {
                    $target = User::query()->findOrFail($fresh->user_id);
                    app(PointsService::class)->grant(
                        $target,
                        (int) $fresh->points_amount,
                        'purchase',
                        '在线购买额度',
                        null,
                        'payment:'.$fresh->id.':points',
                        'payment_order',
                        $fresh->id,
                        ['order_no' => $fresh->order_no]
                    );
                } else {
                    $target = User::query()->findOrFail($fresh->user_id);
                    $this->wallet->credit(
                        $target,
                        (int) $fresh->quota,
                        'recharge',
                        'payment_order',
                        $fresh->id,
                        '在线充值到账',
                        null,
                        'payment:'.$fresh->id.':balance',
                        ['order_no' => $fresh->order_no, 'currency' => $fresh->currency],
                        $fresh->currency
                    );
                }

                $fresh->forceFill([
                    'status' => 'delivered',
                    'delivered_at' => now(),
                ])->save();
            });
        } catch (\Throwable $e) {
            Log::error('payment deliver failed', ['order_no' => $orderNo, 'error' => $e->getMessage()]);

            return ['ok' => false, 'code' => 'deliver_failed'];
        }

        return ['ok' => true, 'code' => 'ok'];
    }

    public function log(string $event, array $data): void
    {
        try {
            $line = json_encode([
                'event' => $event,
                'time' => date('c'),
                'data' => $data,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            @file_put_contents(storage_path('logs/payment.log'), $line.PHP_EOL, FILE_APPEND | LOCK_EX);
        } catch (\Throwable $e) {
            // 支付日志失败不阻断回调
        }
    }

    public function adminSettings(): array
    {
        return [
            'enabled' => $this->enabled(),
            'gateway' => $this->gateway(),
            'pid' => $this->pid(),
            'key_masked' => $this->maskKey($this->key()),
            'type' => $this->payType(),
            'methods' => $this->methods(),
            'currencies' => $this->currencies(),
            'usd_rate' => $this->usdRate(),
            'quota_per_cny' => $this->quotaPerCny(),
            'quota_per_usd' => Setting::quotaPerUsd(),
            'min' => $this->minAmount(),
            'max' => $this->maxAmount(),
            'shop_name' => $this->setting('payment_shop_name'),
            'notify_url' => $this->notifyUrl(),
            'return_url' => $this->returnUrl(),
        ];
    }

    public function saveAdmin(array $data): void
    {
        $allowed = ['alipay', 'wxpay', 'qqpay', 'bank'];
        $methods = is_array($data['methods'] ?? null) ? $data['methods'] : [];
        $methods = array_values(array_unique(array_filter($methods, fn ($item) => in_array($item, $allowed, true))));
        if ($methods === []) {
            $methods = ['alipay'];
        }

        $type = (string) ($data['type'] ?? '');
        if (! in_array($type, $methods, true)) {
            $type = $methods[0];
        }

        $allowedCurrencies = ['CNY', 'USD'];
        $currencies = is_array($data['currencies'] ?? null) ? $data['currencies'] : [];
        $currencies = array_values(array_unique(array_filter(array_map(
            fn ($item) => strtoupper(trim((string) $item)),
            $currencies
        ), fn ($item) => in_array($item, $allowedCurrencies, true))));
        if ($currencies === []) {
            // 兼容旧版后台不提交 currencies 的情况，保留当前已开通币种，避免一次保存把美元关掉。
            $currencies = $this->currencies();
        }

        $usdRate = isset($data['usd_rate']) && is_numeric($data['usd_rate'])
            ? max(0.01, (float) $data['usd_rate'])
            : $this->usdRate();

        $map = [
            'payment_enabled' => ! empty($data['enabled']) ? '1' : '0',
            'payment_gateway' => trim((string) ($data['gateway'] ?? '')),
            'payment_pid' => trim((string) ($data['pid'] ?? '')),
            'payment_type' => $type,
            'payment_methods' => implode(',', $methods),
            'payment_currencies' => implode(',', $currencies),
            'payment_usd_rate' => (string) $usdRate,
            'payment_quota_per_cny' => (string) max(1, (int) ($data['quota_per_cny'] ?? 70000)),
            'payment_min' => (string) max(1.0, (float) ($data['min'] ?? 1.0)),
            'payment_max' => (string) max(0.01, (float) ($data['max'] ?? 10000)),
            'payment_shop_name' => trim((string) ($data['shop_name'] ?? 'ZZ 中转站充值')),
            'payment_notify_url' => trim((string) ($data['notify_url'] ?? '')),
            'payment_return_url' => trim((string) ($data['return_url'] ?? '')),
        ];

        foreach ($map as $key => $value) {
            Setting::set($key, $value);
        }

        if (isset($data['key']) && trim((string) $data['key']) !== '') {
            Setting::set('payment_key', 'enc:'.Crypt::encryptString(trim((string) $data['key'])));
        }
    }

    private function maskKey(string $key): string
    {
        if ($key === '') {
            return '';
        }

        if (strlen($key) <= 10) {
            return str_repeat('*', strlen($key));
        }

        return substr($key, 0, 4).str_repeat('*', 8).substr($key, -4);
    }
}
