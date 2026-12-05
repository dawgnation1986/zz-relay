<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UserSubscription extends Model
{
    protected $fillable = [
        'user_id', 'plan_id', 'plan_name', 'status', 'price_cny', 'quota', 'token_quota', 'token_used',
        'starts_at', 'expires_at', 'payment_order_id', 'previous_subscription_id', 'reminded_at', 'superseded_at',
    ];

    protected function casts(): array
    {
        return [
            'price_cny' => 'float',
            'quota' => 'integer',
            'token_quota' => 'integer',
            'token_used' => 'integer',
            'starts_at' => 'datetime',
            'expires_at' => 'datetime',
            'reminded_at' => 'datetime',
            'superseded_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function plan()
    {
        return $this->belongsTo(Plan::class);
    }

    public function tokenGrants()
    {
        return $this->hasMany(TokenGrant::class, 'subscription_id');
    }

    public function isStarted(): bool
    {
        return $this->starts_at === null || $this->starts_at->lessThanOrEqualTo(now());
    }

    public function isQueued(): bool
    {
        return $this->status === 'active'
            && $this->starts_at !== null
            && $this->starts_at->isFuture()
            && $this->expires_at !== null
            && $this->expires_at->isFuture();
    }

    public function isActive(): bool
    {
        return $this->status === 'active'
            && $this->isStarted()
            && $this->expires_at !== null
            && $this->expires_at->isFuture();
    }

    public function daysLeft(): int
    {
        if (! $this->expires_at) return 0;

        return max(0, (int) ceil(now()->startOfDay()->diffInDays($this->expires_at->copy()->startOfDay(), false)));
    }

    public function tokenRemaining(): int
    {
        return (int) $this->tokenGrants()
            ->where('remaining', '>', 0)
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->sum('remaining');
    }

    public function toApiArray(): array
    {
        $plan = $this->plan;

        return [
            'id' => $this->id,
            'plan_id' => $this->plan_id,
            'plan_name' => $this->plan_name,
            'status' => $this->status ?: 'active',
            'price_cny' => (float) $this->price_cny,
            'quota' => (int) $this->quota,
            'token_quota' => (int) $this->token_quota,
            'token_used' => (int) $this->token_used,
            'token_remaining' => $this->tokenRemaining(),
            'legacy_token' => $this->token_quota > 0 && ! $this->tokenGrants()->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->exists(),
            'starts_at' => $this->starts_at?->toDateTimeString(),
            'expires_at' => $this->expires_at?->toDateTimeString(),
            'active' => $this->isActive(),
            'queued' => $this->isQueued(),
            'started' => $this->isStarted(),
            'days_left' => $this->daysLeft(),
            'previous_subscription_id' => $this->previous_subscription_id,
            'card_theme' => $plan?->card_theme ?: 'white',
            'card_effect' => $plan?->card_effect ?: 'none',
        ];
    }
}
