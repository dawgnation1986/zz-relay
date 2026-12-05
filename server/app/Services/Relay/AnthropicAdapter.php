<?php

namespace App\Services\Relay;

class AnthropicAdapter
{
    public static function buildChatBody(array $payload, string $model, bool $stream): array
    {
        $messages = [];
        $system = '';

        foreach ($payload['messages'] ?? [] as $message) {
            $role = $message['role'] ?? 'user';
            $content = $message['content'] ?? '';

            if ($role === 'system' || $role === 'developer') {
                $text = self::flattenContent($content);
                $system .= ($system === '' ? '' : "\n\n").$text;
                continue;
            }

            if ($role === 'tool') {
                $block = [
                    'type' => 'tool_result',
                    'tool_use_id' => (string) ($message['tool_call_id'] ?? ''),
                    'content' => self::flattenContent($content),
                ];

                if ($messages !== [] && end($messages)['role'] === 'user') {
                    $messages[count($messages) - 1]['content'][] = $block;
                } else {
                    $messages[] = ['role' => 'user', 'content' => [$block]];
                }

                continue;
            }

            $role = $role === 'assistant' ? 'assistant' : 'user';
            $blocks = self::contentBlocks($content);

            if ($role === 'assistant' && ! empty($message['tool_calls']) && is_array($message['tool_calls'])) {
                foreach ($message['tool_calls'] as $call) {
                    $function = $call['function'] ?? [];
                    $arguments = $function['arguments'] ?? '{}';
                    $input = is_string($arguments) ? json_decode($arguments, true) : $arguments;
                    $blocks[] = [
                        'type' => 'tool_use',
                        'id' => (string) ($call['id'] ?? 'toolu_'.uniqid()),
                        'name' => (string) ($function['name'] ?? ''),
                        'input' => is_array($input) ? $input : new \stdClass,
                    ];
                }
            }

            if ($blocks === []) {
                $blocks[] = ['type' => 'text', 'text' => ''];
            }

            if ($messages !== [] && end($messages)['role'] === $role) {
                $messages[count($messages) - 1]['content'] = array_merge($messages[count($messages) - 1]['content'], $blocks);
                continue;
            }

            $messages[] = ['role' => $role, 'content' => $blocks];
        }

        if ($messages === []) {
            $messages[] = ['role' => 'user', 'content' => [['type' => 'text', 'text' => '你好']]];
        }

        if ($messages[0]['role'] !== 'user') {
            array_unshift($messages, ['role' => 'user', 'content' => [['type' => 'text', 'text' => '继续']]]);
        }

        $maxTokens = (int) ($payload['max_tokens'] ?? $payload['max_completion_tokens'] ?? 4096);
        $body = [
            'model' => $model,
            'messages' => $messages,
            'max_tokens' => $maxTokens,
            'stream' => $stream,
        ];

        if ($system !== '') {
            $body['system'] = $system;
        }

        foreach (['temperature', 'top_p'] as $key) {
            if (isset($payload[$key])) {
                $body[$key] = $payload[$key];
            }
        }

        if (! empty($payload['stop'])) {
            $body['stop_sequences'] = is_array($payload['stop']) ? array_values($payload['stop']) : [$payload['stop']];
        }

        if (! empty($payload['tools']) && is_array($payload['tools'])) {
            $tools = [];

            foreach ($payload['tools'] as $tool) {
                $function = $tool['function'] ?? $tool;

                if (! is_array($function) || empty($function['name'])) {
                    continue;
                }

                $tools[] = [
                    'name' => (string) $function['name'],
                    'description' => (string) ($function['description'] ?? ''),
                    'input_schema' => $function['parameters'] ?? ['type' => 'object', 'properties' => new \stdClass],
                ];
            }

            if ($tools !== []) {
                $body['tools'] = $tools;
            }
        }

        if (isset($payload['tool_choice'])) {
            $choice = $payload['tool_choice'];

            if ($choice === 'required') {
                $body['tool_choice'] = ['type' => 'any'];
            } elseif ($choice === 'auto') {
                $body['tool_choice'] = ['type' => 'auto'];
            } elseif (is_array($choice) && isset($choice['function']['name'])) {
                $body['tool_choice'] = ['type' => 'tool', 'name' => (string) $choice['function']['name']];
            }
        }

        if (isset($payload['thinking']) && is_array($payload['thinking'])) {
            $body['thinking'] = $payload['thinking'];
        } elseif (isset($payload['reasoning_effort'])) {
            $budget = match ((string) $payload['reasoning_effort']) {
                'low', 'minimal' => 1024,
                'high' => 8192,
                default => 4096,
            };
            $body['thinking'] = ['type' => 'enabled', 'budget_tokens' => $budget];
            $body['max_tokens'] = max((int) $body['max_tokens'], $budget + 1024);
        }

        return $body;
    }

