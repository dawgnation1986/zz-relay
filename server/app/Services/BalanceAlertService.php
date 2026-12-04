<?php

namespace App\Services;

use App\Models\Channel;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * 上游 API 账户余额汇总、自动刷新和余额预警。
 *
 * 余额来源：
 * - 支持余额接口的渠道（DeepSeek、OpenRouter 等）自动刷新；
 * - 接口不可用或未提供接口时保留上次值，并转入手动维护；
 * - 手动修改余额后来源标记为 manual。
 */
class BalanceAlertService
{
    public function __construct(private readonly ChannelHealthService $health)
    {
    }

    public function summary(): array
    {
        $threshold = $this->threshold();
        $warningDays = $this->warningDays();
        $channels = Channel::query()->orderByDesc('status')->orderBy('priority')->orderBy('id')->get();

        $items = [];
        $total = 0.0;
        $byCurrency = [];
        $lowCount = 0;
        $expiringCount = 0;
        $expiredCount = 0;
        $knownCount = 0;
        $autoCount = 0;
        $manualCount = 0;

        foreach ($channels as $channel) {
            $state = $this->state($channel, $threshold, $warningDays);
            $balance = $channel->balance !== null ? (float) $channel->balance : null;
            $currency = strtoupper((string) ($channel->balance_currency ?: 'CNY'));
            $autoSupported = in_array($channel->provider, ['siliconflow', 'deepseek', 'openrouter'], true);
            $source = $channel->balance_source ?: 'manual';

            if ($balance !== null) {
                $knownCount++;
                $total += $balance;
                $byCurrency[$currency] = ($byCurrency[$currency] ?? 0) + $balance;
            }

            if ($source === 'auto') {
                $autoCount++;
            } else {
                $manualCount++;
            }

            if ($state['low']) {
                $lowCount++;
            }
            if ($state['expiring']) {
                $expiringCount++;
            }
            if ($state['expired']) {
                $expiredCount++;
            }

            $items[] = [
                'id' => $channel->id,
                'name' => $channel->name,
                'provider' => $channel->provider,
                'status' => $channel->status,
                'auto_disabled' => $channel->auto_disabled,
                'balance' => $balance,
                'currency' => $currency,
                'expires_at' => $channel->balance_expires_at?->toDateTimeString(),
                'updated_at' => $channel->balance_updated_at?->toDateTimeString(),
                'tested_at' => $channel->tested_at?->toDateTimeString(),
                'alert_at' => $channel->balance_alert_at?->toDateTimeString(),
                'alert_type' => $channel->balance_alert_type,
                'low' => $state['low'],
                'expiring' => $state['expiring'],
                'expired' => $state['expired'],
                'alert_label' => $state['label'],
                'can_refresh' => $autoSupported,
                'source' => $source,
                'error' => $channel->balance_error,
            ];
        }

        return [
            'total' => round($total, 4),
            'currency' => $this->displayCurrency($byCurrency),
            'by_currency' => array_map(fn ($value) => round($value, 4), $byCurrency),
            'count' => count($items),
            'known_count' => $knownCount,
            'auto_count' => $autoCount,
            'manual_count' => $manualCount,
            'low_count' => $lowCount,
            'expiring_count' => $expiringCount,
            'expired_count' => $expiredCount,
            'threshold' => $threshold,
            'warning_days' => $warningDays,
            'alert_enabled' => $this->enabled(),
            'channels' => $items,
        ];
    }

    public function refreshAll(): array
    {
        $refreshed = [];
        $failed = [];

        foreach (Channel::query()->orderBy('id')->get() as $channel) {
            try {
                $value = $this->health->refreshBalance($channel);
                if ($value === null) {
                    $failed[] = [
                        'id' => $channel->id,
                        'name' => $channel->name,
                        'message' => $channel->balance_error ?: '上游未返回余额，请手动维护',
                    ];
                } else {
                    $refreshed[] = [
                        'id' => $channel->id,
                        'name' => $channel->name,
                        'balance' => $value,
                        'currency' => $channel->balance_currency ?: 'CNY',
                    ];
                }
            } catch (\Throwable $e) {
                $failed[] = ['id' => $channel->id, 'name' => $channel->name, 'message' => $e->getMessage()];
            }
        }

        return [
            'refreshed' => $refreshed,
            'failed' => $failed,
            'summary' => $this->summary(),
        ];
    }

    public function settings(): array
    {
        return [
            'enabled' => $this->enabled(),
            'threshold' => $this->threshold(),
            'warning_days' => $this->warningDays(),
            'emails' => (string) Setting::get('balance_alert_emails', ''),
            'recipients' => $this->recipients(),
        ];
    }

