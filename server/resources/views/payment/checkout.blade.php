<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>正在前往收银台</title>
    <style>
        body{margin:0;background:#f4f7fb;color:#1f2d3d;font:15px/1.6 -apple-system,BlinkMacSystemFont,"Segoe UI","Microsoft YaHei",sans-serif}
        .box{max-width:480px;margin:12vh auto;background:#fff;border:1px solid #e6eef8;border-radius:16px;padding:28px;box-shadow:0 18px 50px rgba(31,45,61,.08)}
        h1{font-size:20px;margin:0 0 8px} p{color:#6b7c93}
        .amount{font-size:32px;font-weight:700;color:#2563eb;margin:18px 0}
        button{width:100%;border:0;border-radius:10px;background:#2563eb;color:#fff;padding:12px;font-size:15px;cursor:pointer}
        .meta{font-size:13px;color:#8a99ab;word-break:break-all}
    </style>
</head>
<body>
<div class="box">
    <h1>正在前往收银台</h1>
    <p>订单号：{{ $order->order_no }}</p>
    <div class="amount">¥ {{ number_format((float) ($order->pay_amount ?: $order->amount), 2) }}</div>
    @if (($order->currency ?: 'CNY') === 'USD')
        <p>充值金额：${{ number_format((float) $order->amount, 2) }} USD，按 1 USD = {{ number_format((float) ($order->exchange_rate ?: 7.2), 4) }} CNY 折算</p>
    @endif
    @if (($order->order_type ?: 'recharge') === 'plan')
        <p>套餐：{{ $order->plan_name ?: '订阅套餐' }}，套餐余额 {{ number_format((int) $order->token_quota) }}</p>
    @elseif (($order->order_type ?: 'recharge') === 'points')
        <p>到账奇点：{{ number_format((int) $order->points_amount) }}</p>
    @else
        <p>到账余额：¥{{ number_format((int) $order->quota / max(1, (int) \App\Models\Setting::get('payment_quota_per_cny', 70000)), 2) }}</p>
    @endif
    <form id="payForm" method="post" action="{{ $action }}">
        @foreach ($params as $key => $value)
            <input type="hidden" name="{{ $key }}" value="{{ $value }}">
        @endforeach
        <button type="submit">如果没有自动跳转，点这里继续支付</button>
    </form>
    <p class="meta">支付完成后不要关闭本页面，系统会自动确认到账。</p>
</div>
<script>document.getElementById('payForm').submit();</script>
</body>
</html>
