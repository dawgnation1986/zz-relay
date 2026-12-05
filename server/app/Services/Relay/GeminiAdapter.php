<?php

namespace App\Services\Relay;

class GeminiAdapter
{
    public static function buildChatBody(array $payload, string $model): array
    {
        $contents = [];
        $systemText = '';
        $toolNames = [];

        foreach ($payload['messages'] ?? [] as $message) {
            $role = $message['role'] ?? 'user';
            $content = $message['content'] ?? '';

            if ($role === 'system' || $role === 'developer') {
                $systemText .= ($systemText === '' ? '' : "\n\n").self::flattenContent($content);
                continue;
            }

            if ($role === 'tool') {
                $name = (string) ($message['name'] ?? $toolNames[(string) ($message['tool_call_id'] ?? '')] ?? 'tool');
                $part = ['functionResponse' => [
                    'name' => $name,
                    'response' => ['result' => self::flattenContent($content)],
                ]];

                if ($contents !== [] && end($contents)['role'] === 'user') {
                    $contents[count($contents) - 1]['parts'][] = $part;
                } else {
                    $contents[] = ['role' => 'user', 'parts' => [$part]];
                }

                continue;
            }

            $role = $role === 'assistant' ? 'model' : 'user';
            $parts = self::contentParts($content);

            if ($role === 'model' && ! empty($message['tool_calls']) && is_array($message['tool_calls'])) {
                foreach ($message['tool_calls'] as $call) {
                    $function = $call['function'] ?? [];
                    $arguments = $function['arguments'] ?? '{}';
                    $args = is_string($arguments) ? json_decode($arguments, true) : $arguments;
                    $name = (string) ($function['name'] ?? '');
                    $toolNames[(string) ($call['id'] ?? '')] = $name;
                    $parts[] = ['functionCall' => [
                        'name' => $name,
                        'args' => is_array($args) ? $args : new \stdClass,
                    ]];
                }
            }

            if ($parts === []) {
                $parts[] = ['text' => ''];
            }

            if ($contents !== [] && end($contents)['role'] === $role) {
                $contents[count($contents) - 1]['parts'] = array_merge($contents[count($contents) - 1]['parts'], $parts);
                continue;
            }

            $contents[] = ['role' => $role, 'parts' => $parts];
        }

        if ($contents === []) {
            $contents[] = ['role' => 'user', 'parts' => [['text' => '你好']]];
        }

        if ($contents[0]['role'] !== 'user') {
            array_unshift($contents, ['role' => 'user', 'parts' => [['text' => '继续']]]);
        }

        $body = ['contents' => $contents];

        if ($systemText !== '') {
            $body['systemInstruction'] = ['parts' => [['text' => $systemText]]];
        }

        $config = [];
        foreach (['temperature' => 'temperature', 'top_p' => 'topP', 'max_tokens' => 'maxOutputTokens', 'max_completion_tokens' => 'maxOutputTokens'] as $from => $to) {
            if (isset($payload[$from]) && ! isset($config[$to])) {
                $config[$to] = $payload[$from];
            }
        }

        if (isset($payload['top_k'])) {
            $config['topK'] = $payload['top_k'];
        }

        if (! empty($payload['stop'])) {
            $config['stopSequences'] = is_array($payload['stop']) ? array_values($payload['stop']) : [$payload['stop']];
        }

        if (isset($payload['thinking_level'])) {
            $config['thinkingConfig'] = ['thinkingLevel' => (string) $payload['thinking_level']];
        } elseif (isset($payload['reasoning_effort'])) {
            $level = match ((string) $payload['reasoning_effort']) {
                'low', 'minimal' => 'LOW',
                'high' => 'HIGH',
                default => 'MEDIUM',
            };
            $config['thinkingConfig'] = ['thinkingLevel' => $level];
        } elseif (isset($payload['thinking_budget'])) {
            $config['thinkingConfig'] = ['thinkingBudget' => (int) $payload['thinking_budget']];
        }

        if ($config !== []) {
            $body['generationConfig'] = $config;
        }

        if (! empty($payload['tools']) && is_array($payload['tools'])) {
            $declarations = [];

            foreach ($payload['tools'] as $tool) {
                $function = $tool['function'] ?? $tool;

                if (! is_array($function) || empty($function['name'])) {
                    continue;
                }

                $declarations[] = [
                    'name' => (string) $function['name'],
                    'description' => (string) ($function['description'] ?? ''),
                    'parameters' => $function['parameters'] ?? ['type' => 'object', 'properties' => new \stdClass],
                ];
            }

            if ($declarations !== []) {
                $body['tools'] = [['functionDeclarations' => $declarations]];
            }
        }

        if (isset($payload['tool_choice'])) {
            $choice = $payload['tool_choice'];
            $mode = 'AUTO';

            if ($choice === 'required') {
                $mode = 'ANY';
            } elseif ($choice === 'none') {
                $mode = 'NONE';
            }

            $body['toolConfig'] = ['functionCallingConfig' => ['mode' => $mode]];
        }

        return $body;
    }

