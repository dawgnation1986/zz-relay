<?php

/**
 * 本地模拟上游，仅用于开发联调。
 * 启动：php -S 127.0.0.1:9100 mock/upstream.php
 */

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$raw = file_get_contents('php://input');
$body = json_decode($raw, true) ?: [];
$model = $body['model'] ?? 'mock-model';
$stream = (bool) ($body['stream'] ?? false);

function json_response(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function sse(array $data): void
{
    echo 'data: '.json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n\n";
    @ob_flush();
    flush();
}

function sse_done(): void
{
    echo "data: [DONE]\n\n";
    @ob_flush();
    flush();
}

$reply = '你好，我是本地模拟上游。当前模型是 '.$model.'，这是一段用于测试流式转发的回复。';
$promptTokens = 12;
$completionTokens = 9;

if ($path === '/v1/models') {
    json_response([
        'object' => 'list',
        'data' => [
            ['id' => 'gpt-4o-mini', 'object' => 'model', 'created' => time(), 'owned_by' => 'mock'],
        ],
    ]);
}

if ($path === '/v1/chat/completions') {
    if ($stream) {
        header('Content-Type: text/event-stream; charset=utf-8');
        header('Cache-Control: no-cache');
        header('X-Accel-Buffering: no');

        sse([
            'id' => 'chatcmpl-mock', 'object' => 'chat.completion.chunk', 'created' => time(), 'model' => $model,
            'choices' => [['index' => 0, 'delta' => ['role' => 'assistant', 'content' => ''], 'finish_reason' => null]],
        ]);

        foreach (preg_split('//u', $reply, -1, PREG_SPLIT_NO_EMPTY) as $char) {
            sse([
                'id' => 'chatcmpl-mock', 'object' => 'chat.completion.chunk', 'created' => time(), 'model' => $model,
                'choices' => [['index' => 0, 'delta' => ['content' => $char], 'finish_reason' => null]],
            ]);
            usleep(3000);
        }

        sse([
            'id' => 'chatcmpl-mock', 'object' => 'chat.completion.chunk', 'created' => time(), 'model' => $model,
            'choices' => [['index' => 0, 'delta' => [], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => $promptTokens, 'completion_tokens' => $completionTokens, 'total_tokens' => $promptTokens + $completionTokens],
        ]);
        sse_done();
        exit;
    }

    json_response([
        'id' => 'chatcmpl-mock',
        'object' => 'chat.completion',
        'created' => time(),
        'model' => $model,
        'choices' => [[
            'index' => 0,
            'message' => ['role' => 'assistant', 'content' => $reply],
            'finish_reason' => 'stop',
        ]],
        'usage' => ['prompt_tokens' => $promptTokens, 'completion_tokens' => $completionTokens, 'total_tokens' => $promptTokens + $completionTokens],
    ]);
}

if ($path === '/v1/messages') {
    if ($stream) {
        header('Content-Type: text/event-stream; charset=utf-8');
        header('Cache-Control: no-cache');

        echo 'event: message_start'."\n";
        sse([
            'type' => 'message_start',
            'message' => [
                'id' => 'msg_mock',
                'type' => 'message',
                'role' => 'assistant',
                'model' => $model,
                'content' => [],
                'usage' => ['input_tokens' => $promptTokens, 'output_tokens' => 0],
            ],
        ]);

        echo 'event: content_block_start'."\n";
        sse(['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']]);

        foreach (preg_split('//u', $reply, -1, PREG_SPLIT_NO_EMPTY) as $char) {
            echo 'event: content_block_delta'."\n";
            sse(['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => $char]]);
            usleep(3000);
        }

        echo 'event: content_block_stop'."\n";
        sse(['type' => 'content_block_stop', 'index' => 0]);

        echo 'event: message_delta'."\n";
        sse([
            'type' => 'message_delta',
            'delta' => ['stop_reason' => 'end_turn', 'stop_sequence' => null],
            'usage' => ['output_tokens' => $completionTokens],
        ]);

        echo 'event: message_stop'."\n";
        sse(['type' => 'message_stop']);
        exit;
    }

    json_response([
        'id' => 'msg_mock',
        'type' => 'message',
        'role' => 'assistant',
        'model' => $model,
        'content' => [['type' => 'text', 'text' => $reply]],
        'stop_reason' => 'end_turn',
        'usage' => ['input_tokens' => $promptTokens, 'output_tokens' => $completionTokens],
    ]);
}

if ($path === '/v1/embeddings') {
    json_response([
        'object' => 'list',
        'model' => $model,
        'data' => [['object' => 'embedding', 'index' => 0, 'embedding' => [0.01, 0.02, 0.03]]],
        'usage' => ['prompt_tokens' => 8, 'total_tokens' => 8],
    ]);
}

if ($path === '/v1/images/generations') {
    json_response([
        'created' => time(),
        'data' => [['url' => 'https://example.com/mock-image.png']],
    ]);
}

if (preg_match('#^/v1beta/models/([^:]+):(generateContent|streamGenerateContent)$#', $path, $matches)) {
    $geminiModel = urldecode($matches[1]);
    $action = $matches[2];

    if ($action === 'streamGenerateContent') {
        header('Content-Type: text/event-stream; charset=utf-8');
        header('Cache-Control: no-cache');

        foreach (preg_split('//u', $reply, -1, PREG_SPLIT_NO_EMPTY) as $char) {
            sse([
                'candidates' => [[
                    'content' => ['parts' => [['text' => $char]], 'role' => 'model'],
                ]],
                'modelVersion' => $geminiModel,
            ]);
            usleep(3000);
        }

        sse([
            'candidates' => [[
                'content' => ['parts' => [['text' => '']], 'role' => 'model'],
                'finishReason' => 'STOP',
            ]],
            'usageMetadata' => ['promptTokenCount' => $promptTokens, 'candidatesTokenCount' => $completionTokens, 'totalTokenCount' => $promptTokens + $completionTokens],
            'modelVersion' => $geminiModel,
        ]);
        exit;
    }

    json_response([
        'candidates' => [[
            'content' => ['parts' => [['text' => $reply]], 'role' => 'model'],
            'finishReason' => 'STOP',
        ]],
        'usageMetadata' => ['promptTokenCount' => $promptTokens, 'candidatesTokenCount' => $completionTokens, 'totalTokenCount' => $promptTokens + $completionTokens],
        'modelVersion' => $geminiModel,
    ]);
}

json_response(['error' => ['message' => 'mock 未实现的路径：'.$path]], 404);
