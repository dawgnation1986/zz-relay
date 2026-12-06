<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class Token extends Model
{
    protected $fillable = [
        'user_id', 'name', 'key', 'quota_limit', 'used_quota', 'unlimited',
        'rpm_limit', 'tpm_limit', 'concurrency_limit',
        'allowed_models', 'allowed_ips', 'allowed_tools', 'expires_at', 'status', 'last_used_at',
    ];

    protected $hidden = ['key'];

    protected function casts(): array
    {
        return [
            'quota_limit' => 'integer',
            'used_quota' => 'integer',
            'unlimited' => 'boolean',
            'rpm_limit' => 'integer',
            'tpm_limit' => 'integer',
            'concurrency_limit' => 'integer',
            'status' => 'boolean',
            'expires_at' => 'datetime',
            'last_used_at' => 'datetime',
        ];
    }

    public static function generateKey(): string
    {
        return 'sk-'.Str::random(48);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function modelList(): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', (string) $this->allowed_models) ?: [])));
    }

    public function ipList(): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', (string) $this->allowed_ips) ?: [])));
    }

    public function toolList(): array
    {
        $decoded = json_decode((string) $this->allowed_tools, true);

        if (! is_array($decoded)) {
            $decoded = preg_split('/[\s,]+/', (string) $this->allowed_tools) ?: [];
        }

        return array_values(array_unique(array_filter(array_map(
            fn ($value): string => trim((string) $value),
            $decoded
        ))));
    }

    public function allowsTool(string $tool): bool
    {
        $list = $this->toolList();

        return in_array('*', $list, true) || in_array($tool, $list, true);
    }

    public function allowsModel(string $model): bool
    {
        $list = $this->modelList();

        return $list === [] || in_array('*', $list, true) || in_array($model, $list, true);
    }

    public function allowsIp(string $ip): bool
    {
        $list = $this->ipList();

        return $list === [] || in_array($ip, $list, true);
    }

    public function toAdminArray(): array
    {
        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'username' => $this->relationLoaded('user') ? $this->user?->username : null,
            'name' => $this->name,
            'key' => $this->key,
            'quota_limit' => $this->quota_limit,
            'used_quota' => $this->used_quota,
            'unlimited' => $this->unlimited,
            'allowed_models' => $this->allowed_models,
            'allowed_ips' => $this->allowed_ips,
            'allowed_tools' => $this->toolList(),
            'expires_at' => $this->expires_at?->toDateTimeString(),
            'status' => $this->status,
            'last_used_at' => $this->last_used_at?->toDateTimeString(),
            'created_at' => $this->created_at?->toDateTimeString(),
        ];
    }
}
