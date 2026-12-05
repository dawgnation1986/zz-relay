<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use HasFactory, Notifiable;

    protected $fillable = [
        'username', 'email', 'password', 'role', 'group', 'quota', 'points', 'used_quota', 'points_used',
        'billing_priority', 'token_used', 'status',
        'invite_code', 'invited_by', 'last_login_at', 'last_login_ip',
        'email_verified_at', 'email_verification_token', 'password_reset_token', 'password_reset_expires_at',
    ];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'quota' => 'integer',
            'points' => 'integer',
            'used_quota' => 'integer',
            'points_used' => 'integer',
            'token_used' => 'integer',
            'status' => 'boolean',
            'last_login_at' => 'datetime',
            'email_verified_at' => 'datetime',
            'password_reset_expires_at' => 'datetime',
        ];
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    public function tokens()
    {
        return $this->hasMany(Token::class);
    }

    public function logs()
    {
        return $this->hasMany(RelayLog::class);
    }

    public function pointTransactions()
    {
        return $this->hasMany(PointTransaction::class);
    }

    public function walletTransactions()
    {
        return $this->hasMany(WalletTransaction::class);
    }

    public function tokenGrants()
    {
        return $this->hasMany(TokenGrant::class);
    }

    public function subscriptions()
    {
        return $this->hasMany(UserSubscription::class);
    }

    public function tokenBalance(): int
    {
        return (int) $this->tokenGrants()
            ->where('remaining', '>', 0)
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->sum('remaining');
    }

    public function toPublicArray(): array
    {
        return [
            'id' => $this->id,
            'username' => $this->username,
            'email' => $this->email,
            'email_verified' => (bool) $this->email_verified_at,
            'role' => $this->role,
            'group' => $this->group ?: 'default',
            'quota' => $this->quota,
            'balance' => (int) $this->quota,
            'balance_used' => (int) $this->used_quota,
            'points' => (int) $this->points,
            'points_balance' => (int) $this->points,
            'points_used' => (int) $this->points_used,
            'used_quota' => $this->used_quota,
            'credit_balance' => (int) $this->quota,
            'credit_used' => (int) $this->used_quota,
            'token_balance' => $this->tokenBalance(),
            'plan_balance' => $this->tokenBalance(),
            'token_used' => (int) $this->token_used,
            'billing_priority' => in_array($this->billing_priority, ['points'], true) ? 'points' : 'balance',
            'status' => $this->status,
            'invite_code' => $this->invite_code,
            'last_login_at' => $this->last_login_at?->toDateTimeString(),
            'created_at' => $this->created_at?->toDateTimeString(),
        ];
    }
}
