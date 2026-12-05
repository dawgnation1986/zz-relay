<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RedemptionCode extends Model
{
    protected $fillable = ['code', 'quota', 'reward_type', 'status', 'used_by', 'used_at', 'created_by'];

    protected function casts(): array
    {
        return [
            'quota' => 'integer',
            'status' => 'boolean',
            'used_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'used_by');
    }

    public function toApiArray(): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'quota' => $this->quota,
            'amount' => $this->quota,
            'reward_type' => $this->reward_type ?: 'balance',
            'status' => $this->status,
            'used_by' => $this->used_by,
            'username' => $this->relationLoaded('user') ? $this->user?->username : null,
            'used_at' => $this->used_at?->toDateTimeString(),
            'created_at' => $this->created_at?->toDateTimeString(),
        ];
    }
}
