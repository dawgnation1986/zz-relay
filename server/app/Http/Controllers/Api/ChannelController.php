<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Channel;
use App\Models\ModelPrice;
use App\Services\ProviderProbe;
use App\Services\ChannelHealthService;
use App\Services\Relay\UpstreamRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ChannelController extends Controller
{
    public function __construct(private readonly ProviderProbe $providers)
    {
    }

    public function providers(): JsonResponse
    {
        return response()->json(['data' => $this->providers->providers()]);
    }

    public function probe(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(['openai', 'azure', 'anthropic', 'gemini', 'openai_compatible'])],
            'base_url' => ['required', 'string', 'max:255'],
            'api_key' => ['required', 'string'],
            'model' => ['nullable', 'string', 'max:160'],
        ]);

        try {
            $models = $this->providers->fetchModels($data['type'], $data['base_url'], $data['api_key']);
            $test = null;

            if (! empty($data['model'])) {
                $test = $this->providers->testChat($data['type'], $data['base_url'], $data['api_key'], $data['model']);
            }

            return response()->json([
                'ok' => true,
                'models' => $models,
                'total' => count($models),
                'test' => $test,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
                'models' => [],
                'total' => 0,
            ], 422);
        }
    }

    public function probeTest(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(['openai', 'azure', 'anthropic', 'gemini', 'openai_compatible'])],
            'base_url' => ['required', 'string', 'max:255'],
            'api_key' => ['required', 'string'],
            'model' => ['required', 'string', 'max:160'],
        ]);

        try {
            return response()->json([
                'ok' => true,
                'test' => $this->providers->testChat($data['type'], $data['base_url'], $data['api_key'], $data['model']),
            ]);
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function index(Request $request): JsonResponse
    {
        $query = Channel::query();

        if ($search = $request->query('search')) {
            $query->where('name', 'like', '%'.$search.'%');
        }

        if ($request->filled('type')) {
            $query->where('type', $request->query('type'));
        }

        $channels = $query->orderByDesc('priority')->orderByDesc('weight')->orderBy('id')->get();

        return response()->json([
            'data' => $channels->map->toAdminArray(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validateData($request);

        $channel = Channel::query()->create($data);

        $synced = $request->boolean('sync_prices') ? $this->syncPrices($channel) : [];

        return response()->json([
            'data' => $channel->toAdminArray(),
            'synced_prices' => $synced,
            'message' => '渠道已创建'.($synced !== [] ? '，并同步了 '.count($synced).' 个模型价格' : ''),
        ], 201);
    }

    public function show(Channel $channel): JsonResponse
    {
        return response()->json(['data' => $channel->toAdminArray()]);
    }

    public function update(Request $request, Channel $channel): JsonResponse
    {
        $data = $this->validateData($request, $channel);

        if (array_key_exists('api_key', $data) && str_contains((string) $data['api_key'], '*')) {
            unset($data['api_key']);
        }

        if (isset($data['api_key']) && $data['api_key'] === '') {
            unset($data['api_key']);
        }

        $channel->update($data);

        $synced = $request->boolean('sync_prices') ? $this->syncPrices($channel->fresh()) : [];

        return response()->json([
            'data' => $channel->fresh()->toAdminArray(),
            'synced_prices' => $synced,
            'message' => '渠道已更新'.($synced !== [] ? '，并同步了 '.count($synced).' 个模型价格' : ''),
        ]);
    }

    public function destroy(Channel $channel): JsonResponse
    {
        $channel->delete();

        return response()->json(['message' => '渠道已删除']);
    }

    public function test(Request $request, Channel $channel): JsonResponse
    {
        $model = (string) $request->input('model', '');

        if ($model === '') {
            $models = array_values(array_filter($channel->modelList(), fn ($m) => $m !== '*'));
            $model = $models[0] ?? '';
        }

        if ($model === '') {
            return response()->json(['message' => '请先在渠道里配置模型，或手动指定要测试的模型'], 422);
        }

        $payload = [
            'model' => $model,
            'messages' => [['role' => 'user', 'content' => 'ping，请回复 pong']],
            'max_tokens' => 16,
            'stream' => false,
        ];

        $upstream = UpstreamRequest::build($channel, 'chat', $payload, false);
        $start = microtime(true);

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $upstream->url,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($upstream->body, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => $upstream->headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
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
        $latency = (int) ((microtime(true) - $start) * 1000);
        $ok = $errno === 0 && $status >= 200 && $status < 300;
        $message = $ok ? '连接成功' : ($errno !== 0 ? $error : $this->errorMessage((string) $raw, $status));
        $result = 'HTTP '.$status.' · '.$latency.'ms · '.mb_substr($message, 0, 160);

        $channel->forceFill([
            'tested_at' => now(),
            'test_result' => mb_substr($result, 0, 255),
        ])->save();

        return response()->json([
            'ok' => $ok,
            'status' => $status,
            'latency' => $latency,
            'message' => $message,
            'url' => $upstream->url,
            'model' => $model,
        ]);
    }

    public function health(Channel $channel, ChannelHealthService $health): JsonResponse
    {
        $result = $health->check($channel);

        return response()->json([
            'ok' => $result['ok'],
            'message' => $result['message'],
            'data' => $channel->fresh()->toAdminArray(),
            'health' => $result,
        ], $result['ok'] ? 200 : 422);
    }

    public function healthAll(ChannelHealthService $health): JsonResponse
    {
        $results = [];
        foreach (Channel::query()->orderBy('id')->get() as $channel) {
            $result = $health->check($channel);
            $results[] = ['id' => $channel->id, 'name' => $channel->name] + $result;
        }

        return response()->json(['data' => $results]);
    }

    private function validateData(Request $request, ?Channel $channel = null): array
    {
        $required = $channel ? 'sometimes' : 'required';

        $data = $request->validate([
            'name' => [$required, 'string', 'max:80'],
            'provider' => ['nullable', 'string', 'max:40'],
            'type' => [$required, Rule::in(['openai', 'azure', 'anthropic', 'gemini', 'openai_compatible'])],
            'base_url' => [$required, 'string', 'max:255'],
            'api_key' => [$channel ? 'nullable' : 'required', 'string'],
            'models' => [$required, 'string'],
            'model_mapping' => ['nullable', 'string'],
            'weight' => ['nullable', 'integer', 'min:1', 'max:100'],
            'priority' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'status' => ['nullable', 'boolean'],
            'balance' => ['nullable', 'numeric', 'min:0'],
            'balance_currency' => ['nullable', 'string', 'max:8'],
            'balance_expires_at' => ['nullable', 'date'],
            'sync_prices' => ['nullable', 'boolean'],
        ]);

        unset($data['sync_prices']);

        if (! empty($data['model_mapping'])) {
            $decoded = json_decode($data['model_mapping'], true);

            if (! is_array($decoded)) {
                abort(response()->json(['message' => '模型映射必须是合法的 JSON 对象，例如 {"gpt-4o":"gpt-4o-2024-11-20"}'], 422));
            }
        }

        if (! $channel) {
            $data['weight'] = $data['weight'] ?? 1;
            $data['priority'] = $data['priority'] ?? 0;
            $data['status'] = $data['status'] ?? true;
            $data['balance_currency'] = $data['balance_currency'] ?? 'CNY';
        }

        if (array_key_exists('balance', $data)) {
            $data['balance_updated_at'] = now();
            $data['balance_source'] = 'manual';
            $data['balance_error'] = null;
        }

        return $data;
    }

    /**
     * 为渠道里的模型补齐价格配置，已存在的模型不覆盖。
     *
     * @return array<int, string>
     */
    private function syncPrices(Channel $channel): array
    {
        $created = [];

        foreach ($channel->modelList() as $model) {
            if ($model === '*' || $model === '') {
                continue;
            }

            if (ModelPrice::query()->where('model', $model)->exists()) {
                continue;
            }

            $lower = strtolower($model);
            $type = str_contains($lower, 'embedding')
                ? 'embedding'
                : (preg_match('/dall-e|flux|stable-diffusion|image/i', $lower) ? 'image' : 'chat');
            $isReasoning = (bool) preg_match('/r1|reasoner|thinking|o1|o3|o4/i', $lower);
            $isVision = (bool) preg_match('/vl|vision|omni|gpt-4o|gpt-4\.1|gemini|claude-3|claude-4|glm-4v/i', $lower);
            $context = 32768;

            if (str_contains($lower, 'gemini')) {
                $context = 1048576;
            } elseif (str_contains($lower, 'claude')) {
                $context = 200000;
            } elseif (preg_match('/128k/', $lower)) {
                $context = 131072;
            } elseif (preg_match('/64k/', $lower)) {
                $context = 65536;
            } elseif (preg_match('/32k/', $lower)) {
                $context = 32768;
            }

            ModelPrice::query()->create([
                'model' => $model,
                'type' => $type,
                'prompt_ratio' => $type === 'image' ? 0 : 1,
                'completion_ratio' => $type === 'chat' ? 1 : 0,
                'fixed_quota' => 0,
                'enabled' => true,
                'remark' => '由渠道「'.$channel->name.'」自动添加',
                'context_window' => $context,
                'max_output' => 4096,
                'supports_tools' => $type === 'chat',
                'supports_vision' => $isVision,
                'supports_reasoning' => $isReasoning,
            ]);

            $created[] = $model;
        }

        return $created;
    }

    private function errorMessage(string $body, int $status): string
    {
        $json = json_decode($body, true);

        if (is_array($json)) {
            $message = $json['error']['message'] ?? $json['message'] ?? null;

            if (is_string($message) && $message !== '') {
                return $message;
            }
        }

        return 'HTTP '.$status;
    }
}
