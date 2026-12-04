<?php

namespace App\Services;

use App\Models\Channel;
use Illuminate\Support\Facades\Log;

class ChannelHealthService
{
    public function __construct(private readonly ProviderProbe $probe)
    {
    }

    /**
     * @return array{ok: bool, message: string, status: int, latency: int, balance: ?float}
     */
    public function check(Channel $channel, bool $disableAfterFailures = true): array
    {
        $models = $channel->modelList();
        $model = '';

        foreach ($models as $candidate) {
            if ($candidate !== '*' && $candidate !== '') {
                $model = $candidate;
                break;
            }
        }

        if ($model === '') {
            return ['ok' => false, 'message' => '渠道没有配置具体模型，无法做对话测试', 'status' => 0, 'latency' => 0, 'balance' => null];
        }

        try {
            $result = $this->probe->testChat(
                (string) $channel->type,
                (string) $channel->base_url,
                (string) $channel->api_key,
                $model
            );
        } catch (\Throwable $e) {
            $result = ['ok' => false, 'status' => 0, 'latency' => 0, 'message' => $e->getMessage(), 'sample' => ''];
        }

        $balance = $this->refreshBalance($channel);

        if ($result['ok']) {
            $channel->forceFill([
                'tested_at' => now(),
                'test_result' => '健康检查成功：'.$model.'，'.$result['latency'].'ms',
                'fail_count' => 0,
                'last_error' => null,
                'auto_disabled' => false,
                'balance' => $balance ?? $channel->balance,
            ])->save();

            return [
                'ok' => true,
                'message' => $channel->test_result,
                'status' => (int) $result['status'],
                'latency' => (int) $result['latency'],
                'balance' => $balance,
            ];
        }

        $failCount = (int) $channel->fail_count + 1;
        $threshold = max(1, (int) config('relay.health_fail_threshold', 3));
        $autoDisable = $disableAfterFailures && $failCount >= $threshold;

        $channel->forceFill([
            'tested_at' => now(),
            'test_result' => '健康检查失败：'.mb_substr((string) $result['message'], 0, 200),
            'fail_count' => $failCount,
            'last_error' => mb_substr((string) $result['message'], 0, 1000),
            'auto_disabled' => $autoDisable ? true : $channel->auto_disabled,
            'status' => $autoDisable ? false : $channel->status,
            'balance' => $balance ?? $channel->balance,
        ])->save();

        return [
            'ok' => false,
            'message' => $channel->test_result,
            'status' => (int) $result['status'],
            'latency' => (int) $result['latency'],
            'balance' => $balance,
        ];
    }

    public function refreshBalance(Channel $channel): ?float
    {
        $base = rtrim((string) $channel->base_url, '/');
        $url = null;
        $unsupported = null;

        if ($channel->provider === 'siliconflow') {
            // SiliconFlow 的 /user/info 曾下线，但仍然先尝试；接口不可用时记录失败原因并转手动维护。
            $url = preg_replace('#/(v1|compatible-mode/v1)$#i', '', $base).'/v1/user/info';
        } elseif ($channel->provider === 'deepseek') {
            $url = preg_replace('#/v1$#i', '', $base).'/user/balance';
        } elseif ($channel->provider === 'openrouter') {
            $url = preg_replace('#/v1$#i', '', $base).'/api/v1/credits';
        } else {
            $unsupported = '该上游未提供余额查询接口，请手动维护';
        }

        if (! $url) {
            $this->storeBalanceError($channel, (string) $unsupported);

            return null;
        }

        $ch = curl_init($url);
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer '.$channel->api_key,
            ],
        ];
        $cacert = config('relay.cacert');
        if (is_string($cacert) && is_file($cacert)) {
            $options[CURLOPT_CAINFO] = $cacert;
        }
        curl_setopt_array($ch, $options);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($status < 200 || $status >= 300 || ! is_string($raw)) {
            Log::debug('channel balance query failed', ['channel' => $channel->id, 'status' => $status]);
            $message = 'HTTP '.$status;
            if ($curlError !== '') {
                $message .= '：'.$curlError;
            }
            $decoded = json_decode((string) $raw, true);
            if (is_array($decoded)) {
                $message .= '：'.mb_substr((string) ($decoded['message'] ?? $decoded['error'] ?? ''), 0, 160);
            }
            $this->storeBalanceError($channel, $message);

            return null;
        }

        $body = json_decode($raw, true);

        if ($channel->provider === 'openrouter' && is_array($body['data'] ?? null)) {
            $total = $body['data']['total_credits'] ?? null;
            $usage = $body['data']['total_usage'] ?? null;
            if (is_numeric($total)) {
                $value = max(0, (float) $total - (is_numeric($usage) ? (float) $usage : 0));

                return $this->storeBalance($channel, $value, 'USD');
            }
        }

        $value = $this->findBalance($body);
        if ($value === null) {
            $this->storeBalanceError($channel, '上游返回数据中没有可识别的余额字段');

            return null;
        }

        $currency = $channel->provider === 'deepseek' ? 'CNY' : ($channel->balance_currency ?: 'CNY');

        return $this->storeBalance($channel, $value, $currency);
    }

    private function storeBalance(Channel $channel, float $value, string $currency): float
    {
        $channel->forceFill([
            'balance' => $value,
            'balance_currency' => strtoupper($currency),
            'balance_updated_at' => now(),
            'balance_source' => 'auto',
            'balance_error' => null,
        ])->save();

        return $value;
    }

    private function storeBalanceError(Channel $channel, string $message): void
    {
        $message = mb_substr($message, 0, 500);

        if ($channel->balance_error === $message) {
            return;
        }

        $channel->forceFill([
            'balance_error' => $message,
        ])->save();
    }

    private function findBalance(mixed $node): ?float
    {
        if (! is_array($node)) {
            return null;
        }

        foreach (['balance', 'totalBalance', 'total_balance', 'available_balance', 'availableBalance'] as $key) {
            if (isset($node[$key]) && is_numeric($node[$key])) {
                return (float) $node[$key];
            }
        }

        foreach ($node as $value) {
            if (is_array($value)) {
                $found = $this->findBalance($value);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }
}
