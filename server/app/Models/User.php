<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use HasFactory, Notifiable;

    protected $fillable = [
        'username', 'email', 'password', 'role', 'group', 'quota', 'used_quota', 'status',
        'invite_code', 'invited_by', 'last_login_at', 'last_login_ip',
        'email_verified_at', 'email_verification_token', 'password_reset_token', 'password_reset_expires_at',
    ];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'quota' => 'integer',
            'used_quota' => 'integer',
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
            'used_quota' => $this->used_quota,
            'status' => $this->status,
            'invite_code' => $this->invite_code,
            'last_login_at' => $this->last_login_at?->toDateTimeString(),
            'created_at' => $this->created_at?->toDateTimeString(),
        ];
    }
}