    /**
     * OpenAI content -> Gemini parts（支持文本与图片）。
     *
     * @return array<int, array>
     */
    private static function contentParts(mixed $content): array
    {
        if (is_string($content) || is_numeric($content)) {
            return [['text' => (string) $content]];
        }

        if (! is_array($content)) {
            return [];
        }

        $parts = [];

        foreach ($content as $part) {
            if (is_string($part)) {
                $parts[] = ['text' => $part];
                continue;
            }

            if (! is_array($part)) {
                continue;
            }

            $type = $part['type'] ?? '';

            if ($type === 'text' && isset($part['text'])) {
                $parts[] = ['text' => (string) $part['text']];
                continue;
            }

            if ($type === 'image_url') {
                $url = $part['image_url']['url'] ?? $part['url'] ?? '';

                if (! is_string($url) || $url === '') {
                    continue;
                }

                if (preg_match('#^data:([^;]+);base64,(.+)$#s', $url, $m)) {
                    $parts[] = ['inlineData' => ['mimeType' => $m[1], 'data' => $m[2]]];
                } else {
                    $mime = 'image/jpeg';
                    if (preg_match('#\.(png|jpe?g|webp|gif)(\?|$)#i', $url, $ext)) {
                        $mime = 'image/'.strtolower($ext[1] === 'jpg' || $ext[1] === 'jpeg' ? 'jpeg' : $ext[1]);
                    }
                    $parts[] = ['fileData' => ['mimeType' => $mime, 'fileUri' => $url]];
                }
            }
        }

        return $parts;
    }

    public static function toOpenAiResponse(array $response, string $model): array
    {
        $candidate = $response['candidates'][0] ?? [];
        $parts = $candidate['content']['parts'] ?? [];
        $text = '';
        $reasoning = '';
        $toolCalls = [];

        foreach ($parts as $part) {
            if (isset($part['text'])) {
                if (! empty($part['thought'])) {
                    $reasoning .= $part['text'];
                } else {
                    $text .= $part['text'];
                }
            }

            if (isset($part['functionCall'])) {
                $toolCalls[] = [
                    'id' => 'call_'.bin2hex(random_bytes(6)),
                    'type' => 'function',
                    'function' => [
                        'name' => (string) ($part['functionCall']['name'] ?? ''),
                        'arguments' => json_encode($part['functionCall']['args'] ?? new \stdClass, JSON_UNESCAPED_UNICODE),
                    ],
                ];
            }
        }

        $message = ['role' => 'assistant', 'content' => $text];

        if ($toolCalls !== []) {
            $message['tool_calls'] = $toolCalls;
        }

        if ($reasoning !== '') {
            $message['reasoning_content'] = $reasoning;
        }

        return [
            'id' => 'chatcmpl-'.($response['responseId'] ?? uniqid()),
            'object' => 'chat.completion',
            'created' => time(),
            'model' => $model,
            'choices' => [[
                'index' => 0,
                'message' => $message,
                'finish_reason' => $toolCalls !== [] ? 'tool_calls' : self::mapFinishReason($candidate['finishReason'] ?? 'STOP'),
            ]],
            'usage' => self::usage($response['usageMetadata'] ?? []),
        ];
    }

    public static function usage(array $metadata): array
    {
        $prompt = (int) ($metadata['promptTokenCount'] ?? 0);
        $completion = (int) ($metadata['candidatesTokenCount'] ?? 0);
        $cached = (int) ($metadata['cachedContentTokenCount'] ?? 0);

        return [
            'prompt_tokens' => $prompt,
            'context_tokens' => $prompt,
            'cached_tokens' => $cached,
            'cache_creation_tokens' => 0,
            'completion_tokens' => $completion,
            'total_tokens' => (int) ($metadata['totalTokenCount'] ?? ($prompt + $completion)),
        ];
    }

    public static function mapFinishReason(?string $reason): string
    {
        return match ($reason) {
            'MAX_TOKENS' => 'length',
            'SAFETY', 'RECITATION', 'BLOCKLIST', 'PROHIBITED_CONTENT' => 'content_filter',
            default => 'stop',
        };
    }

    /**
     * @param  array  $ctx  ['id','created','model','usage','text','finish']
     * @return array<int, array>
     */
    public static function translateStreamEvent(array $event, array &$ctx): array
    {
        $chunks = [];
        $candidate = $event['candidates'][0] ?? null;
        $text = '';

        if (is_array($candidate)) {
            foreach ($candidate['content']['parts'] ?? [] as $part) {
                if (isset($part['text'])) {
                    if (! empty($part['thought'])) {
                        $ctx['reasoning'] = ($ctx['reasoning'] ?? '').$part['text'];
                        $chunks[] = self::chunk($ctx, ['reasoning_content' => $part['text']], null);
                    } else {
                        $text .= $part['text'];
                    }
                }

                if (isset($part['functionCall'])) {
                    $ctx['finish'] = 'tool_calls';
                    $chunks[] = self::chunk($ctx, ['tool_calls' => [[
                        'index' => 0,
                        'id' => 'call_'.bin2hex(random_bytes(6)),
                        'type' => 'function',
                        'function' => [
                            'name' => (string) ($part['functionCall']['name'] ?? ''),
                            'arguments' => json_encode($part['functionCall']['args'] ?? new \stdClass, JSON_UNESCAPED_UNICODE),
                        ],
                    ]]], null);
                }
            }

            if (isset($candidate['finishReason']) && ($ctx['finish'] ?? null) !== 'tool_calls') {
                $ctx['finish'] = self::mapFinishReason($candidate['finishReason']);
            }
        }

        if (isset($event['usageMetadata'])) {
            $ctx['usage'] = self::usage($event['usageMetadata']);
        }

        if ($text !== '') {
            $ctx['text'] .= $text;
            $chunks[] = self::chunk($ctx, ['content' => $text], null);
        }

        return $chunks;
    }

    public static function finalChunk(array &$ctx): array
    {
        $ctx['usage']['total_tokens'] = (int) ($ctx['usage']['prompt_tokens'] ?? 0) + (int) ($ctx['usage']['completion_tokens'] ?? 0);

        return self::chunk($ctx, [], $ctx['finish'] ?: 'stop', true);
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
