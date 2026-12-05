<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Channel;
use App\Models\ModelPrice;
use App\Models\Setting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PriceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $search = $request->query('search');

        $prices = ModelPrice::query()
            ->when($search, fn ($query) => $query->where('model', 'like', '%'.$search.'%'))
            ->orderBy('model')
            ->get();

        $channels = Channel::query()->where('status', true)->get();

        $data = $prices->map(function (ModelPrice $price) use ($channels) {
            $data = $price->toAdminArray();
            $data['channel_count'] = $channels
                ->filter(fn (Channel $channel) => $channel->supportsModel($price->model))
                ->count();

            return $data;
        });

        return response()->json([
            'data' => $data,
            'quota_per_usd' => Setting::quotaPerUsd(),
        ]);
    }

    public function publicIndex(): JsonResponse
    {
        $prices = ModelPrice::query()
            ->where('enabled', true)
            ->orderByRaw("case type when 'chat' then 0 when 'embedding' then 1 when 'image' then 2 else 3 end")
            ->orderBy('model')
            ->get();

        return response()->json([
            'data' => $prices->map->toApiArray(),
            'quota_per_usd' => Setting::quotaPerUsd(),
            'site_name' => Setting::get('site_name', 'ZZ 中转站'),
            'announcement' => (string) Setting::get('announcement', ''),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'model' => ['required', 'string', 'max:120', 'unique:model_prices,model'],
            'type' => ['nullable', Rule::in(['chat', 'embedding', 'image'])],
            'prompt_ratio' => ['nullable', 'numeric', 'min:0'],
            'completion_ratio' => ['nullable', 'numeric', 'min:0'],
            'fixed_quota' => ['nullable', 'integer', 'min:0'],
            'enabled' => ['nullable', 'boolean'],
            'remark' => ['nullable', 'string', 'max:255'],
            'context_window' => ['nullable', 'integer', 'min:1024', 'max:2000000'],
            'max_output' => ['nullable', 'integer', 'min:1', 'max:200000'],
            'supports_tools' => ['nullable', 'boolean'],
            'supports_vision' => ['nullable', 'boolean'],
            'supports_reasoning' => ['nullable', 'boolean'],
            'cost_prompt_per_m' => ['nullable', 'numeric', 'min:0'],
            'cost_completion_per_m' => ['nullable', 'numeric', 'min:0'],
            'cost_currency' => ['nullable', 'in:CNY,USD'],
        ]);

        $price = ModelPrice::query()->create([
            'model' => $data['model'],
            'type' => $data['type'] ?? 'chat',
            'prompt_ratio' => $data['prompt_ratio'] ?? 1,
            'completion_ratio' => $data['completion_ratio'] ?? 1,
            'fixed_quota' => $data['fixed_quota'] ?? 0,
            'enabled' => $data['enabled'] ?? true,
            'remark' => $data['remark'] ?? null,
            'context_window' => $data['context_window'] ?? 32768,
            'max_output' => $data['max_output'] ?? 4096,
            'supports_tools' => $data['supports_tools'] ?? false,
            'supports_vision' => $data['supports_vision'] ?? false,
            'supports_reasoning' => $data['supports_reasoning'] ?? false,
            'cost_prompt_per_m' => $data['cost_prompt_per_m'] ?? 0,
            'cost_completion_per_m' => $data['cost_completion_per_m'] ?? 0,
            'cost_currency' => strtoupper((string) ($data['cost_currency'] ?? 'CNY')),
        ]);

        return response()->json(['data' => $price->toAdminArray(), 'message' => '模型价格已添加'], 201);
    }

    public function update(Request $request, ModelPrice $price): JsonResponse
    {
        $data = $request->validate([
            'model' => ['nullable', 'string', 'max:120', Rule::unique('model_prices', 'model')->ignore($price->id)],
            'type' => ['nullable', Rule::in(['chat', 'embedding', 'image'])],
            'prompt_ratio' => ['nullable', 'numeric', 'min:0'],
            'completion_ratio' => ['nullable', 'numeric', 'min:0'],
            'fixed_quota' => ['nullable', 'integer', 'min:0'],
            'enabled' => ['nullable', 'boolean'],
            'remark' => ['nullable', 'string', 'max:255'],
            'context_window' => ['nullable', 'integer', 'min:1024', 'max:2000000'],
            'max_output' => ['nullable', 'integer', 'min:1', 'max:200000'],
            'supports_tools' => ['nullable', 'boolean'],
            'supports_vision' => ['nullable', 'boolean'],
            'supports_reasoning' => ['nullable', 'boolean'],
            'cost_prompt_per_m' => ['nullable', 'numeric', 'min:0'],
            'cost_completion_per_m' => ['nullable', 'numeric', 'min:0'],
            'cost_currency' => ['nullable', 'in:CNY,USD'],
        ]);

        $price->fill($data)->save();

        return response()->json(['data' => $price->fresh()->toAdminArray(), 'message' => '模型价格已更新']);
    }

    public function destroy(ModelPrice $price): JsonResponse
    {
        $price->delete();

        return response()->json(['message' => '模型价格已删除']);
    }
}
