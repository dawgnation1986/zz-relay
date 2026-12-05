<?php

namespace App\Services\Relay;

use App\Models\Channel;
use App\Models\ModelPrice;
use App\Models\RelayResource;
use App\Models\Token;
use App\Services\BillingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * 通用协议转发：用于 New API 兼容的音频、Rerank、Moderations、Files、Batches、
 * 图片编辑/变体等端点。保留原始请求体（含 multipart），只替换 model 并转发。
 */
class ProtocolService
{
    public function __construct(
        private readonly ChannelSelector $selector,
        private readonly BillingService $billing
    ) {
    }

    public function handle(
        Request $request,
        Token $token,
        string $endpoint,
        ?string $model = null,
        ?string $resourceId = null,
        ?string $resourceAction = null
    ): Response {
        $isMultipart = $this->isMultipart($request);
        $json = [];

        if (! $isMultipart && $request->getContent() !== '') {
            $decoded = json_decode($request->getContent(), true);
            if (is_array($decoded)) {
                $json = $decoded;
            }
        }

        if ($model === null) {
            $model = (string) ($json['model'] ?? $request->input('model') ?? $request->query('model') ?? '');
        }

        $requiresModel = ! in_array($endpoint, ['files', 'batches'], true);

        if ($requiresModel && $model === '') {
            return $this->error('缺少 model 参数', 'invalid_request_error', 400);
        }

        if ($model !== '' && ! $token->allowsModel($model)) {
            return $this->error("该 API Key 不允许使用模型 {$model}", 'model_not_allowed', 403);
        }

        $price = null;
        if ($model !== '') {
            $price = ModelPrice::query()->where('model', $model)->where('enabled', true)->first();
            if (! $price) {
                return $this->error("模型 {$model} 未配置价格，请联系管理员在「模型价格」中添加", 'model_not_found', 404);
            }
        }

        if ($message = $this->billing->preflightError($token)) {
            return $this->error($message, 'insufficient_quota', 402);
        }

        $channels = $resourceId
            ? $this->channelsForResource($endpoint, $resourceId, $model)
            : ($model !== '' ? $this->selector->candidates($model, $endpoint) : $this->selector->candidatesForEndpoint($endpoint));

        if ($channels->isEmpty()) {
            return $this->error(
                $model !== '' ? "模型 {$model} 没有支持该接口的上游渠道" : '没有支持该接口的上游渠道',
                'no_channel',
                503
            );
        }

        $start = microtime(true);
        $maxAttempts = max(1, (int) config('relay.max_retry'));
        $attempt = 0;
        $lastError = '所有渠道均不可用';
        $lastStatus = 502;
        $pathSuffix = $this->pathSuffix($endpoint, $resourceId, $resourceAction);

        foreach ($channels as $channel) {
            if ($attempt >= $maxAttempts) {
                break;
            }
            $attempt++;

            $upstream = $this->build($request, $channel, $endpoint, $pathSuffix, $json, $model, $isMultipart);
            $result = $this->send($upstream, $request->method());

            if (! $result['ok']) {
                $lastError = $result['error'];
                $lastStatus = $result['status'] ?: 502;
                continue;
            }

            $this->rememberResource($endpoint, $token, $channel, $result['body']);

            $usage = $this->usage($result['body'], $json);
            $cost = $price ? $this->billing->calculate($price, $usage['prompt_tokens'], $usage['completion_tokens']) : 0;
            $billing = $cost > 0
                ? $this->billing->charge($token->user, $token, $cost, (int) $usage['total_tokens'])
                : [
                    'quota_cost' => 0, 'quota_charged' => 0, 'quota_remaining' => (int) $token->user->quota,
                    'token_used' => 0, 'token_remaining' => $this->billing->availableTokens($token->user),
                    'points_charged' => 0, 'points_remaining' => (int) $token->user->points,
                    'billing_source' => 'none', 'billing_priority' => $token->user->primaryBillingSource() === 'points' ? 'points' : 'balance',
                    'billing_order' => $token->user->billingOrder(),
                ];

            $this->writeLog($request, $token, $channel, $model, $usage, $cost, $billing, false, $start, $result['status']);

            return $this->rawResponse($result, $result['status'])->withHeaders([
                'X-Quota-Cost' => (string) (int) $billing['quota_cost'],
                'X-Quota-Remaining' => (string) (int) $billing['quota_remaining'],
                'X-Token-Quota-Used' => (string) (int) $billing['token_used'],
                'X-Token-Quota-Remaining' => (string) (int) $billing['token_remaining'],
                'X-Points-Charged' => (string) (int) ($billing['points_charged'] ?? 0),
                'X-Points-Remaining' => (string) (int) ($billing['points_remaining'] ?? 0),
                'X-Billing-Source' => (string) $billing['billing_source'],
                'X-Billing-Priority' => (string) $billing['billing_priority'],
                'X-Billing-Order' => implode(',', array_values((array) ($billing['billing_order'] ?? ['plan', 'balance', 'points']))),
            ]);
        }

        $this->writeFailureLog($request, $token, $model ?: $endpoint, $lastError, $lastStatus, $start);

        return $this->error($lastError, 'upstream_error', $lastStatus >= 400 ? $lastStatus : 502);
    }