    /**
     * OpenAI 的 content（字符串或多模态数组）转 Anthropic content blocks。
     *
     * @return array<int, array>
     */
    private static function contentBlocks(mixed $content): array
    {
        if (is_string($content) || is_numeric($content)) {
            return [['type' => 'text', 'text' => (string) $content]];
        }

        if (! is_array($content)) {
            return [];
        }

        $blocks = [];

        foreach ($content as $part) {
            if (is_string($part)) {
                $blocks[] = ['type' => 'text', 'text' => $part];
                continue;
            }

            if (! is_array($part)) {
                continue;
            }

            $type = $part['type'] ?? '';

            if ($type === 'text' && isset($part['text'])) {
                $blocks[] = ['type' => 'text', 'text' => (string) $part['text']];
                continue;
            }

            if ($type === 'image_url') {
                $url = $part['image_url']['url'] ?? $part['url'] ?? '';

                if (! is_string($url) || $url === '') {
                    continue;
                }

                if (preg_match('#^data:([^;]+);base64,(.+)$#s', $url, $m)) {
                    $blocks[] = [
                        'type' => 'image',
                        'source' => ['type' => 'base64', 'media_type' => $m[1], 'data' => $m[2]],
                    ];
                } else {
                    $blocks[] = [
                        'type' => 'image',
                        'source' => ['type' => 'url', 'url' => $url],
                    ];
                }
            }
        }

        return $blocks;
    }

    public static function flattenContent(mixed $content): string
    {
        if (is_string($content) || is_numeric($content)) {
            return (string) $content;
        }

        if (! is_array($content)) {
            return '';
        }

        $texts = [];

        foreach ($content as $part) {
            if (is_string($part)) {
                $texts[] = $part;
            } elseif (is_array($part)) {
                if (isset($part['text']) && is_string($part['text'])) {
                    $texts[] = $part['text'];
                } elseif (($part['type'] ?? '') === 'image_url') {
                    $texts[] = '[图片]';
                }
            }
        }

        return implode("\n", $texts);
    }

    public static function toOpenAiResponse(array $response, string $model): array
    {
        $text = '';
        $reasoning = '';
        $toolCalls = [];

        foreach ($response['content'] ?? [] as $block) {
            if (($block['type'] ?? '') === 'text') {
                $text .= $block['text'] ?? '';
            } elseif (($block['type'] ?? '') === 'thinking') {
                $reasoning .= $block['thinking'] ?? '';
            } elseif (($block['type'] ?? '') === 'tool_use') {
                $toolCalls[] = [
                    'id' => $block['id'] ?? 'call_'.uniqid(),
                    'type' => 'function',
                    'function' => [
                        'name' => $block['name'] ?? '',
                        'arguments' => json_encode($block['input'] ?? new \stdClass, JSON_UNESCAPED_UNICODE),
                    ],
                ];
            }
        }

        $usage = self::usageFromResponse($response);
        $message = ['role' => 'assistant', 'content' => $text];

        if ($toolCalls !== []) {
            $message['tool_calls'] = $toolCalls;
        }

        if ($reasoning !== '') {
            $message['reasoning_content'] = $reasoning;
        }

        return [
            'id' => $response['id'] ?? 'chatcmpl-'.uniqid(),
            'object' => 'chat.completion',
            'created' => time(),
            'model' => $model,
            'choices' => [[
                'index' => 0,
                'message' => $message,
                'finish_reason' => self::mapFinishReason($response['stop_reason'] ?? 'end_turn'),
            ]],
            'usage' => $usage,
        ];
    }

