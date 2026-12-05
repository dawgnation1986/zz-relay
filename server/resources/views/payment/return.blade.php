<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>支付结果</title>
    <style>
        body{margin:0;background:#f4f7fb;color:#1f2d3d;font:15px/1.6 -apple-system,BlinkMacSystemFont,"Segoe UI","Microsoft YaHei",sans-serif}
        .box{max-width:460px;margin:12vh auto;background:#fff;border:1px solid #e6eef8;border-radius:16px;padding:30px;text-align:center;box-shadow:0 18px 50px rgba(31,45,61,.08)}
        h1{font-size:21px;margin:0 0 10px;color:{{ $order && $order->status === 'delivered' ? '#16a34a' : '#2563eb' }}}
        p{color:#6b7c93;margin:8px 0;word-break:break-all}
        .btn{display:inline-block;margin-top:18px;padding:10px 18px;border-radius:10px;background:#2563eb;color:#fff;text-decoration:none}
    </style>
</head>
<body>
<div class="box">
    @if (! $order)
        <h1>找不到这笔订单</h1>
        <p>请回到控制台重新发起充值。</p>
    @elseif ($order->status === 'delivered')
        <h1>支付成功</h1>
        <p>订单号：{{ $order->order_no }}</p>
        @if (($order->order_type ?: 'recharge') === 'plan')
            @php
                $planAmount = (int) ($planGrant?->amount ?: $order->token_quota ?: $order->quota);
                $effectiveAt = $planGrant?->starts_at ?: $planSubscription?->starts_at;
                $queuedGrant = $effectiveAt && $effectiveAt->isFuture();
            @endphp
            <p>套餐：{{ $order->plan_name ?: '订阅套餐' }}</p>
            @if ($queuedGrant)
                <p>本次套餐余额：{{ number_format($planAmount) }}，已入账</p>
                <p>生效时间：{{ $effectiveAt->format('Y-m-d H:i') }}</p>
                <p>当前套餐继续有效，可在控制台查看待生效套餐。</p>
            @else
                <p>套餐余额：{{ number_format($planAmount) }}，已发放至套餐余额</p>
            @endif
            <p>本笔订单有效期：{{ (int) $order->subscription_days }} 天</p>
        @elseif (($order->order_type ?: 'recharge') === 'points')
            <p>到账奇点：{{ number_format((int) $order->points_amount) }}</p>
            <p>奇点可用于按奇点优先扣费，不能反向兑换余额。</p>
        @else
            @if (($order->currency ?: 'CNY') === 'USD')
                <p>到账余额：${{ number_format((int) $order->quota / max(1, (int) \App\Models\Setting::quotaPerUsd()), 2) }} USD</p>
            @else
                <p>到账余额：¥{{ number_format((int) $order->quota / max(1, (int) \App\Models\Setting::get('payment_quota_per_cny', 70000)), 2) }}</p>
            @endif
            <p>余额已计入账户，可在仪表盘查看。</p>
        @endif
    @elseif ($order->status === 'paid')
        <h1>支付成功，正在入账</h1>
        <p>请稍等几秒后回到控制台刷新余额。</p>
    @else
        <h1>等待支付结果确认</h1>
        <p>订单号：{{ $order->order_no }}</p>
        <p>如果你已经付款，请稍后刷新；异步回调可能比页面跳转晚到。</p>
    @endif
    <a class="btn" href="/console/#/recharge">返回控制台</a>
</div>
</body>
</html>
