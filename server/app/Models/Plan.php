<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Plan extends Model
{
    protected $fillable = [
        'code', 'name', 'description', 'price_cny', 'quota', 'token_quota',
        'duration_days', 'features', 'status', 'sort', 'card_theme', 'card_effect',
    ];

    protected function casts(): array
    {
        return [
            'price_cny' => 'float',
            'quota' => 'integer',
            'token_quota' => 'integer',
            'duration_days' => 'integer',
            'status' => 'boolean',
            'sort' => 'integer',
        ];
    }

    public function subscriptions()
    {
        return $this->hasMany(UserSubscription::class);
    }

    public function featureList(): array
    {
        $value = $this->features;
        if (is_array($value)) return $value;

        $decoded = json_decode((string) $value, true);

        return is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : [];
    }

    public function toApiArray(): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'description' => $this->description,
            'price_cny' => (float) $this->price_cny,
            'quota' => (int) $this->quota,
            'token_quota' => (int) $this->token_quota,
            'duration_days' => (int) $this->duration_days,
            'features' => $this->featureList(),
            'status' => (bool) $this->status,
            'sort' => (int) $this->sort,
            'card_theme' => $this->card_theme ?: 'white',
            'card_effect' => $this->card_effect ?: 'none',
        ];
    }
}
