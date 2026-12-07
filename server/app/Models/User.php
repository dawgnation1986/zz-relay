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
        'billing_priority', 'billing_order', 'token_used', 'status',
        'virtual_keyboard_enabled', 'gesture_enabled', 'gesture_cursor_speed',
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
            'virtual_keyboard_enabled' => 'boolean',
            'gesture_enabled' => 'boolean',
            'gesture_cursor_speed' => 'integer',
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

    /**
     * 用户自定义的三项扣费顺序。允许任意排列，缺失或重复的项目自动补齐。
     *
     * @return array<int, string>
     */
    public function billingOrder(): array
    {
        $allowed = ['plan', 'balance', 'points'];
        $value = (string) ($this->billing_order ?: '');
        $order = array_values(array_filter(
            array_map('trim', explode(',', $value)),
            fn ($item) => in_array($item, $allowed, true)
        ));
        $order = array_values(array_unique($order));

        // 兼容旧数据：没有 billing_order 时按原来的两种预设还原。
        if (! $order) {
            $order = $this->billing_priority === 'points'
                ? ['points', 'plan', 'balance']
                : ['plan', 'balance', 'points'];
        }

        foreach ($allowed as $source) {
            if (! in_array($source, $order, true)) {
                $order[] = $source;
            }
        }

        return array_slice($order, 0, 3);
    }

    public function billingOrderText(): string
    {
        return implode(',', $this->billingOrder());
    }

    public function primaryBillingSource(): string
    {
        return $this->billingOrder()[0];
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
            'billing_priority' => $this->primaryBillingSource() === 'points' ? 'points' : 'balance',
            'billing_order' => $this->billingOrder(),
            'virtual_keyboard_enabled' => $this->virtual_keyboard_enabled === null ? null : (bool) $this->virtual_keyboard_enabled,
            'gesture_enabled' => $this->gesture_enabled === null ? null : (bool) $this->gesture_enabled,
            'gesture_cursor_speed' => $this->gesture_cursor_speed === null ? null : (int) $this->gesture_cursor_speed,
            'status' => $this->status,
            'invite_code' => $this->invite_code,
            'last_login_at' => $this->last_login_at?->toDateTimeString(),
            'created_at' => $this->created_at?->toDateTimeString(),
        ];
    }
}
