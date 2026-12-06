<?php

namespace App\Services\Relay;

use App\Models\Channel;
use App\Models\ModelPrice;
use App\Models\Token;
use App\Services\BillingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class RelayEngine
{
    public function __construct(
        private readonly ChannelSelector $selector,
        private readonly BillingService $billing,
        private readonly \App\Services\RateLimitService $limiter
    ) {
    }

    public function handle(Request $request, Token $token, string $endpoint): Response
    {
        $payload = json_decode($request->getContent(), true);

        if (! is_array($payload)) {
            return $this->error('请求体必须是合法的 JSON', 'invalid_request_error', 400);
        }

        return $this->handlePayload($payload, $request, $token, $endpoint);
    }

    /**
     * 供协议适配器（Responses / Anthropic 反向 / Gemini 原生）复用同一套
     * 渠道路由、计费、限流与日志逻辑。
     */
    public function handlePayload(array $payload, Request $request, Token $token, string $endpoint): Response
    {
        $model = trim((string) ($payload['model'] ?? ''));

        if ($model === '') {
            return $this->error('缺少 model 参数', 'invalid_request_error', 400);
        }

        if (! $token->allowsModel($model)) {
            return $this->error("该 API Key 不允许使用模型 {$model}", 'model_not_allowed', 403);
        }

        $price = ModelPrice::query()->where('model', $model)->where('enabled', true)->first();

        if (! $price) {
            return $this->error("模型 {$model} 未配置价格，请联系管理员在「模型价格」中添加", 'model_not_found', 404);
        }

        if (! empty($payload['tools']) && ! $price->supports_tools) {
            return $this->error("模型 {$model} 未启用工具调用，请先在「模型价格」中开启工具能力", 'tools_not_supported', 400);
        }

        $payload = $this->preparePayload($payload, $price, $endpoint);

        if ($message = $this->billing->preflightError($token)) {
            return $this->error($message, 'insufficient_quota', 402);
        }

        $channels = $this->selector->candidates($model, $endpoint);

        if ($channels->isEmpty()) {
            return $this->error("模型 {$model} 没有可用的上游渠道", 'no_channel', 503);
        }

        $stream = (bool) ($payload['stream'] ?? false);

        if (! $stream) {
            return $this->jsonResponse($request, $token, $payload, $model, $price, $channels, $endpoint);
        }

        return $this->streamResponse($request, $token, $payload, $model, $price, $channels, $endpoint);
    }

    /**
     * @param  Collection<int, Channel>  $channels
     */
    private function jsonResponse(Request $request, Token $token, array $payload, string $model, ModelPrice $price, Collection $channels, string $endpoint): Response
    {
        $start = microtime(true);
        $maxAttempts = max(1, (int) config('relay.max_retry'));
        $attempt = 0;
        $lastError = '所有渠道均不可用';
        $lastStatus = 502;

        foreach ($channels as $channel) {
            if ($attempt >= $maxAttempts) {
                break;
            }

            $attempt++;
            $upstream = UpstreamRequest::build($channel, $endpoint, $payload, false, $request->header('anthropic-version'));
            $result = $this->sendJson($upstream);

            if (! $result['ok']) {
                $lastError = $result['error'];
                $lastStatus = $result['status'] ?: 502;
                continue;
            }

            $transformed = $this->transformResponse($result['body'], $channel, $endpoint, $model, $payload);
            $json = $transformed['json'];
            $usage = $transformed['usage'];
            $estimated = $transformed['estimated'];
            $cost = $this->billing->calculate($price, (int) $usage['prompt_tokens'], (int) $usage['completion_tokens']);

            $billing = $this->chargeUsage($token, $cost, $usage);

            $this->writeLog($request, $token, $channel, $model, $usage, $cost, $billing, $estimated, false, $start, 200);

            $json = $this->attachBilling($json, $usage, $billing);

            return response()->json($json, 200, $this->billingHeaders($billing), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $this->writeFailureLog($request, $token, $model, $lastError, $lastStatus, $start);

        return $this->error($lastError, 'upstream_error', $lastStatus >= 400 ? $lastStatus : 502);
    }

    /**
     * @param  Collection<int, Channel>  $channels
     */
    private function streamResponse(Request $request, Token $token, array $payload, string $model, ModelPrice $price, Collection $channels, string $endpoint): StreamedResponse
    {
        $stream = response()->stream(function () use ($request, $token, $payload, $model, $price, $channels, $endpoint) {
            @set_time_limit(0);
            ignore_user_abort(false);
            @ini_set('zlib.output_compression', '0');
            @ini_set('implicit_flush', '1');

            while (ob_get_level() > 0) {
                ob_end_flush();
            }

            ob_implicit_flush(true);

            $start = microtime(true);
            $maxAttempts = max(1, (int) config('relay.max_retry'));
            $attempt = 0;
            $sent = false;
            $lastError = '所有渠道均不可用';
            $lastStatus = 502;
            $usedChannel = null;
            $ctx = $this->newContext($model);
            $estimated = false;

            foreach ($channels as $channel) {
                if ($attempt >= $maxAttempts) {
                    break;
                }

                $attempt++;
                $ctx = $this->newContext($model);
                $result = $this->streamOnce($channel, $endpoint, $payload, $model, $request->header('anthropic-version'), $ctx, $sent);

                if ($result['ok']) {
                    $usedChannel = $channel;
                    $estimated = $result['estimated'];
                    break;
                }

                $lastError = $result['error'];
                $lastStatus = $result['status'] ?: 502;

                if ($sent) {
                    break;
                }
            }

            if (! $usedChannel) {
                $this->writeSse(json_encode([
                    'error' => [
                        'message' => $lastError,
                        'type' => 'upstream_error',
                        'code' => 'upstream_error',
                    ],
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                $this->writeSse('[DONE]');
                $this->writeFailureLog($request, $token, $model, $lastError, $lastStatus, $start);

                return;
            }

            $usage = $ctx['usage'];

            if (empty($usage['prompt_tokens'])) {
                $usage['prompt_tokens'] = TokenCounter::estimatePrompt($payload);
                $estimated = true;
            }

            if (empty($usage['completion_tokens']) && $ctx['text'] !== '') {
                $usage['completion_tokens'] = TokenCounter::estimateText($ctx['text']);
                $estimated = true;
            }

            $usage['total_tokens'] = (int) ($usage['prompt_tokens'] ?? 0) + (int) ($usage['completion_tokens'] ?? 0);

            $cost = $this->billing->calculate($price, (int) $usage['prompt_tokens'], (int) $usage['completion_tokens']);

            $billing = $this->chargeUsage($token, $cost, $usage);

            $this->writeLog($request, $token, $usedChannel, $model, $usage, $cost, $billing, $estimated, true, $start, 200);

            if ($endpoint !== 'messages') {
                $this->writeSse(json_encode([
                    'id' => $ctx['id'] ?? 'chatcmpl-stream',
                    'object' => 'chat.completion.chunk',
                    'created' => $ctx['created'] ?? time(),
                    'model' => $model,
                    'choices' => [],
                    'usage' => array_merge([
                        'prompt_tokens' => (int) ($usage['prompt_tokens'] ?? 0),
                        'context_tokens' => (int) ($usage['context_tokens'] ?? $usage['prompt_tokens'] ?? 0),
                        'cached_tokens' => (int) ($usage['cached_tokens'] ?? 0),
                        'cache_creation_tokens' => (int) ($usage['cache_creation_tokens'] ?? 0),
                        'completion_tokens' => (int) ($usage['completion_tokens'] ?? 0),
                        'total_tokens' => (int) ($usage['total_tokens'] ?? 0),
                    ], $this->billingUsage($billing)),
                    'billing' => [
                        'quota_cost' => (int) ($billing['quota_cost'] ?? 0),
                        'quota_charged' => (int) ($billing['quota_charged'] ?? 0),
                        'quota_remaining' => (int) ($billing['quota_remaining'] ?? 0),
                        'token_quota_used' => (int) ($billing['token_used'] ?? 0),
                        'token_quota_remaining' => (int) ($billing['token_remaining'] ?? 0),
                        'points_charged' => (int) ($billing['points_charged'] ?? 0),
                        'points_remaining' => (int) ($billing['points_remaining'] ?? 0),
                        'source' => (string) ($billing['billing_source'] ?? 'balance'),
                        'priority' => (string) ($billing['billing_priority'] ?? 'balance'),
                        'order' => array_values((array) ($billing['billing_order'] ?? ['plan', 'balance', 'points'])),
                    ],
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                $this->writeSse('[DONE]');
            }
        }, 200, array_merge([
            'Content-Type' => 'text/event-stream; charset=utf-8',
            'Cache-Control' => 'no-cache, no-transform',
            'X-Accel-Buffering' => 'no',
        ], $this->billingHeaders([
            'quota_cost' => 0,
            'quota_charged' => 0,
            'quota_remaining' => (int) optional($token->user)->quota,
            'token_used' => 0,
            'token_remaining' => $this->billing->availableTokens($token->user),
            'points_charged' => 0,
            'points_remaining' => (int) optional($token->user)->points,
            'billing_source' => 'stream',
            'billing_priority' => optional($token->user)->primaryBillingSource() === 'points' ? 'points' : 'balance',
            'billing_order' => optional($token->user)->billingOrder() ?? ['plan', 'balance', 'points'],
        ])));

        $lease = $request->attributes->get('relay_rate_lease');
        $callback = $stream->getCallback();

        if ($callback) {
            $request->attributes->set('relay_rate_wrapped', true);
            $stream->setCallback(function () use ($callback, $lease) {
                try {
                    $callback();
                } finally {
                    $this->limiter->release($lease);
                }
            });
        }

        return $stream;
    }

    /**
     * 上下文压缩：保留 system 与最近若干条消息，超出模型窗口时丢弃较早的会话内容。
     * 对 OpenAI 兼容渠道同时补一个可用的 max_tokens，避免上游按自身上限无限输出。
     */
    private function preparePayload(array $payload, ModelPrice $price, string $endpoint): array
    {
        if ($endpoint !== 'chat' || ! isset($payload['messages']) || ! is_array($payload['messages'])) {
            return $payload;
        }

        $contextWindow = (int) ($price->context_window ?: 0);
        $maxOutput = (int) ($price->max_output ?: 0);

        if (! isset($payload['max_tokens']) && ! isset($payload['max_completion_tokens']) && $maxOutput > 0) {
            $payload['max_tokens'] = $maxOutput;
        }

        if (! config('relay.context_compress', true) || $contextWindow <= 0) {
            return $payload;
        }

        $budget = max(2048, $contextWindow - $maxOutput);
        $messages = $payload['messages'];

        if (TokenCounter::estimateMessages($messages) <= $budget) {
            return $payload;
        }

        $keepRecent = max(2, (int) config('relay.context_keep_recent', 8));
        $systems = [];
        $rest = [];

        foreach ($messages as $message) {
            if (in_array(($message['role'] ?? ''), ['system', 'developer'], true)) {
                $systems[] = $message;
            } else {
                $rest[] = $message;
            }
        }

        $removed = 0;

        while (count($rest) > $keepRecent && TokenCounter::estimateMessages(array_merge($systems, $rest)) > $budget) {
            array_shift($rest);
            $removed++;
        }

        if ($removed === 0) {
            return $payload;
        }

        $note = ['role' => 'system', 'content' => '较早的 '.$removed.' 条对话因超出上下文窗口已被压缩省略，请基于剩余上下文继续回答。'];
        $payload['messages'] = array_merge($systems, [$note], $rest);

        return $payload;
    }

    private function newContext(string $model): array
    {
        return [
            'id' => 'chatcmpl-'.bin2hex(random_bytes(8)),
            'created' => time(),
            'model' => $model,
            'usage' => [
                'prompt_tokens' => 0,
                'context_tokens' => 0,
                'cached_tokens' => 0,
                'cache_creation_tokens' => 0,
                'completion_tokens' => 0,
                'total_tokens' => 0,
            ],
            'text' => '',
            'reasoning' => '',
            'finish' => null,
            'started' => false,
        ];
    }

    /**
     * @return array{ok: bool, error: string, status: int, estimated: bool}
     */
    private function streamOnce(Channel $channel, string $endpoint, array $payload, string $model, ?string $version, array &$ctx, bool &$sent): array
    {
        $upstream = UpstreamRequest::build($channel, $endpoint, $payload, true, $version);
        $adapter = $upstream->adapter;
        $buffer = '';
        $mode = null;
        $status = 0;
        $contentType = '';
        $errorBody = '';
        $failed = false;
        $done = false;

        $ch = curl_init();

        curl_setopt_array($ch, [
            CURLOPT_URL => $upstream->url,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($upstream->body, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => $upstream->headers,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_HEADER => false,
            CURLOPT_ENCODING => '',
            CURLOPT_CONNECTTIMEOUT => (int) config('relay.connect_timeout', 15),
            CURLOPT_TIMEOUT => max(60, (int) config('relay.timeout', 300)),
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_HEADERFUNCTION => function ($curl, $header) use (&$status, &$contentType, &$failed) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $m)) {
                    $status = (int) $m[1];
                    $failed = $status >= 400;
                } elseif (stripos($header, 'content-type:') === 0) {
                    $contentType = trim(substr($header, 13));
                }

                return strlen($header);
            },
            CURLOPT_WRITEFUNCTION => function ($curl, $data) use (&$buffer, &$mode, &$contentType, &$errorBody, &$failed, &$done, $adapter, $endpoint, &$ctx, &$sent) {
                if ($failed) {
                    $errorBody .= $data;

                    return strlen($data);
                }

                if ($mode === null) {
                    $prefix = ltrim($data);
                    $isSse = str_contains(strtolower($contentType), 'event-stream')
                        || str_starts_with($prefix, 'data:')
                        || str_starts_with($prefix, 'event:');
                    $mode = $isSse ? 'sse' : 'raw';
                }

                if ($mode === 'raw') {
                    $errorBody .= $data;

                    return strlen($data);
                }

                $buffer .= $data;

                while (($pos = strpos($buffer, "\n")) !== false) {
                    $line = rtrim(substr($buffer, 0, $pos), "\r");
                    $buffer = substr($buffer, $pos + 1);

                    if ($line === '' || str_starts_with($line, ':')) {
                        continue;
                    }

                    if (! str_starts_with($line, 'data:')) {
                        continue;
                    }

                    $chunk = trim(substr($line, 5));

                    if ($chunk === '') {
                        continue;
                    }

                    if ($chunk === '[DONE]') {
                        $done = true;
                        continue;
                    }

                    $event = json_decode($chunk, true);

                    if (! is_array($event)) {
                        continue;
                    }

                    $this->handleStreamEvent($event, $adapter, $endpoint, $ctx, $sent, $done);
                }

                return strlen($data);
            },
        ]);

        $this->applyCa($ch);

        curl_exec($ch);
        $errno = curl_errno($ch);
        $curlError = curl_error($ch);
        curl_close($ch);

        // 处理缓冲区里最后一行没有换行符的情况
        if ($buffer !== '' && $mode === 'sse' && str_starts_with($buffer, 'data:')) {
            $chunk = trim(substr($buffer, 5));

            if ($chunk !== '' && $chunk !== '[DONE]') {
                $event = json_decode($chunk, true);
                if (is_array($event)) {
                    $this->handleStreamEvent($event, $adapter, $endpoint, $ctx, $sent, $done);
                }
            }
        }

        if ($errno !== 0) {
            return ['ok' => false, 'error' => '上游连接失败：'.$curlError, 'status' => 502, 'estimated' => false];
        }

        if ($status >= 400 || $failed) {
            return ['ok' => false, 'error' => $this->extractError($errorBody, $status), 'status' => $status, 'estimated' => false];
        }

        if ($mode === 'raw') {
            return ['ok' => false, 'error' => $this->extractError($errorBody, $status), 'status' => $status ?: 502, 'estimated' => false];
        }

        if (! $sent && ! $done) {
            return ['ok' => false, 'error' => '上游没有返回任何数据', 'status' => 502, 'estimated' => false];
        }

        if ($adapter === 'anthropic' && $endpoint === 'chat' && ! $done) {
            foreach (AnthropicAdapter::translateStreamEvent(['type' => 'message_stop'], $ctx) as $chunk) {
                $this->writeSse(json_encode($chunk, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
            $done = true;
        }

        if ($adapter === 'gemini' && $endpoint === 'chat') {
            $this->writeSse(json_encode(GeminiAdapter::finalChunk($ctx), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $sent = true;
        }

        return ['ok' => true, 'error' => '', 'status' => $status, 'estimated' => false];
    }

    private function handleStreamEvent(array $event, string $adapter, string $endpoint, array &$ctx, bool &$sent, bool &$done): void
    {
        if ($endpoint === 'messages') {
            if (($event['type'] ?? '') === 'message_start') {
                $cacheRead = (int) ($event['message']['usage']['cache_read_input_tokens'] ?? 0);
                $cacheCreation = (int) ($event['message']['usage']['cache_creation_input_tokens'] ?? 0);
                $ctx['usage']['prompt_tokens'] = (int) ($event['message']['usage']['input_tokens'] ?? 0)
                    + $cacheCreation + $cacheRead;
                $ctx['usage']['context_tokens'] = $ctx['usage']['prompt_tokens'];
                $ctx['usage']['cached_tokens'] = $cacheRead;
                $ctx['usage']['cache_creation_tokens'] = $cacheCreation;
            } elseif (($event['type'] ?? '') === 'content_block_delta') {
                $ctx['text'] .= (string) ($event['delta']['text'] ?? '');
            } elseif (($event['type'] ?? '') === 'message_delta') {
                $ctx['usage']['completion_tokens'] = (int) ($event['usage']['output_tokens'] ?? 0);
            } elseif (($event['type'] ?? '') === 'message_stop') {
                $done = true;
            }

            $this->writeSseEvent((string) ($event['type'] ?? 'message'), $event);
            $sent = true;

            return;
        }

        if ($adapter === 'anthropic') {
            foreach (AnthropicAdapter::translateStreamEvent($event, $ctx) as $chunk) {
                $this->writeSse(json_encode($chunk, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                $sent = true;
            }

            if (($event['type'] ?? '') === 'message_stop') {
                $done = true;
            }

            return;
        }

        if ($adapter === 'gemini') {
            foreach (GeminiAdapter::translateStreamEvent($event, $ctx) as $chunk) {
                $this->writeSse(json_encode($chunk, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                $sent = true;
            }

            return;
        }

        if (isset($event['usage']) && is_array($event['usage'])) {
            $prompt = (int) ($event['usage']['prompt_tokens'] ?? 0);
            $cached = (int) ($event['usage']['prompt_tokens_details']['cached_tokens'] ?? $event['usage']['cached_tokens'] ?? 0);
            $ctx['usage'] = [
                'prompt_tokens' => $prompt,
                'context_tokens' => $prompt,
                'cached_tokens' => $cached,
                'cache_creation_tokens' => (int) ($event['usage']['cache_creation_input_tokens'] ?? 0),
                'completion_tokens' => (int) ($event['usage']['completion_tokens'] ?? 0),
                'total_tokens' => (int) ($event['usage']['total_tokens'] ?? 0),
            ];
        }

        $delta = $event['choices'][0]['delta']['content'] ?? null;

        if (is_string($delta)) {
            $ctx['text'] .= $delta;
        }

        $this->writeSse(json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $sent = true;
    }

    /**
     * @return array{json: array, usage: array, estimated: bool}
     */
    private function transformResponse(array $body, Channel $channel, string $endpoint, string $model, array $payload): array
    {
        $adapter = match ($channel->type) {
            'anthropic' => 'anthropic',
            'gemini' => 'gemini',
            default => 'openai',
        };

        if ($endpoint === 'messages') {
            return [
                'json' => $body,
                'usage' => AnthropicAdapter::usageFromResponse($body),
                'estimated' => false,
            ];
        }

        if ($adapter === 'anthropic') {
            return [
                'json' => AnthropicAdapter::toOpenAiResponse($body, $model),
                'usage' => AnthropicAdapter::usageFromResponse($body),
                'estimated' => false,
            ];
        }

        if ($adapter === 'gemini') {
            return [
                'json' => GeminiAdapter::toOpenAiResponse($body, $model),
                'usage' => GeminiAdapter::usage($body['usageMetadata'] ?? []),
                'estimated' => false,
            ];
        }

        $body['model'] = $model;

        if ($endpoint === 'chat') {
            $body = ToolCallNormalizer::normalizeResponse($body);
        }

        if ($endpoint === 'images') {
            return [
                'json' => $body,
                'usage' => ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0],
                'estimated' => false,
            ];
        }

        $usage = [
            'prompt_tokens' => (int) ($body['usage']['prompt_tokens'] ?? 0),
            'context_tokens' => (int) ($body['usage']['context_tokens'] ?? 0),
            'cached_tokens' => (int) ($body['usage']['prompt_tokens_details']['cached_tokens'] ?? $body['usage']['cached_tokens'] ?? 0),
            'cache_creation_tokens' => (int) ($body['usage']['cache_creation_input_tokens'] ?? 0),
            'completion_tokens' => (int) ($body['usage']['completion_tokens'] ?? 0),
            'total_tokens' => (int) ($body['usage']['total_tokens'] ?? 0),
        ];

        $estimated = false;

        if ($usage['prompt_tokens'] === 0) {
            $usage['prompt_tokens'] = TokenCounter::estimatePrompt($payload);
            $estimated = true;
        }

        if ($usage['context_tokens'] === 0) {
            $usage['context_tokens'] = $usage['prompt_tokens'];
        }

        if ($usage['completion_tokens'] === 0 && $endpoint === 'chat') {
            $text = '';

            foreach ($body['choices'] ?? [] as $choice) {
                $content = $choice['message']['content'] ?? '';
                $text .= is_string($content) ? $content : '';
            }

            if ($text !== '') {
                $usage['completion_tokens'] = TokenCounter::estimateText($text);
                $estimated = true;
            }
        }

        $usage['total_tokens'] = $usage['prompt_tokens'] + $usage['completion_tokens'];

        return ['json' => $body, 'usage' => $usage, 'estimated' => $estimated];
    }

    /**
     * @return array{ok: bool, status: int, body: array, error: string}
     */
    private function sendJson(UpstreamRequest $upstream): array
    {
        // PHP 默认 60 秒执行上限会在 Qwen 等长输出模型返回前直接终止请求，
        // 这里把上限对齐到上游超时，避免 curl 还在等待时被 PHP 杀掉。
        @set_time_limit(max(65, (int) config('relay.timeout', 300) + 5));

        $ch = curl_init();

        curl_setopt_array($ch, [
            CURLOPT_URL => $upstream->url,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($upstream->body, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => $upstream->headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_CONNECTTIMEOUT => (int) config('relay.connect_timeout', 15),
            CURLOPT_TIMEOUT => max(30, (int) config('relay.timeout', 300)),
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        ]);

        $this->applyCa($ch);

        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        curl_close($ch);

        if ($errno !== 0 || $raw === false) {
            return ['ok' => false, 'status' => 502, 'body' => [], 'error' => '上游连接失败：'.$error];
        }

        $decoded = json_decode($raw, true);

        if ($status >= 400) {
            return ['ok' => false, 'status' => $status, 'body' => is_array($decoded) ? $decoded : [], 'error' => $this->extractError($raw, $status)];
        }

        if (! is_array($decoded)) {
            return ['ok' => false, 'status' => 502, 'body' => [], 'error' => '上游返回了非 JSON 内容'];
        }

        return ['ok' => true, 'status' => $status, 'body' => $decoded, 'error' => ''];
    }

    private function extractError(string $body, int $status): string
    {
        $json = json_decode($body, true);

        if (is_array($json)) {
            $message = $json['error']['message'] ?? $json['message'] ?? $json['error']['error']['message'] ?? null;

            if (is_string($message) && $message !== '') {
                return $message;
            }
        }

        $text = trim(strip_tags($body));

        if ($text !== '') {
            return mb_substr($text, 0, 300);
        }

        return '上游返回 HTTP '.$status;
    }

    private function applyCa($ch): void
    {
        $cacert = config('relay.cacert');

        if (is_string($cacert) && is_file($cacert)) {
            curl_setopt($ch, CURLOPT_CAINFO, $cacert);
        }
    }

    private function writeSse(string $data): void
    {
        echo 'data: '.$data."\n\n";
        @ob_flush();
        flush();
    }

    private function writeSseEvent(string $event, array $data): void
    {
        echo 'event: '.$event."\n";
        echo 'data: '.json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n\n";
        @ob_flush();
        flush();
    }

    private function writeLog(Request $request, Token $token, Channel $channel, string $model, array $usage, int $cost, array $billing, bool $estimated, bool $stream, float $start, int $status): void
    {
        $this->billing->log([
            'user_id' => $token->user_id,
            'token_id' => $token->id,
            'channel_id' => $channel->id,
            'model' => $model,
            'prompt_tokens' => (int) ($usage['prompt_tokens'] ?? 0),
            'context_tokens' => (int) ($usage['context_tokens'] ?? $usage['prompt_tokens'] ?? 0),
            'cached_tokens' => (int) ($usage['cached_tokens'] ?? 0),
            'cache_creation_tokens' => (int) ($usage['cache_creation_tokens'] ?? 0),
            'completion_tokens' => (int) ($usage['completion_tokens'] ?? 0),
            'total_tokens' => (int) ($usage['total_tokens'] ?? 0),
            'quota' => $cost,
            'quota_charged' => (int) ($billing['quota_charged'] ?? 0),
            'points_charged' => (int) ($billing['points_charged'] ?? 0),
            'token_quota' => (int) ($billing['token_used'] ?? 0),
            'billing_source' => (string) ($billing['billing_source'] ?? 'balance'),
            'amount' => $this->billing->amount($cost),
            'latency_ms' => (int) ((microtime(true) - $start) * 1000),
            'is_stream' => $stream,
            'is_estimated' => $estimated,
            'status' => $status,
            'error' => null,
            'ip' => $request->ip(),
        ]);
    }

    private function writeFailureLog(Request $request, Token $token, string $model, string $error, int $status, float $start): void
    {
        $this->billing->log([
            'user_id' => $token->user_id,
            'token_id' => $token->id,
            'channel_id' => null,
            'model' => $model,
            'prompt_tokens' => 0,
            'context_tokens' => 0,
            'cached_tokens' => 0,
            'cache_creation_tokens' => 0,
            'completion_tokens' => 0,
            'total_tokens' => 0,
            'quota' => 0,
            'points_charged' => 0,
            'token_quota' => 0,
            'billing_source' => 'none',
            'amount' => 0,
            'latency_ms' => (int) ((microtime(true) - $start) * 1000),
            'is_stream' => $request->input('stream', false),
            'is_estimated' => false,
            'status' => $status,
            'error' => mb_substr($error, 0, 1000),
            'ip' => $request->ip(),
        ]);
    }

    private function chargeUsage(Token $token, int $cost, array $usage): array
    {
        $totalTokens = (int) ($usage['total_tokens'] ?? 0);

        if ($cost <= 0) {
            return [
                'quota_cost' => 0,
                'quota_charged' => 0,
                'quota_remaining' => (int) optional($token->user)->quota,
                'token_used' => 0,
                'token_remaining' => $this->billing->availableTokens($token->user),
                'points_charged' => 0,
                'points_remaining' => (int) optional($token->user)->points,
                'billing_source' => 'none',
                'billing_priority' => optional($token->user)->primaryBillingSource() === 'points' ? 'points' : 'balance',
                'billing_order' => optional($token->user)->billingOrder() ?? ['plan', 'balance', 'points'],
            ];
        }

        return $this->billing->charge($token->user, $token, $cost, $totalTokens);
    }

    private function attachBilling(array $json, array $usage, array $billing): array
    {
        $contextTokens = (int) ($usage['context_tokens'] ?? $usage['prompt_tokens'] ?? 0);
        $cachedTokens = (int) ($usage['cached_tokens'] ?? 0);

        if (! isset($json['usage']) || ! is_array($json['usage'])) {
            $json['usage'] = [];
        }

        $json['usage'] = array_merge($json['usage'], [
            'context_tokens' => $contextTokens,
            'cached_tokens' => $cachedTokens,
            'cache_creation_tokens' => (int) ($usage['cache_creation_tokens'] ?? 0),
            'quota_cost' => (int) ($billing['quota_cost'] ?? 0),
            'quota_charged' => (int) ($billing['quota_charged'] ?? 0),
            'quota_remaining' => (int) ($billing['quota_remaining'] ?? 0),
            'token_quota_used' => (int) ($billing['token_used'] ?? 0),
            'token_quota_remaining' => (int) ($billing['token_remaining'] ?? 0),
            'points_charged' => (int) ($billing['points_charged'] ?? 0),
            'points_remaining' => (int) ($billing['points_remaining'] ?? 0),
            'billing_source' => (string) ($billing['billing_source'] ?? 'balance'),
            'billing_priority' => (string) ($billing['billing_priority'] ?? 'balance'),
            'billing_order' => array_values((array) ($billing['billing_order'] ?? ['plan', 'balance', 'points'])),
        ]);

        if ($cachedTokens > 0) {
            $json['usage']['prompt_tokens_details'] = array_merge(
                is_array($json['usage']['prompt_tokens_details'] ?? null) ? $json['usage']['prompt_tokens_details'] : [],
                ['cached_tokens' => $cachedTokens]
            );
        }

        $json['billing'] = [
            'quota_cost' => (int) ($billing['quota_cost'] ?? 0),
            'quota_charged' => (int) ($billing['quota_charged'] ?? 0),
            'quota_remaining' => (int) ($billing['quota_remaining'] ?? 0),
            'token_quota_used' => (int) ($billing['token_used'] ?? 0),
            'token_quota_remaining' => (int) ($billing['token_remaining'] ?? 0),
            'source' => (string) ($billing['billing_source'] ?? 'quota'),
            'priority' => (string) ($billing['billing_priority'] ?? 'balance'),
            'order' => array_values((array) ($billing['billing_order'] ?? ['plan', 'balance', 'points'])),
        ];

        return $json;
    }

    private function billingHeaders(array $billing): array
    {
        return [
            'X-Quota-Cost' => (string) (int) ($billing['quota_cost'] ?? 0),
            'X-Quota-Remaining' => (string) (int) ($billing['quota_remaining'] ?? 0),
            'X-Token-Quota-Used' => (string) (int) ($billing['token_used'] ?? 0),
            'X-Token-Quota-Remaining' => (string) (int) ($billing['token_remaining'] ?? 0),
            'X-Points-Charged' => (string) (int) ($billing['points_charged'] ?? 0),
            'X-Points-Remaining' => (string) (int) ($billing['points_remaining'] ?? 0),
            'X-Billing-Source' => (string) ($billing['billing_source'] ?? 'balance'),
            'X-Billing-Priority' => (string) ($billing['billing_priority'] ?? 'balance'),
            'X-Billing-Order' => implode(',', array_values((array) ($billing['billing_order'] ?? ['plan', 'balance', 'points']))),
        ];
    }

    private function billingUsage(array $billing): array
    {
        return [
            'quota_cost' => (int) ($billing['quota_cost'] ?? 0),
            'quota_charged' => (int) ($billing['quota_charged'] ?? 0),
            'quota_remaining' => (int) ($billing['quota_remaining'] ?? 0),
            'token_quota_used' => (int) ($billing['token_used'] ?? 0),
            'token_quota_remaining' => (int) ($billing['token_remaining'] ?? 0),
            'points_charged' => (int) ($billing['points_charged'] ?? 0),
            'points_remaining' => (int) ($billing['points_remaining'] ?? 0),
            'billing_source' => (string) ($billing['billing_source'] ?? 'balance'),
            'billing_priority' => (string) ($billing['billing_priority'] ?? 'balance'),
            'billing_order' => array_values((array) ($billing['billing_order'] ?? ['plan', 'balance', 'points'])),
        ];
    }

    private function error(string $message, string $type, int $status): JsonResponse
    {
        return response()->json([
            'error' => [
                'message' => $message,
                'type' => $type,
                'code' => $type,
            ],
        ], $status);
    }
}