    /**
     * 检查余额并在需要时发送一封汇总预警邮件。
     *
     * @return array{enabled: bool, sent: bool, alerts: array, message: string, recipients: array}
     */
    public function check(bool $force = false): array
    {
        if (! $this->enabled()) {
            return [
                'enabled' => false,
                'sent' => false,
                'alerts' => [],
                'message' => 'API 余额预警未开启',
                'recipients' => [],
            ];
        }

        $threshold = $this->threshold();
        $warningDays = $this->warningDays();
        $alerts = [];
        $cleared = 0;

        foreach (Channel::query()->orderBy('id')->get() as $channel) {
            $state = $this->state($channel, $threshold, $warningDays);
            $types = [];

            if ($state['low']) {
                $types[] = 'low';
            }
            if ($state['expired']) {
                $types[] = 'expired';
            } elseif ($state['expiring']) {
                $types[] = 'expiring';
            }

            if ($types === []) {
                if ($channel->balance_alert_at !== null || $channel->balance_alert_type !== null) {
                    $channel->forceFill(['balance_alert_at' => null, 'balance_alert_type' => null])->save();
                    $cleared++;
                }
                continue;
            }

            $type = implode(',', $types);

            if (! $force
                && $channel->balance_alert_at !== null
                && $channel->balance_alert_at->gt(now()->subDay())
                && $channel->balance_alert_type === $type) {
                continue;
            }

            $alerts[] = [
                'channel' => $channel,
                'type' => $type,
                'state' => $state,
                'balance' => $channel->balance !== null ? (float) $channel->balance : null,
                'currency' => strtoupper((string) ($channel->balance_currency ?: 'CNY')),
                'expires_at' => $channel->balance_expires_at,
            ];
        }

        if ($alerts === []) {
            return [
                'enabled' => true,
                'sent' => false,
                'alerts' => [],
                'message' => '没有需要发送的余额预警',
                'recipients' => [],
            ];
        }

        $recipients = $this->recipients();
        if ($recipients === []) {
            return [
                'enabled' => true,
                'sent' => false,
                'alerts' => count($alerts),
                'message' => '没有配置预警收件邮箱，也没有可用的管理员邮箱',
                'recipients' => [],
            ];
        }

        $siteName = (string) Setting::get('site_name', 'ZZ Relay');
        $lines = ["{$siteName} API 余额预警", ''];
        foreach ($alerts as $alert) {
            /** @var Channel $channel */
            $channel = $alert['channel'];
            $balance = $alert['balance'];
            $lines[] = sprintf(
                '- %s：余额 %s %s，%s',
                $channel->name,
                $balance === null ? '未知' : number_format($balance, 4, '.', ''),
                $alert['currency'],
                $alert['state']['label']
            );
            $lines[] = '  到期时间：'.($alert['expires_at']?->toDateTimeString() ?: '未设置');
        }
        $lines[] = '';
        $lines[] = '请及时充值或续期，避免上游 API 不可用。';
        $lines[] = '检查时间：'.now()->toDateTimeString();

        try {
            MailConfigService::apply();
            Mail::raw(implode("\n", $lines), function ($message) use ($recipients, $siteName, $alerts) {
                $message->to($recipients)->subject($siteName.' API 余额预警（'.count($alerts).' 个渠道）');
            });
        } catch (\Throwable $e) {
            Log::error('balance alert mail failed', ['error' => $e->getMessage()]);

            return [
                'enabled' => true,
                'sent' => false,
                'alerts' => count($alerts),
                'message' => '预警邮件发送失败：'.$e->getMessage(),
                'recipients' => $recipients,
            ];
        }

        foreach ($alerts as $alert) {
            $alert['channel']->forceFill([
                'balance_alert_at' => now(),
                'balance_alert_type' => $alert['type'],
            ])->save();
        }

        return [
            'enabled' => true,
            'sent' => true,
            'alerts' => count($alerts),
            'cleared' => $cleared,
            'message' => '预警邮件已发送'.($cleared ? '，并清理了 '.$cleared.' 个已恢复渠道' : ''),
            'recipients' => $recipients,
        ];
    }

    private function state(Channel $channel, float $threshold, int $warningDays): array
    {
        $balance = $channel->balance !== null ? (float) $channel->balance : null;
        $expires = $channel->balance_expires_at;
        $low = $balance !== null && $balance <= $threshold;
        $expired = $expires !== null && $expires->isPast();
        $expiring = $expires !== null && ! $expired && $expires->lte(now()->addDays($warningDays));

        $labels = [];
        if ($low) {
            $labels[] = $balance <= 0 ? '余额已耗尽' : '余额低于预警线';
        }
        if ($expired) {
            $labels[] = '余额已过期';
        } elseif ($expiring) {
            $labels[] = '余额即将过期';
        }

        return [
            'low' => $low,
            'expired' => $expired,
            'expiring' => $expiring,
            'label' => $labels === [] ? '正常' : implode('、', $labels),
        ];
    }

    private function enabled(): bool
    {
        return in_array((string) Setting::get('balance_alert_enabled', '0'), ['1', 'true', 'on'], true);
    }

    private function threshold(): float
    {
        return max(0, (float) Setting::get('balance_alert_threshold', '5'));
    }

    private function warningDays(): int
    {
        return max(0, (int) Setting::get('balance_expiry_warning_days', '7'));
    }

    private function recipients(): array
    {
        $raw = (string) Setting::get('balance_alert_emails', '');
        $emails = preg_split('/[,，;\s]+/u', $raw) ?: [];
        $emails = array_values(array_filter(array_map('trim', $emails), fn ($email) => filter_var($email, FILTER_VALIDATE_EMAIL)));

        if ($emails === []) {
            $adminEmail = User::query()->where('role', 'admin')->whereNotNull('email')->value('email');
            if ($adminEmail && filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
                $emails[] = $adminEmail;
            }
        }

        return array_values(array_unique($emails));
    }

    private function displayCurrency(array $byCurrency): string
    {
        if ($byCurrency === []) {
            return 'CNY';
        }

        arsort($byCurrency);

        return (string) array_key_first($byCurrency);
    }
}