    private function build(Request $request, Channel $channel, string $endpoint, string $pathSuffix, array $json, string $model, bool $isMultipart): array
    {
        $base = rtrim((string) $channel->base_url, '/');
        $model = $model !== '' ? $channel->upstreamModel($model) : $model;
        $url = $this->url($base, $endpoint, $pathSuffix, $channel, $model);
        $headers = $this->headers($channel);

        if ($isMultipart) {
            $fields = $request->all();
            if ($model !== '') {
                $fields['model'] = $model;
            }

            foreach ($request->allFiles() as $key => $file) {
                if (is_array($file)) {
                    $fields[$key] = $file;
                } else {
                    $fields[$key] = new \CURLFile($file->getRealPath(), $file->getMimeType() ?: 'application/octet-stream', $file->getClientOriginalName());
                }
            }

            return [
                'url' => $url,
                'headers' => $headers,
                'body' => $fields,
                'multipart' => true,
            ];
        }

        if ($json !== []) {
            if ($model !== '') {
                $json['model'] = $model;
            }
            $body = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } else {
            $body = $request->getContent();
        }

        $headers[] = 'Content-Type: application/json';

        return ['url' => $url, 'headers' => $headers, 'body' => $body, 'multipart' => false];
    }

    private function send(array $upstream, string $method): array
    {
        $ch = curl_init();
        $headers = $upstream['headers'];

        $options = [
            CURLOPT_URL => $upstream['url'],
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_CONNECTTIMEOUT => (int) config('relay.connect_timeout', 15),
            CURLOPT_TIMEOUT => max(60, (int) config('relay.timeout', 300)),
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        ];

        if (in_array(strtoupper($method), ['POST', 'PUT', 'PATCH'], true)) {
            $options[CURLOPT_POSTFIELDS] = $upstream['body'];
        }

        curl_setopt_array($ch, $options);
        $cacert = config('relay.cacert');
        if (is_string($cacert) && is_file($cacert)) {
            curl_setopt($ch, CURLOPT_CAINFO, $cacert);
        }

        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $contentType = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        curl_close($ch);

        if ($errno !== 0 || $raw === false) {
            return ['ok' => false, 'status' => 502, 'body' => '', 'content_type' => 'application/json', 'error' => '上游连接失败：'.$error];
        }

        if ($status >= 400) {
            return ['ok' => false, 'status' => $status, 'body' => $raw, 'content_type' => $contentType, 'error' => $this->extractError($raw, $status)];
        }

        $decoded = null;
        if (str_contains(strtolower($contentType), 'json') || str_starts_with(ltrim($raw), '{') || str_starts_with(ltrim($raw), '[')) {
            $decoded = json_decode($raw, true);
        }

        return [
            'ok' => true,
            'status' => $status,
            'body' => is_array($decoded) ? $decoded : $raw,
            'raw' => $raw,
            'content_type' => $contentType ?: 'application/octet-stream',
            'error' => '',
        ];
    }

