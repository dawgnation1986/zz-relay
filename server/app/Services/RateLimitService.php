<?php

namespace App\Services;

use App\Exceptions\RateLimitException;
use App\Models\Token;
use Illuminate\Support\Facades\DB;

class RateLimitService
{
    public function acquire(Token $token, int $promptTokens = 0, int $maxOutput = 0): array
    {
        $minute = (int) floor(time() / 60);
        $rpm = (int) ($token->rpm_limit ?? 0);
        $tpm = (int) ($token->tpm_limit ?? 0);
        $concurrency = (int) ($token->concurrency_limit ?? 0);

        if ($rpm > 0) {
            $count = $this->hit("rpm:{$token->id}:{$minute}", 70, 1);
            if ($count > $rpm) {
                throw new RateLimitException("该 API Key 每分钟最多 {$rpm} 次请求", 60, 'rpm');
            }
        }

        if ($tpm > 0) {
            $estimate = max(1, $promptTokens) + max(0, $maxOutput);
            if ($estimate > $tpm) {
                throw new RateLimitException("本次请求预计 {$estimate} tokens，超过该 Key 每分钟 {$tpm} tokens 的限制", 60, 'tpm');
            }

            $count = $this->hit("tpm:{$token->id}:{$minute}", 70, $estimate);
            if ($count > $tpm) {
                throw new RateLimitException("该 API Key 每分钟最多 {$tpm} tokens", 60, 'tpm');
            }
        }

        $concurrencyKey = null;

        if ($concurrency > 0) {
            $concurrencyKey = "concurrent:{$token->id}";
            $active = $this->hit($concurrencyKey, 300, 1);

            if ($active > $concurrency) {
                $this->decrement($concurrencyKey);
                throw new RateLimitException("该 API Key 最多同时 {$concurrency} 个请求", 5, 'concurrency');
            }
        }

        $this->cleanup();

        return [
            'token_id' => $token->id,
            'concurrency_key' => $concurrencyKey,
        ];
    }

    public function release(?array $lease): void
    {
        if (! $lease || empty($lease['concurrency_key'])) {
            return;
        }

        $this->decrement('concurrent:'.($lease['token_id'] ?? 0));
    }

    private function hit(string $key, int $ttl, int $amount): int
    {
        $now = now();
        $expires = $now->copy()->addSeconds($ttl);

        DB::statement(
            'INSERT INTO rate_limit_counters ("key", value, expires_at) VALUES (?, ?, ?)
             ON CONFLICT("key") DO UPDATE SET
                value = CASE WHEN rate_limit_counters.expires_at <= ? THEN ? ELSE rate_limit_counters.value + ? END,
                expires_at = CASE WHEN rate_limit_counters.expires_at <= ? THEN ? ELSE rate_limit_counters.expires_at END',
            [$key, $amount, $expires, $now, $amount, $amount, $now, $expires]
        );

        return (int) DB::table('rate_limit_counters')->where('key', $key)->value('value');
    }

    private function decrement(string $key): void
    {
        DB::statement(
            'UPDATE rate_limit_counters SET value = CASE WHEN value > 0 THEN value - 1 ELSE 0 END WHERE "key" = ?',
            [$key]
        );
        DB::table('rate_limit_counters')->where('key', $key)->where('value', '<=', 0)->delete();
    }

    private function cleanup(): void
    {
        if (random_int(1, 200) !== 1) {
            return;
        }

        DB::table('rate_limit_counters')->where('expires_at', '<', now()->subMinute())->delete();
    }
}
