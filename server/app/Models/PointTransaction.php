<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PointTransaction extends Model
{
    protected $fillable = ['user_id', 'type', 'amount', 'balance_after', 'remark', 'operator_id'];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'balance_after' => 'integer',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function operator()
    {
        return $this->belongsTo(User::class, 'operator_id');
    }

    public function toApiArray(): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'source_label' => [
                'purchase' => '在线购买',
                'redeem' => '兑换码',
                'admin' => '后台调整',
                'convert' => '余额兑换',
                'refund' => '退款退回',
                'consume' => 'API 调用',
            ][$this->type] ?? $this->type,
            'amount' => $this->amount,
            'balance_after' => $this->balance_after,
            'remark' => $this->remark,
            'operator' => $this->relationLoaded('operator') ? $this->operator?->username : null,
            'created_at' => $this->created_at?->toDateTimeString(),
        ];
    }
}