    private function rawResponse(array $result, int $status): Response
    {
        if (is_array($result['body'])) {
            return response()->json($result['body'], $status, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return response($result['raw'] ?? $result['body'], $status, [
            'Content-Type' => $result['content_type'] ?: 'application/octet-stream',
        ]);
    }

    private function url(string $base, string $endpoint, string $suffix, Channel $channel, string $model): string
    {
        $base = rtrim($base, '/');

        if ($channel->type === 'azure') {
            $path = match ($endpoint) {
                'audio.speech' => '/audio/speech',
                'audio.transcriptions' => '/audio/transcriptions',
                'audio.translations' => '/audio/translations',
                'rerank' => '/rerank',
                'moderations' => '/moderations',
                'files' => '/files',
                'batches' => '/batches',
                'images.edit' => '/images/edits',
                'images.variation' => '/images/variations',
                default => '/responses',
            };

            return $base.'/openai/deployments/'.rawurlencode($model).$path.$suffix.'?api-version=2024-06-01';
        }

        $path = match ($endpoint) {
            'audio.speech' => '/v1/audio/speech',
            'audio.transcriptions' => '/v1/audio/transcriptions',
            'audio.translations' => '/v1/audio/translations',
            'rerank' => '/v1/rerank',
            'moderations' => '/v1/moderations',
            'files' => '/v1/files',
            'batches' => '/v1/batches',
            'images.edit' => '/v1/images/edits',
            'images.variation' => '/v1/images/variations',
            'responses' => '/v1/responses',
            default => '/v1/chat/completions',
        };

        return UpstreamRequest::joinUrl($base, $path).$suffix;
    }

    private function pathSuffix(string $endpoint, ?string $id, ?string $action): string
    {
        if ($id === null || $id === '') {
            return '';
        }

        $suffix = '/'.rawurlencode($id);

        if ($action !== null && $action !== '') {
            $suffix .= '/'.rawurlencode($action);
        }

        return $suffix;
    }

    private function headers(Channel $channel): array
    {
        if ($channel->type === 'azure') {
            return ['api-key: '.$channel->api_key];
        }

        return ['Authorization: Bearer '.$channel->api_key];
    }

    /**
     * @return Collection<int, Channel>
     */
    private function channelsForResource(string $endpoint, string $id, string $model): Collection
    {
        $resource = RelayResource::query()
            ->where('type', $this->resourceType($endpoint))
            ->where('upstream_id', $id)
            ->first();

        if ($resource) {
            $channel = Channel::query()->whereKey($resource->channel_id)->where('status', true)->first();
            if ($channel) {
                return collect([$channel]);
            }
        }

        return $model !== ''
            ? $this->selector->candidates($model, $endpoint)
            : $this->selector->candidatesForEndpoint($endpoint);
    }

    private function rememberResource(string $endpoint, Token $token, Channel $channel, mixed $body): void
    {
        if (! is_array($body)) {
            return;
        }

        $type = $this->resourceType($endpoint);
        if ($type === null) {
            return;
        }

        $id = $body['id'] ?? null;
        if (! is_string($id) || $id === '') {
            return;
        }

        RelayResource::query()->updateOrCreate(
            ['type' => $type, 'upstream_id' => $id],
            ['user_id' => $token->user_id, 'channel_id' => $channel->id, 'meta' => ['endpoint' => $endpoint], 'created_at' => now()]
        );
    }

    private function resourceType(string $endpoint): ?string
    {
        return match ($endpoint) {
            'files' => 'file',
            'batches' => 'batch',
            default => null,
        };
    }

    private function usage(mixed $body, array $payload): array
    {
        $prompt = 0;
        $completion = 0;

        if (is_array($body)) {
            $usage = is_array($body['usage'] ?? null) ? $body['usage'] : [];
            $prompt = (int) ($usage['prompt_tokens'] ?? $usage['input_tokens'] ?? $usage['total_tokens'] ?? 0);
            $completion = (int) ($usage['completion_tokens'] ?? $usage['output_tokens'] ?? 0);
            $cached = (int) ($usage['prompt_tokens_details']['cached_tokens'] ?? $usage['cached_tokens'] ?? $usage['cache_read_input_tokens'] ?? 0);
            $cacheCreation = (int) ($usage['cache_creation_input_tokens'] ?? 0);
        }

        if ($prompt === 0) {
            $prompt = TokenCounter::estimatePrompt($payload);
        }

        return [
            'prompt_tokens' => $prompt,
            'context_tokens' => $prompt,
            'cached_tokens' => $cached ?? 0,
            'cache_creation_tokens' => $cacheCreation ?? 0,
            'completion_tokens' => $completion,
            'total_tokens' => $prompt + $completion,
        ];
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

        return $text !== '' ? mb_substr($text, 0, 300) : '上游返回 HTTP '.$status;
    }

    private function writeLog(Request $request, Token $token, Channel $channel, string $model, array $usage, int $cost, array $billing, bool $estimated, float $start, int $status): void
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
            'is_stream' => false,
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
            'is_stream' => false,
            'is_estimated' => false,
            'status' => $status,
            'error' => mb_substr($error, 0, 1000),
            'ip' => $request->ip(),
        ]);
    }

    private function error(string $message, string $type, int $status): JsonResponse
    {
        return response()->json([
            'error' => ['message' => $message, 'type' => $type, 'code' => $type],
        ], $status);
    }

    private function isMultipart(Request $request): bool
    {
        return str_contains(strtolower((string) $request->header('Content-Type')), 'multipart/form-data');
    }
}
