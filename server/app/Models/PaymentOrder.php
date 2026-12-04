<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class PaymentOrder extends Model
{
    protected $fillable = [
        'order_no', 'user_id', 'amount', 'quota', 'status', 'pay_type',
        'trade_no', 'pay_token', 'notify_raw', 'paid_at', 'delivered_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'quota' => 'integer',
            'paid_at' => 'datetime',
            'delivered_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public static function newOrderNo(): string
    {
        return 'ZZ'.date('YmdHis').strtoupper(Str::random(6));
    }

    public function toAdminArray(): array
    {
        return [
            'id' => $this->id,
            'order_no' => $this->order_no,
            'username' => $this->relationLoaded('user') ? $this->user?->username : null,
            'amount' => (float) $this->amount,
            'quota' => $this->quota,
            'status' => $this->status,
            'pay_type' => $this->pay_type,
            'trade_no' => $this->trade_no,
            'created_at' => $this->created_at?->toDateTimeString(),
            'paid_at' => $this->paid_at?->toDateTimeString(),
            'delivered_at' => $this->delivered_at?->toDateTimeString(),
        ];
    }
}
