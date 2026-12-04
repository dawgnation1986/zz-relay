<?php

namespace App\Services;

use App\Models\Channel;
use App\Models\ModelPrice;
use App\Models\Setting;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * 站点配置迁移：导出/导入渠道、模型价格、站点设置和支付配置。
 * 导出的文件包含上游 API Key 与支付密钥，只能由管理员保存。
 */
class ConfigTransferService
{
    public const FORMAT = 'zz-relay-config';
    public const VERSION = 1;

    private const SECRET_KEYS = [
        'payment_key',
        'oauth_github_client_secret',
        'oauth_google_client_secret',
        'mail_password',
    ];

    /**
     * 即使某个配置项还没保存过，导出文件也保留完整字段，迁移后不会丢分类。
     */
    private const DEFAULT_SETTINGS = [
        'site_name' => 'ZZ Relay',
        'registration_enabled' => '1',
        'email_verification_required' => '0',
        'default_quota' => '500000',
        'announcement' => '',
        'allow_user_create_token' => '1',
        'quota_per_usd' => '500000',
        'pricing_mode' => 'USER',
        'invite_reward_enabled' => '0',
        'invite_reward_unit' => 'quota',
        'invite_reward_inviter' => '0',
        'invite_reward_invitee' => '0',
        'oauth_github_client_id' => '',
        'oauth_github_client_secret' => '',
        'oauth_google_client_id' => '',
        'oauth_google_client_secret' => '',
        'mail_host' => '',
        'mail_provider' => 'custom',
        'mail_port' => '587',
        'mail_encryption' => 'tls',
        'mail_username' => '',
        'mail_password' => '',
        'mail_from_address' => '',
        'mail_from_name' => '',
        'balance_alert_enabled' => '0',
        'balance_alert_threshold' => '5',
        'balance_expiry_warning_days' => '7',
        'balance_alert_emails' => '',
        'payment_enabled' => '0',
        'payment_gateway' => 'https://pay.cyru.cn',
        'payment_pid' => '',
        'payment_key' => '',
        'payment_type' => 'alipay',
        'payment_methods' => 'alipay',
        'payment_currencies' => 'CNY,USD',
        'payment_usd_rate' => '7.2',
        'payment_quota_per_cny' => '70000',
        'payment_min' => '0.01',
        'payment_max' => '10000',
        'payment_shop_name' => 'ZZ 中转站充值',
        'payment_notify_url' => '',
        'payment_return_url' => '',
    ];

    public function export(): array
    {
        $settings = array_merge(self::DEFAULT_SETTINGS, Setting::allAsArray());
        $secrets = [];

        foreach (self::SECRET_KEYS as $key) {
            $value = (string) ($settings[$key] ?? '');
            unset($settings[$key]);

            if ($value === '') {
                continue;
            }

            if (str_starts_with($value, 'enc:')) {
                try {
                    $value = Crypt::decryptString(substr($value, 4));
                } catch (\Throwable $e) {
                    $value = '';
                }
            }

            if ($value !== '') {
                $secrets[$key] = $value;
            }
        }

        $channels = Channel::query()->orderBy('id')->get()->map(function (Channel $channel) {
            return [
                'id' => $channel->id,
                'name' => $channel->name,
                'provider' => $channel->provider,
                'type' => $channel->type,
                'base_url' => $channel->base_url,
                'api_key' => (string) $channel->api_key,
                'models' => $channel->models,
                'model_mapping' => $channel->model_mapping,
                'weight' => $channel->weight,
                'priority' => $channel->priority,
                'status' => (bool) $channel->status,
                'balance' => $channel->balance,
                'balance_currency' => $channel->balance_currency ?: 'CNY',
                'balance_expires_at' => $channel->balance_expires_at?->toDateTimeString(),
                'balance_source' => $channel->balance_source ?: 'manual',
                'balance_error' => $channel->balance_error,
            ];
        })->values()->all();

        $prices = ModelPrice::query()->orderBy('id')->get()->map(function (ModelPrice $price) {
            return [
                'model' => $price->model,
                'type' => $price->type,
                'prompt_ratio' => $price->prompt_ratio,
                'completion_ratio' => $price->completion_ratio,
                'fixed_quota' => $price->fixed_quota,
                'enabled' => (bool) $price->enabled,
                'remark' => $price->remark,
                'context_window' => $price->context_window,
                'max_output' => $price->max_output,
                'supports_tools' => (bool) $price->supports_tools,
                'supports_vision' => (bool) $price->supports_vision,
                'supports_reasoning' => (bool) $price->supports_reasoning,
            ];
        })->values()->all();

        return [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'exported_at' => now()->toIso8601String(),
            'site' => [
                'name' => Setting::get('site_name', 'ZZ 中转站'),
            ],
            'settings' => $settings,
            'secrets' => $secrets,
            'channels' => $channels,
            'prices' => $prices,
        ];
    }

