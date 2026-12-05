<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ModelPrice extends Model
{
    protected $fillable = [
        'model', 'type', 'prompt_ratio', 'completion_ratio',
        'fixed_quota', 'enabled', 'remark',
        'context_window', 'max_output', 'supports_tools', 'supports_vision', 'supports_reasoning',
        'cost_prompt_per_m', 'cost_completion_per_m', 'cost_currency',
    ];

    protected function casts(): array
    {
        return [
            'prompt_ratio' => 'float',
            'completion_ratio' => 'float',
            'fixed_quota' => 'integer',
            'enabled' => 'boolean',
            'context_window' => 'integer',
            'max_output' => 'integer',
            'supports_tools' => 'boolean',
            'supports_vision' => 'boolean',
            'supports_reasoning' => 'boolean',
            'cost_prompt_per_m' => 'float',
            'cost_completion_per_m' => 'float',
        ];
    }

    public function promptPricePerMillion(): float
    {
        return round($this->prompt_ratio * (float) config('relay.base_price_per_million'), 4);
    }

    public function completionPricePerMillion(): float
    {
        return round($this->completion_ratio * (float) config('relay.base_price_per_million'), 4);
    }

    public function toApiArray(): array
    {
        return [
            'id' => $this->id,
            'model' => $this->model,
            'type' => $this->type,
            'prompt_ratio' => $this->prompt_ratio,
            'completion_ratio' => $this->completion_ratio,
            'prompt_price' => $this->promptPricePerMillion(),
            'completion_price' => $this->completionPricePerMillion(),
            'fixed_quota' => $this->fixed_quota,
            'fixed_price' => round($this->fixed_quota / max(1, Setting::quotaPerUsd()), 6),
            'enabled' => $this->enabled,
            'remark' => $this->remark,
            'context_window' => $this->context_window,
            'max_output' => $this->max_output,
            'supports_tools' => $this->supports_tools,
            'supports_vision' => $this->supports_vision,
            'supports_reasoning' => $this->supports_reasoning,
        ];
    }

    public function toAdminArray(): array
    {
        return array_merge($this->toApiArray(), [
            'cost_prompt_per_m' => (float) $this->cost_prompt_per_m,
            'cost_completion_per_m' => (float) $this->cost_completion_per_m,
            'cost_currency' => strtoupper((string) ($this->cost_currency ?: 'USD')),
        ]);
    }
}
