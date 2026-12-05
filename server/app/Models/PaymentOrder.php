<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class PaymentOrder extends Model
{
    protected $fillable = [
        'order_no', 'user_id', 'amount', 'currency', 'pay_amount', 'exchange_rate', 'quota', 'status', 'pay_type',
        'order_type', 'plan_id', 'plan_name', 'subscription_days',
        'trade_no', 'pay_token', 'notify_raw', 'paid_at', 'delivered_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'pay_amount' => 'decimal:2',
            'exchange_rate' => 'decimal:6',
            'quota' => 'integer',
            'subscription_days' => 'integer',
            'paid_at' => 'datetime',
            'delivered_at' => 'datetime',
        ];
    }

    public function plan()
    {
        return $this->belongsTo(Plan::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function invoiceRequests()
    {
        return $this->hasMany(InvoiceRequest::class);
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
            'currency' => $this->currency ?: 'CNY',
            'pay_amount' => (float) ($this->pay_amount ?: $this->amount),
            'exchange_rate' => (float) ($this->exchange_rate ?: 1),
            'quota' => $this->quota,
            'order_type' => $this->order_type ?: 'recharge',
            'plan_id' => $this->plan_id,
            'plan_name' => $this->plan_name,
            'subscription_days' => $this->subscription_days,
            'status' => $this->status,
            'pay_type' => $this->pay_type,
            'trade_no' => $this->trade_no,
            'created_at' => $this->created_at?->toDateTimeString(),
            'paid_at' => $this->paid_at?->toDateTimeString(),
            'delivered_at' => $this->delivered_at?->toDateTimeString(),
        ];
    }
}
