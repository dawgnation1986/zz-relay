<?php

return [
    'name' => env('APP_NAME', 'ZZ Relay'),

    // 1 美元对应的额度单位。默认 500000，即 1 token 倍率 1 = 1 quota = 1/500000 美元。
    'quota_per_usd' => (int) env('RELAY_QUOTA_PER_USD', 500000),

    // 倍率 1 对应的每百万 token 价格（美元），与 New API 口径一致：2 美元 / 1M tokens。
    'base_price_per_million' => 2.0,

    'timeout' => (int) env('RELAY_TIMEOUT', 300),
    'connect_timeout' => (int) env('RELAY_CONNECT_TIMEOUT', 15),
    'max_retry' => (int) env('RELAY_MAX_RETRY', 3),

    // Node 代理在 WebSocket upgrade 前调用内部解析接口时使用。
    'proxy_secret' => env('REALTIME_PROXY_SECRET', 'zz-local-realtime'),

    // PHP 的 curl 默认没有 CA 包时，HTTPS 上游会报证书错误。项目内自带一份。
    'cacert' => storage_path('cacert.pem'),

    // 上下文压缩：超出模型窗口时保留 system 与最近 N 条消息。
    'context_compress' => env('RELAY_CONTEXT_COMPRESS', true),
    'context_keep_recent' => (int) env('RELAY_CONTEXT_KEEP_RECENT', 8),
];
