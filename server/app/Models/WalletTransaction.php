<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WalletTransaction extends Model
{
    protected $fillable = [
        'user_id', 'type', 'source', 'source_id', 'amount',
        'balance_before', 'balance_after', 'currency', 'remark',
        'operator_id', 'idempotency_key', 'metadata',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'balance_before' => 'integer',
            'balance_after' => 'integer',
            'metadata' => 'array',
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

    public static function typeLabel(string $type): string
    {
        return [
            'opening' => '期初余额',
            'recharge' => '在线充值',
            'admin' => '后台调整',
            'consume' => 'API 调用',
            'convert' => '余额转入额度',
            'redeem' => '兑换码',
            'invite' => '邀请奖励',
            'plan_bonus' => '套餐赠送',
            'signup' => '注册赠送',
            'refund' => '退款退回',
        ][$type] ?? $type;
    }

    public function toApiArray(): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'type_label' => self::typeLabel((string) $this->type),
            'source' => $this->source,
            'source_id' => $this->source_id,
            'amount' => (int) $this->amount,
            'direction' => (int) $this->amount >= 0 ? 'credit' : 'debit',
            'balance_before' => (int) $this->balance_before,
            'balance_after' => (int) $this->balance_after,
            'currency' => $this->currency,
            'remark' => $this->remark,
            'operator' => $this->relationLoaded('operator') ? $this->operator?->username : null,
            'idempotency_key' => $this->idempotency_key,
            'metadata' => $this->metadata,
            'created_at' => $this->created_at?->toDateTimeString(),
        ];
    }
}
