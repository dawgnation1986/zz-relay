<?php

namespace App\Http\Controllers\Relay;

use App\Http\Controllers\Controller;
use App\Services\Relay\ChannelSelector;
use App\Services\Relay\RelayEngine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * /v1/messages 同时支持：
 *  - 原生 Anthropic 渠道（直接转发）
 *  - OpenAI 兼容渠道（Anthropic 请求/响应双向转换）
 */
class AnthropicController extends Controller
{
    public function __construct(
        private readonly RelayEngine $engine,
        private readonly ChannelSelector $selector
    ) {
    }

    public function messages(Request $request): Response
    {
        $input = json_decode($request->getContent(), true);

        if (! is_array($input)) {
            return $this->error('请求体必须是合法的 JSON', 'invalid_request_error', 400);
        }

        $model = trim((string) ($input['model'] ?? ''));
        if ($model === '') {
            return $this->error('缺少 model 参数', 'invalid_request_error', 400);
        }

        // 有 Anthropic 原生渠道时优先直连，保留 cache_control / thinking 等能力。
        if ($this->selector->candidates($model, 'messages')->isNotEmpty()) {
            return $this->engine->handle($request, $request->attributes->get('relay_token'), 'messages');
        }

        $stream = (bool) ($input['stream'] ?? false);
        $chat = $this->toChatPayload($input);
        $chat['stream'] = false;

        $result = $this->engine->handlePayload($chat, $request, $request->attributes->get('relay_token'), 'chat');

        if (! $result instanceof JsonResponse || $result->getStatusCode() >= 400) {
            return $result;
        }

        $body = $result->getData(true);
        $message = $this->toAnthropicResponse($body, $model, $input);

        if (! $stream) {
            return response()->json($message, 200, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return $this->stream($message);
    }

    public function countTokens(Request $request): JsonResponse
    {
        $payload = json_decode($request->getContent(), true) ?: [];
        $messages = is_array($payload['messages'] ?? null) ? $payload['messages'] : [];
        $tokens = 0;

        foreach ($messages as $message) {
            $content = $message['content'] ?? '';
            if (is_string($content)) {
                $tokens += \App\Services\Relay\TokenCounter::estimateText($content);
            } elseif (is_array($content)) {
                foreach ($content as $part) {
                    if (is_array($part) && isset($part['text'])) {
                        $tokens += \App\Services\Relay\TokenCounter::estimateText((string) $part['text']);
                    }
                }
            }
        }

        return response()->json(['input_tokens' => max(1, $tokens)]);
    }

    private function toChatPayload(array $input): array
    {
        $messages = [];
        $system = $input['system'] ?? '';

        if (is_array($system)) {
            $text = '';
            foreach ($system as $block) {
                if (is_array($block) && isset($block['text'])) {
                    $text .= (string) $block['text'];
                }
            }
            $system = $text;
        }

        if (is_string($system) && trim($system) !== '') {
            $messages[] = ['role' => 'system', 'content' => $system];
        }

        foreach ($input['messages'] ?? [] as $message) {
            if (! is_array($message)) {
                continue;
            }

            $role = (string) ($message['role'] ?? 'user');
            $content = $message['content'] ?? '';

            if (is_string($content)) {
                $messages[] = ['role' => $role, 'content' => $content];
                continue;
            }

            if (! is_array($content)) {
                continue;
            }

            $parts = [];
            $toolCalls = [];

            foreach ($content as $block) {
                if (! is_array($block)) {
                    continue;
                }

                $type = $block['type'] ?? '';
                if ($type === 'text') {
                    $parts[] = ['type' => 'text', 'text' => (string) ($block['text'] ?? '')];
                } elseif ($type === 'image') {
                    $source = $block['source'] ?? [];
                    if (($source['type'] ?? '') === 'base64') {
                        $parts[] = [
                            'type' => 'image_url',
                            'image_url' => ['url' => 'data:'.($source['media_type'] ?? 'image/png').';base64,'.($source['data'] ?? '')],
                        ];
                    } elseif (($source['type'] ?? '') === 'url') {
                        $parts[] = ['type' => 'image_url', 'image_url' => ['url' => $source['url'] ?? '']];
                    }
                } elseif ($type === 'tool_use') {
                    $toolCalls[] = [
                        'id' => $block['id'] ?? 'call_'.bin2hex(random_bytes(4)),
                        'type' => 'function',
                        'function' => [
                            'name' => $block['name'] ?? '',
                            'arguments' => json_encode($block['input'] ?? [], JSON_UNESCAPED_UNICODE),
                        ],
                    ];
                } elseif ($type === 'tool_result') {
                    $resultContent = $block['content'] ?? '';
                    if (is_array($resultContent)) {
                        $resultContent = implode('', array_map(fn ($part) => is_array($part) ? (string) ($part['text'] ?? '') : (string) $part, $resultContent));
                    }
                    $messages[] = [
                        'role' => 'tool',
                        'tool_call_id' => $block['tool_use_id'] ?? '',
                        'content' => (string) $resultContent,
                    ];
                }
            }

            $payloadMessage = ['role' => $role, 'content' => $parts === [] ? '' : $parts];
            if ($toolCalls !== []) {
                $payloadMessage['tool_calls'] = $toolCalls;
            }
            $messages[] = $payloadMessage;
        }

        $payload = [
            'model' => $input['model'],
            'messages' => $messages,
        ];

        foreach (['max_tokens', 'temperature', 'top_p', 'top_k'] as $key) {
            if (array_key_exists($key, $input)) {
                $payload[$key] = $input[$key];
            }
        }

        if (! empty($input['stop_sequences']) && is_array($input['stop_sequences'])) {
            $payload['stop'] = $input['stop_sequences'];
        }

        if (! empty($input['tools']) && is_array($input['tools'])) {
            $tools = [];
            foreach ($input['tools'] as $tool) {
                if (! is_array($tool)) {
                    continue;
                }
                $tools[] = [
                    'type' => 'function',
                    'function' => [
                        'name' => $tool['name'] ?? '',
                        'description' => $tool['description'] ?? '',
                        'parameters' => $tool['input_schema'] ?? ['type' => 'object'],
                    ],
                ];
            }
            $payload['tools'] = $tools;
        }

        return $payload;
    }

    private function toAnthropicResponse(array $body, string $model, array $input): array
    {
        $choice = $body['choices'][0] ?? [];
        $message = $choice['message'] ?? [];
        $content = [];

        $text = $message['content'] ?? '';
        if (is_array($text)) {
            $text = implode('', array_map(fn ($part) => is_array($part) ? (string) ($part['text'] ?? '') : (string) $part, $text));
        }

        if ((string) $text !== '') {
            $content[] = ['type' => 'text', 'text' => (string) $text];
        }

        foreach ($message['tool_calls'] ?? [] as $call) {
            $arguments = $call['function']['arguments'] ?? '{}';
            $decoded = json_decode((string) $arguments, true);
            $content[] = [
                'type' => 'tool_use',
                'id' => $call['id'] ?? 'toolu_'.bin2hex(random_bytes(6)),
                'name' => $call['function']['name'] ?? '',
                'input' => is_array($decoded) ? $decoded : ['raw' => $arguments],
            ];
        }

        if ($content === []) {
            $content[] = ['type' => 'text', 'text' => ''];
        }

        $finish = (string) ($choice['finish_reason'] ?? 'stop');
        $stopReason = match ($finish) {
            'length' => 'max_tokens',
            'tool_calls', 'function_call' => 'tool_use',
            'stop' => 'end_turn',
            default => 'end_turn',
        };

        $usage = $body['usage'] ?? [];

        return [
            'id' => 'msg_'.bin2hex(random_bytes(8)),
            'type' => 'message',
            'role' => 'assistant',
            'model' => $model,
            'content' => $content,
            'stop_reason' => $stopReason,
            'stop_sequence' => null,
            'usage' => [
                'input_tokens' => (int) ($usage['prompt_tokens'] ?? 0),
                'output_tokens' => (int) ($usage['completion_tokens'] ?? 0),
            ],
        ];
    }

    private function stream(array $message): StreamedResponse
    {
        return response()->stream(function () use ($message) {
            @set_time_limit(0);
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            ob_implicit_flush(true);

            $emit = function (string $event, array $data) {
                echo 'event: '.$event."\n";
                echo 'data: '.json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n\n";
                @ob_flush();
                flush();
            };

            $start = $message;
            $start['content'] = [];
            $start['stop_reason'] = null;
            $emit('message_start', ['type' => 'message_start', 'message' => $start]);

            $index = 0;
            foreach ($message['content'] as $block) {
                if (($block['type'] ?? '') !== 'text') {
                    continue;
                }

                $emit('content_block_start', [
                    'type' => 'content_block_start',
                    'index' => $index,
                    'content_block' => ['type' => 'text', 'text' => ''],
                ]);
                $emit('content_block_delta', [
                    'type' => 'content_block_delta',
                    'index' => $index,
                    'delta' => ['type' => 'text_delta', 'text' => $block['text'] ?? ''],
                ]);
                $emit('content_block_stop', ['type' => 'content_block_stop', 'index' => $index]);
                $index++;
            }

            $emit('message_delta', [
                'type' => 'message_delta',
                'delta' => ['stop_reason' => $message['stop_reason'], 'stop_sequence' => null],
                'usage' => ['output_tokens' => $message['usage']['output_tokens'] ?? 0],
            ]);
            $emit('message_stop', ['type' => 'message_stop']);
        }, 200, [
            'Content-Type' => 'text/event-stream; charset=utf-8',
            'Cache-Control' => 'no-cache, no-transform',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    private function error(string $message, string $type, int $status): JsonResponse
    {
        return response()->json([
            'type' => 'error',
            'error' => ['type' => $type, 'message' => $message],
        ], $status);
    }
}