    /**
     * @return array{settings: int, secrets: int, channels: int, prices: int}
     */
    public function import(array $data): array
    {
        if (($data['format'] ?? '') !== self::FORMAT) {
            throw new \InvalidArgumentException('不是 ZZ 中转站配置文件');
        }

        if ((int) ($data['version'] ?? 0) > self::VERSION) {
            throw new \InvalidArgumentException('配置文件版本高于当前程序，请先升级程序');
        }

        $settings = is_array($data['settings'] ?? null) ? $data['settings'] : [];
        $secrets = is_array($data['secrets'] ?? null) ? $data['secrets'] : [];
        $channels = is_array($data['channels'] ?? null) ? $data['channels'] : [];
        $prices = is_array($data['prices'] ?? null) ? $data['prices'] : [];

        $counts = ['settings' => 0, 'secrets' => 0, 'channels' => 0, 'prices' => 0];

        DB::transaction(function () use ($settings, $secrets, $channels, $prices, &$counts) {
            foreach ($settings as $key => $value) {
                if (! is_string($key) || $key === '' || in_array($key, self::SECRET_KEYS, true)) {
                    continue;
                }
                Setting::set($key, $value);
                $counts['settings']++;
            }

            foreach (self::SECRET_KEYS as $key) {
                $value = trim((string) ($secrets[$key] ?? ''));
                if ($value === '') {
                    continue;
                }
                Setting::set($key, 'enc:'.Crypt::encryptString($value));
                $counts['secrets']++;
            }

            foreach ($channels as $item) {
                if (! is_array($item) || trim((string) ($item['name'] ?? '')) === '') {
                    continue;
                }

                $payload = [
                    'name' => trim((string) $item['name']),
                    'provider' => (string) ($item['provider'] ?? 'custom'),
                    'type' => (string) ($item['type'] ?? 'openai_compatible'),
                    'base_url' => (string) ($item['base_url'] ?? ''),
                    'models' => (string) ($item['models'] ?? ''),
                    'model_mapping' => is_array($item['model_mapping'] ?? null)
                        ? json_encode($item['model_mapping'], JSON_UNESCAPED_UNICODE)
                        : (string) ($item['model_mapping'] ?? ''),
                    'weight' => max(1, (int) ($item['weight'] ?? 1)),
                    'priority' => max(0, (int) ($item['priority'] ?? 0)),
                    'status' => (bool) ($item['status'] ?? true),
                    'balance_currency' => (string) ($item['balance_currency'] ?? 'CNY'),
                    'balance_expires_at' => $item['balance_expires_at'] ?? null,
                ];

                if (array_key_exists('balance', $item)) {
                    $payload['balance'] = $item['balance'];
                    $payload['balance_updated_at'] = now();
                    $payload['balance_source'] = in_array(($item['balance_source'] ?? 'manual'), ['auto', 'manual'], true)
                        ? $item['balance_source']
                        : 'manual';
                    $payload['balance_error'] = $item['balance_error'] ?? null;
                }

                $apiKey = trim((string) ($item['api_key'] ?? ''));
                if ($apiKey !== '') {
                    $payload['api_key'] = $apiKey;
                }

                $channel = null;
                if (! empty($item['id'])) {
                    $channel = Channel::query()->find((int) $item['id']);
                }
                if (! $channel) {
                    $channel = Channel::query()->where('name', $payload['name'])->first();
                }

                if ($channel) {
                    $channel->update($payload);
                } else {
                    Channel::query()->create($payload);
                }
                $counts['channels']++;
            }

            foreach ($prices as $item) {
                if (! is_array($item) || trim((string) ($item['model'] ?? '')) === '') {
                    continue;
                }

                ModelPrice::query()->updateOrCreate(
                    ['model' => (string) $item['model']],
                    [
                        'type' => (string) ($item['type'] ?? 'chat'),
                        'prompt_ratio' => (float) ($item['prompt_ratio'] ?? 1),
                        'completion_ratio' => (float) ($item['completion_ratio'] ?? 1),
                        'fixed_quota' => max(0, (int) ($item['fixed_quota'] ?? 0)),
                        'enabled' => (bool) ($item['enabled'] ?? true),
                        'remark' => (string) ($item['remark'] ?? ''),
                        'context_window' => max(1024, (int) ($item['context_window'] ?? 32768)),
                        'max_output' => max(1, (int) ($item['max_output'] ?? 4096)),
                        'supports_tools' => (bool) ($item['supports_tools'] ?? false),
                        'supports_vision' => (bool) ($item['supports_vision'] ?? false),
                        'supports_reasoning' => (bool) ($item['supports_reasoning'] ?? false),
                    ]
                );
                $counts['prices']++;
            }
        });

        return $counts;
    }
}
