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
        <h1>支付成功，额度已到账</h1>
        <p>订单号：{{ $order->order_no }}</p>
        <p>到账额度：{{ number_format((int) $order->quota) }}</p>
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
