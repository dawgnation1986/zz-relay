<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TokenGrant extends Model
{
    protected $fillable = [
        'user_id', 'subscription_id', 'source', 'source_id', 'idempotency_key',
        'amount', 'remaining', 'forfeited_amount', 'starts_at', 'expires_at',
        'forfeited_at', 'forfeit_reason',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'remaining' => 'integer',
            'forfeited_amount' => 'integer',
            'starts_at' => 'datetime',
            'expires_at' => 'datetime',
            'forfeited_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function subscription()
    {
        return $this->belongsTo(UserSubscription::class);
    }

    public function isUsable(): bool
    {
        return $this->remaining > 0
            && ($this->starts_at === null || $this->starts_at->isPast())
            && ($this->expires_at === null || $this->expires_at->isFuture());
    }
}
