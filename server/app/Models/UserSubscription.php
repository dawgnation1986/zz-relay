<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UserSubscription extends Model
{
    protected $fillable = [
        'user_id', 'plan_id', 'plan_name', 'price_cny', 'quota',
        'starts_at', 'expires_at', 'payment_order_id', 'reminded_at',
    ];

    protected function casts(): array
    {
        return [
            'price_cny' => 'float',
            'quota' => 'integer',
            'starts_at' => 'datetime',
            'expires_at' => 'datetime',
            'reminded_at' => 'datetime',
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

    public function isActive(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isFuture();
    }

    public function daysLeft(): int
    {
        if (! $this->expires_at) return 0;

        return max(0, (int) ceil(now()->startOfDay()->diffInDays($this->expires_at->copy()->startOfDay(), false)));
    }

    public function toApiArray(): array
    {
        $plan = $this->plan;

        return [
            'id' => $this->id,
            'plan_id' => $this->plan_id,
            'plan_name' => $this->plan_name,
            'price_cny' => (float) $this->price_cny,
            'quota' => (int) $this->quota,
            'starts_at' => $this->starts_at?->toDateTimeString(),
            'expires_at' => $this->expires_at?->toDateTimeString(),
            'active' => $this->isActive(),
            'days_left' => $this->daysLeft(),
            'card_theme' => $plan?->card_theme ?: 'white',
            'card_effect' => $plan?->card_effect ?: 'none',
        ];
    }
}
