<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InviteReward extends Model
{
    protected $fillable = [
        'inviter_id', 'invitee_id', 'inviter_quota', 'invitee_quota', 'status', 'note',
    ];

    protected function casts(): array
    {
        return [
            'inviter_quota' => 'integer',
            'invitee_quota' => 'integer',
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
