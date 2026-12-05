<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PointTransaction extends Model
{
    protected $fillable = [
        'user_id', 'type', 'source', 'source_id', 'amount',
        'balance_before', 'balance_after', 'remark',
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
            'purchase' => '在线购买',
            'redeem' => '兑换码',
            'admin' => '后台调整',
            'convert' => '余额转入',
            'refund' => '退款退回',
            'consume' => 'API 调用',
            'opening' => '期初余额',
        ][$type] ?? $type;
    }

    public function toApiArray(): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'type_label' => self::typeLabel((string) $this->type),
            'source_label' => self::typeLabel((string) $this->type),
            'source' => $this->source,
            'source_id' => $this->source_id,
            'amount' => (int) $this->amount,
            'direction' => (int) $this->amount >= 0 ? 'credit' : 'debit',
            'balance_before' => (int) $this->balance_before,
            'balance_after' => (int) $this->balance_after,
            'remark' => $this->remark,
            'operator' => $this->relationLoaded('operator') ? $this->operator?->username : null,
            'idempotency_key' => $this->idempotency_key,
            'metadata' => $this->metadata,
            'created_at' => $this->created_at?->toDateTimeString(),
        ];
    }
}
