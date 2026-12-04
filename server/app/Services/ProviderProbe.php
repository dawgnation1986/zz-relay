<?php

namespace App\Services;

class ProviderProbe
{
    public function providers(): array
    {
        return config('providers.providers', []);
    }

    public function findProvider(string $id): ?array
    {
        foreach ($this->providers() as $provider) {
            if (($provider['id'] ?? '') === $id) {
                return $provider;
            }
        }

        return null;
    }

    /**
     * 拉取上游可用模型。不同协议分别处理。
     *
     * @return array<int, array{id: string, owned_by: string, context_window: ?int, max_output: ?int}>
     */
    public function fetchModels(string $type, string $baseUrl, string $apiKey): array
    {
        $type = $this->normalizeType($type);
        $baseUrl = rtrim(trim($baseUrl), '/');

        if ($baseUrl === '') {
            throw new \RuntimeException('请先填写 Base URL');
        }

        if ($type === 'anthropic') {
            $url = $this->anthropicBase($baseUrl).'/v1/models';
            $headers = [
                'x-api-key: '.$apiKey,
                'anthropic-version: 2023-06-01',
            ];
        } elseif ($type === 'gemini') {
            $url = $this->geminiBase($baseUrl).'/v1beta/models';
            $headers = [
                'x-goog-api-key: '.$apiKey,
            ];
        } else {
            $url = $this->openAiModelsUrl($baseUrl);
            $headers = [
                'Authorization: Bearer '.$apiKey,
            ];
        }

        $result = $this->request('GET', $url, $headers);

        if (! $result['ok']) {
            throw new \RuntimeException($result['error']);
        }

        $body = $result['json'];
        $raw = $type === 'gemini' ? ($body['models'] ?? []) : ($body['data'] ?? []);

        if (! is_array($raw)) {
            throw new \RuntimeException('上游返回的模型列表格式无法识别');
        }

        $models = [];

        foreach ($raw as $item) {
            if (! is_array($item)) {
                continue;
            }

            $id = (string) ($item['id'] ?? $item['name'] ?? '');
            if ($type === 'gemini') {
                $id = preg_replace('#^models/#', '', $id) ?: $id;
            }

            if ($id === '') {
                continue;
            }

            $models[$id] = [
                'id' => $id,
                'owned_by' => (string) ($item['owned_by'] ?? $item['displayName'] ?? ''),
                'context_window' => $this->intOrNull($item['context_window'] ?? $item['context_length'] ?? $item['inputTokenLimit'] ?? null),
                'max_output' => $this->intOrNull($item['max_output'] ?? $item['outputTokenLimit'] ?? null),
            ];
        }

        ksort($models, SORT_NATURAL | SORT_FLAG_CASE);

        return array_values($models);
    }

    /**
     * 用指定模型做一次最小对话，验证 Key、协议和模型是否可用。
     *
     * @return array{ok: bool, status: int, latency: int, message: string, sample: string, endpoint: string}
     */
    public function testChat(string $type, string $baseUrl, string $apiKey, string $model): array
    {
        $type = $this->normalizeType($type);
        $baseUrl = rtrim(trim($baseUrl), '/');
        $model = trim($model);

        if ($model === '') {
            throw new \RuntimeException('请先选择一个模型');
        }

        if ($type === 'anthropic') {
            $url = $this->anthropicBase($baseUrl).'/v1/messages';
            $headers = [
                'x-api-key: '.$apiKey,
                'anthropic-version: 2023-06-01',
            ];
            $body = [
                'model' => $model,
                'max_tokens' => 64,
                'messages' => [['role' => 'user', 'content' => '只回复 pong']],
            ];
        } elseif ($type === 'gemini') {
            $url = $this->geminiBase($baseUrl).'/v1beta/models/'.rawurlencode($model).':generateContent';
            $headers = ['x-goog-api-key: '.$apiKey];
            $body = [
                'contents' => [['role' => 'user', 'parts' => [['text' => '只回复 pong']]]],
                'generationConfig' => ['maxOutputTokens' => 64],
            ];
        } else {
            $url = $this->openAiChatUrl($baseUrl);
            $headers = ['Authorization: Bearer '.$apiKey];
            $body = [
                'model' => $model,
                'messages' => [['role' => 'user', 'content' => '只回复 pong']],
                'max_tokens' => 64,
                'stream' => false,
            ];
        }

        $start = microtime(true);
        $result = $this->request('POST', $url, $headers, $body);
        $latency = (int) ((microtime(true) - $start) * 1000);
        $sample = '';

        if ($result['ok']) {
            if ($type === 'anthropic') {
                foreach ($result['json']['content'] ?? [] as $block) {
                    if (($block['type'] ?? '') === 'text') {
                        $sample .= (string) ($block['text'] ?? '');
                    }
                }
            } elseif ($type === 'gemini') {
                foreach ($result['json']['candidates'][0]['content']['parts'] ?? [] as $part) {
                    $sample .= (string) ($part['text'] ?? '');
                }
            } else {
                $content = $result['json']['choices'][0]['message']['content'] ?? '';
                $sample = is_string($content) ? $content : json_encode($content, JSON_UNESCAPED_UNICODE);
            }
        }

        return [
            'ok' => $result['ok'],
            'status' => $result['status'],
            'latency' => $latency,
            'message' => $result['ok'] ? '连接成功' : $result['error'],
            'sample' => mb_substr(trim($sample), 0, 200),
            'endpoint' => $url,
        ];
    }

