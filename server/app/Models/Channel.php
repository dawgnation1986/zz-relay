<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Channel extends Model
{
    protected $fillable = [
        'name', 'provider', 'type', 'base_url', 'api_key', 'models', 'model_mapping',
        'weight', 'priority', 'status', 'balance', 'balance_currency', 'balance_expires_at',
        'balance_updated_at', 'balance_source', 'balance_error', 'balance_alert_at', 'balance_alert_type',
        'tested_at', 'test_result', 'fail_count', 'last_error', 'auto_disabled',
    ];

    protected $hidden = ['api_key'];

    protected function casts(): array
    {
        return [
            'api_key' => 'encrypted',
            'status' => 'boolean',
            'auto_disabled' => 'boolean',
            'fail_count' => 'integer',
            'weight' => 'integer',
            'priority' => 'integer',
            'balance' => 'decimal:4',
            'balance_expires_at' => 'datetime',
            'balance_updated_at' => 'datetime',
            'balance_alert_at' => 'datetime',
            'tested_at' => 'datetime',
        ];
    }

    public function modelList(): array
    {
        $parts = preg_split('/[\s,，]+/u', (string) $this->models);

        return array_values(array_filter(array_map('trim', $parts ?: [])));
    }

    public function mapping(): array
    {
        $decoded = json_decode((string) $this->model_mapping, true);

        return is_array($decoded) ? $decoded : [];
    }

    public function supportsModel(string $model): bool
    {
        $list = $this->modelList();

        if (in_array('*', $list, true)) {
            return true;
        }

        if (in_array($model, $list, true)) {
            return true;
        }

        return array_key_exists($model, $this->mapping());
    }

    public function upstreamModel(string $model): string
    {
        return $this->mapping()[$model] ?? $model;
    }

    public function maskedKey(): string
    {
        $key = (string) $this->api_key;
        $len = strlen($key);

        if ($len <= 10) {
            return str_repeat('*', max($len, 4));
        }

        return substr($key, 0, 6).str_repeat('*', 8).substr($key, -4);
    }

    public function toAdminArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'provider' => $this->provider,
            'type' => $this->type,
            'base_url' => $this->base_url,
            'api_key' => $this->maskedKey(),
            'models' => $this->models,
            'model_mapping' => $this->model_mapping,
            'weight' => $this->weight,
            'priority' => $this->priority,
            'status' => $this->status,
            'balance' => $this->balance,
            'balance_currency' => $this->balance_currency ?: 'CNY',
            'balance_expires_at' => $this->balance_expires_at?->toDateTimeString(),
            'balance_updated_at' => $this->balance_updated_at?->toDateTimeString(),
            'balance_source' => $this->balance_source ?: 'manual',
            'balance_error' => $this->balance_error,
            'balance_alert_at' => $this->balance_alert_at?->toDateTimeString(),
            'balance_alert_type' => $this->balance_alert_type,
            'tested_at' => $this->tested_at?->toDateTimeString(),
            'test_result' => $this->test_result,
            'fail_count' => $this->fail_count,
            'last_error' => $this->last_error,
            'auto_disabled' => $this->auto_disabled,
            'created_at' => $this->created_at?->toDateTimeString(),
        ];
    }
}
