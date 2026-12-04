<?php

namespace App\Http\Controllers\Relay;

use App\Http\Controllers\Controller;
use App\Services\Relay\RelayEngine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ResponsesController extends Controller
{
    public function __construct(private readonly RelayEngine $engine)
    {
    }

    public function create(Request $request): Response
    {
        $input = json_decode($request->getContent(), true);

        if (! is_array($input)) {
            return response()->json(['error' => ['message' => '请求体必须是合法的 JSON', 'type' => 'invalid_request_error']], 400);
        }

        $model = trim((string) ($input['model'] ?? ''));
        if ($model === '') {
            return response()->json(['error' => ['message' => '缺少 model 参数', 'type' => 'invalid_request_error']], 400);
        }

        $stream = (bool) ($input['stream'] ?? false);
        $chat = $this->toChatPayload($input);
        $chat['stream'] = false;

        $result = $this->engine->handlePayload($chat, $request, $request->attributes->get('relay_token'), 'chat');

        if (! $result instanceof JsonResponse || $result->getStatusCode() >= 400) {
            return $result;
        }

        $body = $result->getData(true);
        $response = $this->toResponseObject($body, $model, $input);

        if (! $stream) {
            return response()->json($response, 200, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return $this->stream($response);
    }

    private function toChatPayload(array $input): array
    {
        $messages = [];
        $instructions = $input['instructions'] ?? null;

        if (is_string($instructions) && trim($instructions) !== '') {
            $messages[] = ['role' => 'system', 'content' => $instructions];
        }

        $rawInput = $input['input'] ?? '';

        if (is_string($rawInput)) {
            $messages[] = ['role' => 'user', 'content' => $rawInput];
        } elseif (is_array($rawInput)) {
            foreach ($rawInput as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $role = (string) ($item['role'] ?? 'user');
                $content = $item['content'] ?? $item['text'] ?? '';

                if (is_array($content)) {
                    $parts = [];
                    foreach ($content as $part) {
                        if (! is_array($part)) {
                            continue;
                        }
                        $type = $part['type'] ?? '';
                        if ($type === 'input_text' || $type === 'output_text' || $type === 'text') {
                            $parts[] = ['type' => 'text', 'text' => (string) ($part['text'] ?? '')];
                        } elseif ($type === 'input_image') {
                            $url = $part['image_url'] ?? '';
                            if (is_array($url)) {
                                $url = $url['url'] ?? '';
                            }
                            if ($url !== '') {
                                $parts[] = ['type' => 'image_url', 'image_url' => ['url' => $url]];
                            }
                        }
                    }
                    $content = $parts;
                }

                $messages[] = ['role' => $role, 'content' => $content];
            }
        }

        if ($messages === []) {
            $messages[] = ['role' => 'user', 'content' => ''];
        }

        $payload = [
            'model' => $input['model'],
            'messages' => $messages,
        ];

        foreach (['temperature', 'top_p', 'max_output_tokens', 'parallel_tool_calls', 'user'] as $key) {
            if (array_key_exists($key, $input)) {
                $target = $key === 'max_output_tokens' ? 'max_tokens' : $key;
                $payload[$target] = $input[$key];
            }
        }

        if (! empty($input['tools']) && is_array($input['tools'])) {
            $tools = [];
            foreach ($input['tools'] as $tool) {
                if (! is_array($tool)) {
                    continue;
                }
                if (($tool['type'] ?? '') === 'function') {
                    $tools[] = [
                        'type' => 'function',
                        'function' => [
                            'name' => $tool['name'] ?? '',
                            'description' => $tool['description'] ?? '',
                            'parameters' => $tool['parameters'] ?? ['type' => 'object'],
                        ],
                    ];
                }
            }
            if ($tools !== []) {
                $payload['tools'] = $tools;
            }
        }

        if (array_key_exists('tool_choice', $input)) {
            $payload['tool_choice'] = $input['tool_choice'];
        }

        return $payload;
    }

    private function toResponseObject(array $body, string $model, array $input): array
    {
        $text = '';
        $output = [];

        foreach ($body['choices'] ?? [] as $choice) {
            $message = $choice['message'] ?? [];
            $content = $message['content'] ?? '';
            if (is_array($content)) {
                $content = implode('', array_map(fn ($part) => is_array($part) ? (string) ($part['text'] ?? '') : (string) $part, $content));
            }
            $text .= (string) $content;

            if ($text !== '') {
                $output[] = [
                    'id' => 'msg_'.bin2hex(random_bytes(8)),
                    'type' => 'message',
                    'status' => 'completed',
                    'role' => 'assistant',
                    'content' => [[
                        'type' => 'output_text',
                        'text' => $text,
                        'annotations' => [],
                    ]],
                ];
            }

            foreach ($message['tool_calls'] ?? [] as $call) {
                $output[] = [
                    'id' => $call['id'] ?? 'fc_'.bin2hex(random_bytes(6)),
                    'type' => 'function_call',
                    'status' => 'completed',
                    'call_id' => $call['id'] ?? '',
                    'name' => $call['function']['name'] ?? '',
                    'arguments' => $call['function']['arguments'] ?? '{}',
                ];
            }
        }

        $usage = $body['usage'] ?? [];

        return [
            'id' => 'resp_'.bin2hex(random_bytes(8)),
            'object' => 'response',
            'created_at' => time(),
            'status' => 'completed',
            'model' => $model,
            'output' => $output,
            'output_text' => $text,
            'parallel_tool_calls' => (bool) ($input['parallel_tool_calls'] ?? true),
            'tool_choice' => $input['tool_choice'] ?? 'auto',
            'tools' => $input['tools'] ?? [],
            'usage' => [
                'input_tokens' => (int) ($usage['prompt_tokens'] ?? 0),
                'output_tokens' => (int) ($usage['completion_tokens'] ?? 0),
                'total_tokens' => (int) ($usage['total_tokens'] ?? 0),
            ],
            'error' => null,
            'incomplete_details' => null,
        ];
    }

    private function stream(array $response): StreamedResponse
    {
        return response()->stream(function () use ($response) {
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

            $created = $response;
            $created['status'] = 'in_progress';
            $created['output'] = [];
            $emit('response.created', ['type' => 'response.created', 'response' => $created]);

            $item = $response['output'][0] ?? null;
            if ($item) {
                $emit('response.output_item.added', [
                    'type' => 'response.output_item.added',
                    'output_index' => 0,
                    'item' => ['id' => $item['id'], 'type' => 'message', 'status' => 'in_progress', 'role' => 'assistant', 'content' => []],
                ]);

                $text = (string) ($response['output_text'] ?? '');
                if ($text !== '') {
                    $emit('response.output_text.delta', [
                        'type' => 'response.output_text.delta',
                        'item_id' => $item['id'],
                        'output_index' => 0,
                        'content_index' => 0,
                        'delta' => $text,
                    ]);
                }

                $emit('response.output_text.done', [
                    'type' => 'response.output_text.done',
                    'item_id' => $item['id'],
                    'output_index' => 0,
                    'content_index' => 0,
                    'text' => $text,
                ]);
            }

            $emit('response.completed', ['type' => 'response.completed', 'response' => $response]);
        }, 200, [
            'Content-Type' => 'text/event-stream; charset=utf-8',
            'Cache-Control' => 'no-cache, no-transform',
            'X-Accel-Buffering' => 'no',
        ]);
    }
}
