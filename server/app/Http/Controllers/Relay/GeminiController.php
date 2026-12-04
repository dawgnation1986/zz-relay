<?php

namespace App\Http\Controllers\Relay;

use App\Http\Controllers\Controller;
use App\Services\Relay\RelayEngine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Gemini 原生 generateContent / streamGenerateContent 入口。
 * 内部转换为 OpenAI Chat 请求，再把结果映射回 Gemini JSON。
 */
class GeminiController extends Controller
{
    public function __construct(private readonly RelayEngine $engine)
    {
    }

    public function generate(Request $request, string $modelAction): Response
    {
        [$model, $action] = $this->parseModelAction($modelAction);
        $stream = $action === 'streamGenerateContent';

        if ($model === '') {
            return $this->error('缺少模型名称', 400, 'INVALID_ARGUMENT');
        }

        $input = json_decode($request->getContent(), true);
        if (! is_array($input)) {
            return $this->error('请求体必须是合法的 JSON', 400, 'INVALID_ARGUMENT');
        }

        $chat = $this->toChatPayload($input, $model);
        $chat['stream'] = false;

        $result = $this->engine->handlePayload($chat, $request, $request->attributes->get('relay_token'), 'chat');

        if (! $result instanceof JsonResponse || $result->getStatusCode() >= 400) {
            return $result;
        }

        $body = $result->getData(true);
        $gemini = $this->toGeminiResponse($body);

        if (! $stream) {
            return response()->json($gemini, 200, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return $this->stream($gemini);
    }

    private function parseModelAction(string $value): array
    {
        $value = rawurldecode($value);
        $pos = strrpos($value, ':');

        if ($pos === false) {
            return [$value, 'generateContent'];
        }

        return [substr($value, 0, $pos), substr($value, $pos + 1)];
    }

    private function toChatPayload(array $input, string $model): array
    {
        $messages = [];
        $system = $input['systemInstruction']['parts'] ?? $input['system_instruction']['parts'] ?? null;

        if (is_array($system)) {
            $text = '';
            foreach ($system as $part) {
                if (is_array($part) && isset($part['text'])) {
                    $text .= (string) $part['text'];
                }
            }
            if ($text !== '') {
                $messages[] = ['role' => 'system', 'content' => $text];
            }
        }

        foreach ($input['contents'] ?? [] as $content) {
            if (! is_array($content)) {
                continue;
            }

            $role = ($content['role'] ?? 'user') === 'model' ? 'assistant' : 'user';
            $parts = [];
            foreach ($content['parts'] ?? [] as $part) {
                if (! is_array($part)) {
                    continue;
                }
                if (isset($part['text'])) {
                    $parts[] = ['type' => 'text', 'text' => (string) $part['text']];
                } elseif (isset($part['inlineData']['data'])) {
                    $mime = $part['inlineData']['mimeType'] ?? 'image/png';
                    $parts[] = [
                        'type' => 'image_url',
                        'image_url' => ['url' => 'data:'.$mime.';base64,'.$part['inlineData']['data']],
                    ];
                }
            }

            $messages[] = [
                'role' => $role,
                'content' => count($parts) === 1 && ($parts[0]['type'] ?? '') === 'text' ? $parts[0]['text'] : $parts,
            ];
        }

        $payload = ['model' => $model, 'messages' => $messages];

        $config = $input['generationConfig'] ?? $input['generation_config'] ?? [];
        if (is_array($config)) {
            if (isset($config['temperature'])) {
                $payload['temperature'] = $config['temperature'];
            }
            if (isset($config['topP'])) {
                $payload['top_p'] = $config['topP'];
            }
            if (isset($config['maxOutputTokens'])) {
                $payload['max_tokens'] = $config['maxOutputTokens'];
            }
            if (isset($config['stopSequences'])) {
                $payload['stop'] = $config['stopSequences'];
            }
        }

        return $payload;
    }

    private function toGeminiResponse(array $body): array
    {
        $choice = $body['choices'][0] ?? [];
        $message = $choice['message'] ?? [];
        $text = $message['content'] ?? '';

        if (is_array($text)) {
            $text = implode('', array_map(fn ($part) => is_array($part) ? (string) ($part['text'] ?? '') : (string) $part, $text));
        }

        $finish = (string) ($choice['finish_reason'] ?? 'stop');
        $finishReason = match ($finish) {
            'length' => 'MAX_TOKENS',
            'content_filter' => 'SAFETY',
            default => 'STOP',
        };

        $usage = $body['usage'] ?? [];

        return [
            'candidates' => [[
                'content' => [
                    'parts' => [['text' => (string) $text]],
                    'role' => 'model',
                ],
                'finishReason' => $finishReason,
                'index' => 0,
            ]],
            'usageMetadata' => [
                'promptTokenCount' => (int) ($usage['prompt_tokens'] ?? 0),
                'candidatesTokenCount' => (int) ($usage['completion_tokens'] ?? 0),
                'totalTokenCount' => (int) ($usage['total_tokens'] ?? 0),
            ],
            'modelVersion' => (string) ($body['model'] ?? ''),
        ];
    }

    private function stream(array $gemini): StreamedResponse
    {
        return response()->stream(function () use ($gemini) {
            @set_time_limit(0);
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            ob_implicit_flush(true);

            echo 'data: '.json_encode($gemini, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n\n";
            @ob_flush();
            flush();
        }, 200, [
            'Content-Type' => 'text/event-stream; charset=utf-8',
            'Cache-Control' => 'no-cache, no-transform',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    private function error(string $message, int $status, string $statusText): JsonResponse
    {
        return response()->json([
            'error' => ['code' => $status, 'message' => $message, 'status' => $statusText],
        ], $status);
    }
}
