<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class AuthToken extends Model
{
    protected $fillable = ['user_id', 'token_hash', 'name', 'expires_at', 'last_used_at'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'last_used_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public static function issue(User $user, string $name = 'web', int $days = 30): string
    {
        $plain = 'at_'.Str::random(56);

        static::query()->create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $plain),
            'name' => $name,
            'expires_at' => now()->addDays($days),
        ]);

        return $plain;
    }

    public static function resolve(?string $plain): ?self
    {
        if (! $plain) {
            return null;
        }

        $row = static::query()->where('token_hash', hash('sha256', $plain))->first();

        if (! $row || ($row->expires_at !== null && $row->expires_at->isPast())) {
            return null;
        }

        return $row;
    }
}
