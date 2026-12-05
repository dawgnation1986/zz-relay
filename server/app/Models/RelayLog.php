<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RelayLog extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'user_id', 'token_id', 'channel_id', 'model', 'prompt_tokens',
        'context_tokens', 'cached_tokens', 'cache_creation_tokens',
        'completion_tokens', 'total_tokens', 'quota', 'quota_charged', 'points_charged', 'token_quota', 'billing_source',
        'amount', 'latency_ms', 'is_stream', 'is_estimated', 'status', 'error', 'ip', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'is_stream' => 'boolean',
            'is_estimated' => 'boolean',
            'amount' => 'decimal:6',
            'created_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function channel()
    {
        return $this->belongsTo(Channel::class);
    }

    public function token()
    {
        return $this->belongsTo(Token::class);
    }

    public function toApiArray(): array
    {
        $contextTokens = (int) ($this->context_tokens ?: $this->prompt_tokens);
        $cachedTokens = (int) $this->cached_tokens;

        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'username' => $this->relationLoaded('user') ? $this->user?->username : null,
            'token_name' => $this->relationLoaded('token') ? $this->token?->name : null,
            'channel_name' => $this->relationLoaded('channel') ? $this->channel?->name : null,
            'model' => $this->model,
            'prompt_tokens' => $this->prompt_tokens,
            'context_tokens' => $contextTokens,
            'cached_tokens' => $cachedTokens,
            'cache_creation_tokens' => (int) $this->cache_creation_tokens,
            'cache_hit_rate' => $contextTokens > 0 ? round($cachedTokens * 100 / $contextTokens, 1) : 0,
            'completion_tokens' => $this->completion_tokens,
            'total_tokens' => $this->total_tokens,
            'quota' => $this->quota,
            'quota_charged' => (int) $this->quota_charged,
            'points_charged' => (int) $this->points_charged,
            'token_quota' => (int) $this->token_quota,
            'billing_source' => $this->billing_source ?: 'balance',
            'amount' => (float) $this->amount,
            'latency_ms' => $this->latency_ms,
            'is_stream' => $this->is_stream,
            'is_estimated' => $this->is_estimated,
            'status' => $this->status,
            'error' => $this->error,
            'ip' => $this->ip,
            'created_at' => $this->created_at?->toDateTimeString(),
        ];
    }
}
