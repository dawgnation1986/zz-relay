<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InviteReward extends Model
{
    protected $fillable = [
        'inviter_id', 'invitee_id', 'inviter_quota', 'invitee_quota', 'reward_unit',
        'inviter_amount', 'invitee_amount', 'status', 'note',
    ];

    protected function casts(): array
    {
        return [
            'inviter_quota' => 'integer',
            'invitee_quota' => 'integer',
            'inviter_amount' => 'decimal:2',
            'invitee_amount' => 'decimal:2',
        ];
    }

    public function inviter()
    {
        return $this->belongsTo(User::class, 'inviter_id');
    }

    public function invitee()
    {
        return $this->belongsTo(User::class, 'invitee_id');
    }
}