    private function normalizeType(string $type): string
    {
        return match ($type) {
            'anthropic' => 'anthropic',
            'gemini' => 'gemini',
            default => 'openai',
        };
    }

    private function openAiModelsUrl(string $base): string
    {
        if (preg_match('#/(v\d+(?:beta)?|compatible-mode/v1|paas/v4)$#i', $base)) {
            return $base.'/models';
        }

        if (preg_match('#/(chat/completions|models)$#i', $base)) {
            return preg_replace('#/(chat/completions|models)$#i', '/models', $base) ?: $base;
        }

        return $base.'/v1/models';
    }

    private function openAiChatUrl(string $base): string
    {
        if (preg_match('#/(chat/completions)$#i', $base)) {
            return $base;
        }

        if (preg_match('#/(v\d+(?:beta)?|compatible-mode/v1|paas/v4)$#i', $base)) {
            return $base.'/chat/completions';
        }

        return $base.'/v1/chat/completions';
    }

    private function anthropicBase(string $base): string
    {
        return preg_replace('#/v1$#i', '', $base) ?: $base;
    }

    private function geminiBase(string $base): string
    {
        return preg_replace('#/v1beta$#i', '', $base) ?: $base;
    }

    private function intOrNull(mixed $value): ?int
    {
        if (is_numeric($value) && (int) $value > 0) {
            return (int) $value;
        }

        return null;
    }

    /**
     * @param  array<int, string>  $headers
     * @param  array<string, mixed>|null  $body
     * @return array{ok: bool, status: int, json: array, error: string, raw: string}
     */
    private function request(string $method, string $url, array $headers, ?array $body = null): array
    {
        $ch = curl_init();

        $options = [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers),
        ];

        if ($method === 'POST') {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = json_encode($body ?? [], JSON_UNESCAPED_UNICODE);
        }

        $cacert = config('relay.cacert');
        if (is_string($cacert) && is_file($cacert)) {
            $options[CURLOPT_CAINFO] = $cacert;
        }

        curl_setopt_array($ch, $options);

        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($errno !== 0 || $raw === false) {
            return [
                'ok' => false,
                'status' => 0,
                'json' => [],
                'error' => '连接失败：'.$curlError,
                'raw' => '',
            ];
        }

        $decoded = json_decode((string) $raw, true);
        $json = is_array($decoded) ? $decoded : [];

        if ($status < 200 || $status >= 300) {
            return [
                'ok' => false,
                'status' => $status,
                'json' => $json,
                'error' => $this->errorMessage($json, (string) $raw, $status),
                'raw' => (string) $raw,
            ];
        }

        if (! is_array($decoded)) {
            return [
                'ok' => false,
                'status' => $status,
                'json' => [],
                'error' => '上游返回了非 JSON 内容',
                'raw' => (string) $raw,
            ];
        }

        return [
            'ok' => true,
            'status' => $status,
            'json' => $json,
            'error' => '',
            'raw' => (string) $raw,
        ];
    }

    private function errorMessage(array $json, string $raw, int $status): string
    {
        $message = $json['error']['message']
            ?? $json['error']['error']['message']
            ?? $json['message']
            ?? $json['error']
            ?? null;

        if (is_string($message) && trim($message) !== '') {
            return mb_substr(trim($message), 0, 300);
        }

        $text = trim(strip_tags($raw));

        return $text !== '' ? mb_substr($text, 0, 300) : '上游返回 HTTP '.$status;
    }
}
