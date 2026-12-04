<?php

namespace App\Services\Relay;

use App\Models\Channel;

class UpstreamRequest
{
    public string $url = '';

    /** @var array<int, string> */
    public array $headers = [];

    public array $body = [];

    public string $adapter = 'openai';

    public static function build(
        Channel $channel,
        string $endpoint,
        array $payload,
        bool $stream,
        ?string $anthropicVersion = null
    ): self {
        $request = new self;
        $model = (string) ($payload['model'] ?? '');
        $upstreamModel = $channel->upstreamModel($model);
        $base = rtrim((string) $channel->base_url, '/');

        $request->adapter = match ($channel->type) {
            'anthropic' => 'anthropic',
            'gemini' => 'gemini',
            default => 'openai',
        };

        if ($request->adapter === 'anthropic' && $endpoint === 'chat') {
            $request->body = AnthropicAdapter::buildChatBody($payload, $upstreamModel, $stream);
            $request->url = self::joinUrl($base, '/v1/messages');
            $request->headers = self::anthropicHeaders((string) $channel->api_key, $anthropicVersion);
        } elseif ($request->adapter === 'gemini' && $endpoint === 'chat') {
            $action = $stream ? ':streamGenerateContent?alt=sse' : ':generateContent';
            $request->url = self::geminiUrl($base, $upstreamModel, $action);
            $request->body = GeminiAdapter::buildChatBody($payload, $upstreamModel);
            $request->headers = [
                'Content-Type: application/json',
                'x-goog-api-key: '.$channel->api_key,
            ];
        } else {
            $request->body = $payload;
            $request->body['model'] = $upstreamModel;

            if ($stream && ! isset($request->body['stream_options'])) {
                $request->body['stream_options'] = ['include_usage' => true];
            }

            $request->url = self::urlFor($channel, $base, $upstreamModel, $endpoint);
            $request->headers = self::openAiHeaders($channel, (string) $channel->api_key);
        }

        if ($stream) {
            $request->headers[] = 'Accept: text/event-stream';
        }

        return $request;
    }

    public static function openAiHeaders(Channel $channel, string $key): array
    {
        if ($channel->type === 'azure') {
            return [
                'Content-Type: application/json',
                'api-key: '.$key,
            ];
        }

        return [
            'Content-Type: application/json',
            'Authorization: Bearer '.$key,
        ];
    }

    public static function anthropicHeaders(string $key, ?string $version = null): array
    {
        return [
            'Content-Type: application/json',
            'x-api-key: '.$key,
            'anthropic-version: '.($version ?: '2023-06-01'),
        ];
    }

    public static function joinUrl(string $base, string $path): string
    {
        $base = rtrim($base, '/');

        foreach (['/chat/completions', '/completions', '/embeddings', '/images/generations', '/messages'] as $suffix) {
            if (str_ends_with($base, $suffix)) {
                return $base;
            }
        }

        if (str_ends_with($base, '/v1') && str_starts_with($path, '/v1/')) {
            return $base.substr($path, 3);
        }

        return $base.$path;
    }

    private static function urlFor(Channel $channel, string $base, string $model, string $endpoint): string
    {
        $path = match ($endpoint) {
            'chat' => '/v1/chat/completions',
            'completions' => '/v1/completions',
            'embeddings' => '/v1/embeddings',
            'images' => '/v1/images/generations',
            'messages' => '/v1/messages',
            default => '/v1/chat/completions',
        };

        if ($channel->type === 'azure') {
            if (str_contains($base, '/deployments/')) {
                return $base.$path;
            }

            $version = '2024-06-01';
            $query = '';
            if (str_contains($base, '?')) {
                [$base, $query] = explode('?', $base, 2);
                $version = $query;
            }

            return rtrim($base, '/').'/openai/deployments/'.rawurlencode($model).$path.'?api-version='.$version;
        }

        return self::joinUrl($base, $path);
    }

    private static function geminiUrl(string $base, string $model, string $action): string
    {
        $base = rtrim($base, '/');

        if (str_ends_with($base, '/v1beta') || str_ends_with($base, '/v1')) {
            return $base.'/models/'.rawurlencode($model).$action;
        }

        return $base.'/v1beta/models/'.rawurlencode($model).$action;
    }
}
