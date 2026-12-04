<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InvoiceRequest extends Model
{
    protected $fillable = [
        'user_id', 'payment_order_id', 'invoice_profile_id', 'type', 'title', 'tax_no',
        'email', 'amount', 'status', 'invoice_no', 'remark', 'handled_by', 'issued_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'issued_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function order()
    {
        return $this->belongsTo(PaymentOrder::class, 'payment_order_id');
    }

    public function profile()
    {
        return $this->belongsTo(InvoiceProfile::class, 'invoice_profile_id');
    }

    public function toApiArray(): array
    {
        return [
            'id' => $this->id,
            'order_no' => $this->relationLoaded('order') ? $this->order?->order_no : null,
            'type' => $this->type,
            'title' => $this->title,
            'tax_no' => $this->tax_no,
            'email' => $this->email,
            'amount' => (float) $this->amount,
            'status' => $this->status,
            'invoice_no' => $this->invoice_no,
            'remark' => $this->remark,
            'issued_at' => $this->issued_at?->toDateTimeString(),
            'created_at' => $this->created_at?->toDateTimeString(),
            'updated_at' => $this->updated_at?->toDateTimeString(),
            'username' => $this->relationLoaded('user') ? $this->user?->username : null,
        ];
    }
}
