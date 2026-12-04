<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Setting extends Model
{
    protected $table = 'settings';

    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = ['key', 'value'];

    public static function get(string $key, mixed $default = null): mixed
    {
        $row = static::query()->find($key);

        return $row?->value ?? $default;
    }

    public static function set(string $key, mixed $value): void
    {
        if ($value === null) {
            $value = '';
        }

        static::query()->updateOrCreate(['key' => $key], ['value' => is_scalar($value) ? (string) $value : json_encode($value)]);
    }

    public static function quotaPerUsd(): int
    {
        $value = (int) static::get('quota_per_usd', 0);

        if ($value > 0) {
            return $value;
        }

        return max(1, (int) config('relay.quota_per_usd', 500000));
    }

    public static function allAsArray(): array
    {
        return static::query()->pluck('value', 'key')->toArray();
    }
}
