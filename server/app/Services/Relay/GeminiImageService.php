<?php

namespace App\Services\Relay;

use App\Models\Channel;
use App\Models\ModelPrice;
use App\Models\Token;
use App\Services\BillingService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class GeminiImageService
{
    public function __construct(
        private readonly ChannelSelector $selector,
        private readonly BillingService $billing
    ) {
    }

    public function supports(string $model): bool
    {
        return $this->selector->candidates($model, 'gemini')->isNotEmpty();
    }

    public function generate(Request $request, Token $token, array $payload): Response
    {
        $model = trim((string) ($payload['model'] ?? ''));
        $prompt = (string) ($payload['prompt'] ?? '');

        if ($model === '' || $prompt === '') {
            return $this->error('缺少 model 或 prompt 参数', 400);
        }

        if (! $token->allowsModel($model)) {
            return $this->error("该 API Key 不允许使用模型 {$model}", 403);
        }

        $price = ModelPrice::query()->where('model', $model)->where('enabled', true)->first();
        if (! $price) {
            return $this->error("模型 {$model} 未配置价格", 404);
        }

        if ($message = $this->billing->preflightError($token)) {
            return $this->error($message, 402);
        }

        $channels = $this->selector->candidates($model, 'gemini');
        $lastError = '所有 Gemini 渠道均不可用';
        $lastStatus = 502;
        $start = microtime(true);

        foreach ($channels as $channel) {
            $result = $this->call($channel, $model, $prompt, (int) ($payload['n'] ?? 1), (string) ($payload['size'] ?? ''));
            if (! $result['ok']) {
                $lastError = $result['error'];
                $lastStatus = $result['status'];
                continue;
            }

            $cost = $this->billing->calculate($price, 0, 0);
            if ($cost > 0) {
                $this->billing->charge($token->user, $token, $cost);
            }

            $this->billing->log([
                'user_id' => $token->user_id,
                'token_id' => $token->id,
                'channel_id' => $channel->id,
                'model' => $model,
                'prompt_tokens' => 0,
                'completion_tokens' => 0,
                'total_tokens' => 0,
                'quota' => $cost,
                'amount' => $this->billing->amount($cost),
                'latency_ms' => (int) ((microtime(true) - $start) * 1000),
                'is_stream' => false,
                'is_estimated' => false,
                'status' => 200,
                'error' => null,
                'ip' => $request->ip(),
            ]);

            return $this->imagesResponse($result['data']);
        }

        return $this->error($lastError, $lastStatus ?: 502);
    }

    /**
     * Gemini 图片编辑 / 变体：把原图作为 inlineData 与提示词一起发给 Gemini 图像模型。
     */
    public function edit(Request $request, Token $token, array $payload, bool $variation = false): Response
    {
        $model = trim((string) ($payload['model'] ?? ''));
        $prompt = trim((string) ($payload['prompt'] ?? ''));
        $image = $request->file('image');

        if (is_array($image)) {
            $image = $image[0] ?? null;
        }

        if ($model === '') {
            return $this->error('缺少 model 参数', 400);
        }
        if (! $image || ! $image->isValid()) {
            return $this->error('缺少有效的 image 上传文件', 400);
        }
        if (! $variation && $prompt === '') {
            return $this->error('缺少 prompt 参数', 400);
        }
        if ($variation && $prompt === '') {
            $prompt = 'Create a variation of this image, keep the subject and change the composition slightly.';
        }

        if (! $token->allowsModel($model)) {
            return $this->error("该 API Key 不允许使用模型 {$model}", 403);
        }

        $price = ModelPrice::query()->where('model', $model)->where('enabled', true)->first();
        if (! $price) {
            return $this->error("模型 {$model} 未配置价格", 404);
        }

        if ($message = $this->billing->preflightError($token)) {
            return $this->error($message, 402);
        }

        $channels = $this->selector->candidates($model, 'gemini');
        $lastError = '所有 Gemini 渠道均不可用';
        $lastStatus = 502;
        $start = microtime(true);

        foreach ($channels as $channel) {
            $result = $this->callEdit($channel, $model, $prompt, $image, (int) ($payload['n'] ?? 1), (string) ($payload['size'] ?? ''));
            if (! $result['ok']) {
                $lastError = $result['error'];
                $lastStatus = $result['status'];
                continue;
            }

            $cost = $this->billing->calculate($price, 0, 0);
            if ($cost > 0) {
                $this->billing->charge($token->user, $token, $cost);
            }

            $this->billing->log([
                'user_id' => $token->user_id,
                'token_id' => $token->id,
                'channel_id' => $channel->id,
                'model' => $model,
                'prompt_tokens' => 0,
                'completion_tokens' => 0,
                'total_tokens' => 0,
                'quota' => $cost,
                'amount' => $this->billing->amount($cost),
                'latency_ms' => (int) ((microtime(true) - $start) * 1000),
                'is_stream' => false,
                'is_estimated' => false,
                'status' => 200,
                'error' => null,
                'ip' => $request->ip(),
            ]);

            return $this->imagesResponse($result['data']);
        }

        return $this->error($lastError, $lastStatus ?: 502);
    }

    private function call(Channel $channel, string $model, string $prompt, int $count, string $size): array
    {
        $base = rtrim((string) $channel->base_url, '/');
        $upstreamModel = $channel->upstreamModel($model);
        $isImagen = str_contains(strtolower($upstreamModel), 'imagen');

        if ($isImagen) {
            $action = ':predict';
            $body = [
                'instances' => [['prompt' => $prompt]],
                'parameters' => ['sampleCount' => max(1, min(4, $count))],
            ];
        } else {
            $action = ':generateContent';
            $body = [
                'contents' => [['parts' => [['text' => $prompt]]]],
                'generationConfig' => [
                    'responseModalities' => ['TEXT', 'IMAGE'],
                    'candidateCount' => max(1, min(4, $count)),
                ],
            ];
        }

        if ($size !== '' && preg_match('/^(\d+)x(\d+)$/', $size, $m)) {
            $body['generationConfig']['imageConfig'] = ['aspectRatio' => $this->aspectRatio((int) $m[1], (int) $m[2])];
        }

        $url = $base;
        if (! str_ends_with($url, '/v1beta') && ! str_ends_with($url, '/v1')) {
            $url .= '/v1beta';
        }
        $url .= '/models/'.rawurlencode($upstreamModel).$action;

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'x-goog-api-key: '.$channel->api_key],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_CONNECTTIMEOUT => (int) config('relay.connect_timeout', 15),
            CURLOPT_TIMEOUT => max(60, (int) config('relay.timeout', 300)),
        ]);

        $cacert = config('relay.cacert');
        if (is_string($cacert) && is_file($cacert)) {
            curl_setopt($ch, CURLOPT_CAINFO, $cacert);
        }

        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        curl_close($ch);

        if ($errno !== 0 || $raw === false) {
            return ['ok' => false, 'status' => 502, 'error' => 'Gemini 连接失败：'.$error];
        }

        $json = json_decode($raw, true);
        if ($status >= 400 || ! is_array($json)) {
            $message = $json['error']['message'] ?? 'Gemini 返回 HTTP '.$status;

            return ['ok' => false, 'status' => $status ?: 502, 'error' => $message];
        }

        $data = $this->extractImages($json, $isImagen);
        if ($data === []) {
            $block = $json['candidates'][0]['finishReason'] ?? '';

            return ['ok' => false, 'status' => 502, 'error' => 'Gemini 没有返回图片'.($block ? '（'.$block.'）' : '')];
        }

        return ['ok' => true, 'status' => 200, 'data' => $data];
    }

    private function callEdit(Channel $channel, string $model, string $prompt, $image, int $count, string $size): array
    {
        $base = rtrim((string) $channel->base_url, '/');
        $upstreamModel = $channel->upstreamModel($model);

        if (str_contains(strtolower($upstreamModel), 'imagen')) {
            return ['ok' => false, 'status' => 502, 'error' => 'Imagen 不支持图片编辑，请使用 Gemini 图像模型'];
        }

        $bytes = @file_get_contents($image->getRealPath());
        if (! is_string($bytes) || $bytes === '') {
            return ['ok' => false, 'status' => 400, 'error' => '读取上传图片失败'];
        }

        $mime = $image->getMimeType() ?: 'image/png';
        $parts = [
            ['text' => $prompt],
            ['inlineData' => ['mimeType' => $mime, 'data' => base64_encode($bytes)]],
        ];

        $body = [
            'contents' => [['role' => 'user', 'parts' => $parts]],
            'generationConfig' => [
                'responseModalities' => ['TEXT', 'IMAGE'],
                'candidateCount' => max(1, min(4, $count)),
            ],
        ];

        if ($size !== '' && preg_match('/^(\d+)x(\d+)$/', $size, $m)) {
            $body['generationConfig']['imageConfig'] = ['aspectRatio' => $this->aspectRatio((int) $m[1], (int) $m[2])];
        }

        $url = $base;
        if (! str_ends_with($url, '/v1beta') && ! str_ends_with($url, '/v1')) {
            $url .= '/v1beta';
        }
        $url .= '/models/'.rawurlencode($upstreamModel).':generateContent';

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'x-goog-api-key: '.$channel->api_key],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_CONNECTTIMEOUT => (int) config('relay.connect_timeout', 15),
            CURLOPT_TIMEOUT => max(60, (int) config('relay.timeout', 300)),
        ]);

        $cacert = config('relay.cacert');
        if (is_string($cacert) && is_file($cacert)) {
            curl_setopt($ch, CURLOPT_CAINFO, $cacert);
        }

        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        curl_close($ch);

        if ($errno !== 0 || $raw === false) {
            return ['ok' => false, 'status' => 502, 'error' => 'Gemini 连接失败：'.$error];
        }

        $json = json_decode($raw, true);
        if ($status >= 400 || ! is_array($json)) {
            $message = $json['error']['message'] ?? 'Gemini 返回 HTTP '.$status;

            return ['ok' => false, 'status' => $status ?: 502, 'error' => $message];
        }

        $data = $this->extractImages($json, false);
        if ($data === []) {
            $block = $json['candidates'][0]['finishReason'] ?? '';

            return ['ok' => false, 'status' => 502, 'error' => 'Gemini 没有返回编辑结果'.($block ? '（'.$block.'）' : '')];
        }

        return ['ok' => true, 'status' => 200, 'data' => $data];
    }

    private function extractImages(array $json, bool $isImagen): array
    {
        $data = [];

        if ($isImagen) {
            foreach ($json['predictions'] ?? [] as $prediction) {
                $b64 = $prediction['bytesBase64Encoded'] ?? null;
                if ($b64) {
                    $data[] = ['b64_json' => $b64];
                }
            }

            return $data;
        }

        foreach ($json['candidates'] ?? [] as $candidate) {
            foreach ($candidate['content']['parts'] ?? [] as $part) {
                $inline = $part['inlineData'] ?? $part['inline_data'] ?? null;
                if (is_array($inline) && ! empty($inline['data'])) {
                    $data[] = ['b64_json' => $inline['data']];
                }
            }
        }

        return $data;
    }

    private function imagesResponse(array $data): JsonResponse
    {
        return response()->json(
            ['created' => time(), 'data' => $data],
            200,
            [],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
    }

    private function aspectRatio(int $width, int $height): string
    {
        $ratio = $width / max(1, $height);
        $map = [
            '1:1' => 1.0, '2:3' => 0.667, '3:2' => 1.5, '3:4' => 0.75,
            '4:3' => 1.333, '4:5' => 0.8, '5:4' => 1.25, '9:16' => 0.5625, '16:9' => 1.777,
        ];

        $best = '1:1';
        $distance = PHP_FLOAT_MAX;
        foreach ($map as $label => $value) {
            if (abs($value - $ratio) < $distance) {
                $distance = abs($value - $ratio);
                $best = $label;
            }
        }

        return $best;
    }

    private function error(string $message, int $status): JsonResponse
    {
        return response()->json([
            'error' => ['message' => $message, 'type' => 'image_error', 'code' => 'image_error'],
        ], $status);
    }
}
