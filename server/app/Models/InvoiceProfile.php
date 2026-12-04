<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InvoiceProfile extends Model
{
    protected $fillable = [
        'user_id', 'type', 'title', 'tax_no', 'email', 'phone', 'address',
        'bank_name', 'bank_account', 'is_default',
    ];

    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function toApiArray(): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'title' => $this->title,
            'tax_no' => $this->tax_no,
            'email' => $this->email,
            'phone' => $this->phone,
            'address' => $this->address,
            'bank_name' => $this->bank_name,
            'bank_account' => $this->bank_account,
            'is_default' => $this->is_default,
            'created_at' => $this->created_at?->toDateTimeString(),
        ];
    }
}