    public static function usageFromResponse(array $response): array
    {
        $cacheRead = (int) ($response['usage']['cache_read_input_tokens'] ?? 0);
        $cacheCreation = (int) ($response['usage']['cache_creation_input_tokens'] ?? 0);
        $prompt = (int) ($response['usage']['input_tokens'] ?? 0) + $cacheCreation + $cacheRead;
        $completion = (int) ($response['usage']['output_tokens'] ?? 0);

        return [
            'prompt_tokens' => $prompt,
            'context_tokens' => $prompt,
            'cached_tokens' => $cacheRead,
            'cache_creation_tokens' => $cacheCreation,
            'completion_tokens' => $completion,
            'total_tokens' => $prompt + $completion,
        ];
    }

    public static function mapFinishReason(?string $reason): string
    {
        return match ($reason) {
            'max_tokens' => 'length',
            'tool_use' => 'tool_calls',
            'refusal' => 'content_filter',
            default => 'stop',
        };
    }

    /**
     * 把一条 Anthropic SSE 事件翻译成 OpenAI 流式 chunk 列表。
     *
     * @param  array  $ctx  ['id','created','model','usage','text','finish','started']
     * @return array<int, array>
     */
    public static function translateStreamEvent(array $event, array &$ctx): array
    {
        $type = $event['type'] ?? '';
        $chunks = [];

        if ($type === 'message_start') {
            $message = $event['message'] ?? [];
            $cacheRead = (int) ($message['usage']['cache_read_input_tokens'] ?? 0);
            $cacheCreation = (int) ($message['usage']['cache_creation_input_tokens'] ?? 0);
            $ctx['id'] = $message['id'] ?? $ctx['id'];
            $ctx['usage']['prompt_tokens'] = (int) ($message['usage']['input_tokens'] ?? 0)
                + $cacheCreation + $cacheRead;
            $ctx['usage']['context_tokens'] = $ctx['usage']['prompt_tokens'];
            $ctx['usage']['cached_tokens'] = $cacheRead;
            $ctx['usage']['cache_creation_tokens'] = $cacheCreation;
            $ctx['started'] = true;
            $chunks[] = self::chunk($ctx, ['role' => 'assistant', 'content' => ''], null);
        }

        if ($type === 'content_block_delta') {
            $delta = $event['delta'] ?? [];

            if (($delta['type'] ?? '') === 'text_delta') {
                $text = (string) ($delta['text'] ?? '');
                $ctx['text'] .= $text;
                $chunks[] = self::chunk($ctx, ['content' => $text], null);
            } elseif (($delta['type'] ?? '') === 'thinking_delta') {
                $thinking = (string) ($delta['thinking'] ?? '');
                $ctx['reasoning'] = ($ctx['reasoning'] ?? '').$thinking;
                $chunks[] = self::chunk($ctx, ['reasoning_content' => $thinking], null);
            }
        }

        if ($type === 'message_delta') {
            $ctx['usage']['completion_tokens'] = (int) ($event['usage']['output_tokens'] ?? $ctx['usage']['completion_tokens'] ?? 0);
            $ctx['finish'] = self::mapFinishReason($event['delta']['stop_reason'] ?? null);
        }

        if ($type === 'message_stop') {
            $ctx['usage']['total_tokens'] = (int) ($ctx['usage']['prompt_tokens'] ?? 0) + (int) ($ctx['usage']['completion_tokens'] ?? 0);
            $chunks[] = self::chunk($ctx, [], $ctx['finish'] ?: 'stop', true);
        }

        return $chunks;
    }

    private static function chunk(array $ctx, array $delta, ?string $finish, bool $withUsage = false): array
    {
        $chunk = [
            'id' => $ctx['id'] ?? 'chatcmpl-stream',
            'object' => 'chat.completion.chunk',
            'created' => $ctx['created'] ?? time(),
            'model' => $ctx['model'] ?? '',
            'choices' => [[
                'index' => 0,
                'delta' => $delta,
                'finish_reason' => $finish,
            ]],
        ];

        if ($withUsage) {
            $usage = $ctx['usage'] ?? [];
            $chunk['usage'] = [
                'prompt_tokens' => (int) ($usage['prompt_tokens'] ?? 0),
                'completion_tokens' => (int) ($usage['completion_tokens'] ?? 0),
                'total_tokens' => (int) ($usage['total_tokens'] ?? 0),
            ];
        }

        return $chunk;
    }
}
