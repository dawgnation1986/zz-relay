<?php

namespace App\Services;

use App\Models\Channel;
use App\Models\RelayLog;
use App\Models\Setting;

/**
 * 管理员仪表盘的站点健康、警告和错误汇总。
 */
class SiteHealthService
{
    /**
     * @param  array<string, mixed>  $balanceSummary
     * @return array{health: array, warnings: array, errors: array}
     */
    public function report(array $balanceSummary, float $successRate, int $pendingOrders): array
    {
        $channels = Channel::query()->get();
        $totalChannels = $channels->count();
        $activeChannels = $channels->where('status', true)->count();
        $failedChannels = $channels->filter(
            fn (Channel $channel) => str_starts_with((string) $channel->test_result, '健康检查失败')
        )->count();
        $autoDisabled = $channels->where('auto_disabled', true)->count();
        $untested = $channels->filter(
            fn (Channel $channel) => $channel->status
                && ($channel->tested_at === null || $channel->tested_at->lt(now()->subMinutes(30)))
        )->count();

        $since = now()->subDay();
        $errorLogs = RelayLog::query()
            ->with(['user', 'channel'])
            ->where('created_at', '>=', $since)
            ->where('status', '>=', 400)
            ->orderByDesc('id')
            ->limit(5)
            ->get();

        $total24h = RelayLog::query()->where('created_at', '>=', $since)->count();
        $errorTotal24h = RelayLog::query()
            ->where('created_at', '>=', $since)
            ->where('status', '>=', 400)
            ->count();
        $serverError24h = RelayLog::query()
            ->where('created_at', '>=', $since)
            ->where('status', '>=', 500)
            ->count();
        $errorRate24h = $total24h > 0 ? round($errorTotal24h * 100 / $total24h, 1) : 0.0;

        $warningItems = $this->warnings(
            $balanceSummary,
            $totalChannels,
            $activeChannels,
            $failedChannels,
            $autoDisabled,
            $untested,
            $pendingOrders
        );

        $errorItems = $errorLogs->map(fn (RelayLog $log) => [
            'id' => $log->id,
            'status' => $log->status,
            'model' => $log->model,
            'channel' => $log->channel?->name,
            'user' => $log->user?->username,
            'error' => $log->error ? mb_substr((string) $log->error, 0, 160) : null,
            'created_at' => $log->created_at?->toDateTimeString(),
        ])->values()->all();

        $warningLevel = $this->warningLevel($warningItems);
        $errorLevel = $serverError24h > 0
            ? ($serverError24h >= 5 ? 'high' : 'medium')
            : ($errorTotal24h > 0 ? 'medium' : 'low');

        $health = $this->health(
            $balanceSummary,
            $totalChannels,
            $activeChannels,
            $failedChannels,
            $autoDisabled,
            $untested,
            $successRate,
            $total24h,
            $errorTotal24h,
            $serverError24h
        );

        return [
            'health' => $health,
            'warnings' => [
                'count' => count($warningItems),
                'level' => $warningLevel,
                'label' => $warningItems === [] ? '正常' : $this->levelLabel($warningLevel, 'warning'),
                'items' => $warningItems,
            ],
            'errors' => [
                'count' => $errorTotal24h,
                'server_count' => $serverError24h,
                'rate' => $errorRate24h,
                'level' => $errorLevel,
                'label' => $this->levelLabel($errorLevel, 'error'),
                'items' => $errorItems,
            ],
        ];
    }

    /**
     * @return array<int, array{level: string, title: string, detail: string, action?: string}>
     */
    private function warnings(
        array $balanceSummary,
        int $totalChannels,
        int $activeChannels,
        int $failedChannels,
        int $autoDisabled,
        int $untested,
        int $pendingOrders
    ): array {
        $items = [];
        $add = function (string $level, string $title, string $detail, string $action = '') use (&$items): void {
            $items[] = array_filter([
                'level' => $level,
                'title' => $title,
                'detail' => $detail,
                'action' => $action,
            ], fn ($value) => $value !== '');
        };

        if ($totalChannels === 0) {
            $add('critical', '站点还没有配置渠道', '没有上游渠道时无法对外提供 API。', '/channels');
        } elseif ($activeChannels === 0) {
            $add('critical', '没有启用的上游渠道', '所有渠道都处于停用状态，调用会直接失败。', '/channels');
        }

        if ($failedChannels > 0) {
            $add('critical', "{$failedChannels} 个渠道健康检查失败", '请检查 Base URL、Key 和上游状态。', '/channels');
        }
        if ($autoDisabled > 0) {
            $add('critical', "{$autoDisabled} 个渠道被自动停用", '连续调用失败后触发了自动停用。', '/channels');
        }
        if ($untested > 0) {
            $add('warning', "{$untested} 个渠道超过 30 分钟未检查", '健康检查可能没有正常运行。', '/channels');
        }

        $expired = (int) ($balanceSummary['expired_count'] ?? 0);
        $low = (int) ($balanceSummary['low_count'] ?? 0);
        $expiring = (int) ($balanceSummary['expiring_count'] ?? 0);

        if ($expired > 0) {
            $add('critical', "{$expired} 个渠道余额已过期", '请尽快续期或更换上游 Key。', '/balances');
        }
        if ($low > 0) {
            $add('warning', "{$low} 个渠道余额低于预警线", '余额不足可能导致上游调用失败。', '/balances');
        }
        if ($expiring > 0) {
            $add('info', "{$expiring} 个渠道余额即将到期", '请在到期前完成续期。', '/balances');
        }

        if ($pendingOrders > 0) {
            $add('info', "{$pendingOrders} 笔充值订单待处理", '检查支付回调或手动补单。', '/payments');
        }

        $alertEnabled = in_array((string) Setting::get('balance_alert_enabled', '0'), ['1', 'true', 'on'], true);
        if ($alertEnabled && ! MailConfigService::isConfigured()) {
            $add('warning', '余额预警已开启但 SMTP 未配置', '预警邮件目前无法发出。', '/settings');
        }

        $failedBalance = Channel::query()
            ->whereNotNull('balance_error')
            ->where('balance_error', '!=', '')
            ->count();
        if ($failedBalance > 0) {
            $add('info', "{$failedBalance} 个渠道无法自动获取余额", '已保留上次余额，可手动维护。', '/balances');
        }

        return $items;
    }

    private function health(
        array $balanceSummary,
        int $totalChannels,
        int $activeChannels,
        int $failedChannels,
        int $autoDisabled,
        int $untested,
        float $successRate,
        int $total24h,
        int $errorTotal24h,
        int $serverError24h
    ): array {
        $score = 100.0;

        if ($totalChannels === 0) {
            $score -= 40;
        } else {
            $score -= (1 - ($activeChannels / max(1, $totalChannels))) * 25;
        }

        $score -= min(24, $failedChannels * 16);
        $score -= min(20, $autoDisabled * 10);
        $score -= min(12, $untested * 4);
        $score -= min(24, max(0, 100 - $successRate) * 0.8);
        $score -= min(20, $serverError24h * 4);
        $errorRate24h = $total24h > 0 ? $errorTotal24h * 100 / $total24h : 0;
        $score -= min(10, $errorRate24h * 0.4);

        $expired = (int) ($balanceSummary['expired_count'] ?? 0);
        $low = (int) ($balanceSummary['low_count'] ?? 0);
        $expiring = (int) ($balanceSummary['expiring_count'] ?? 0);
        $score -= min(24, $expired * 12);
        $score -= min(16, $low * 6);
        $score -= min(8, $expiring * 2);

        $score = (int) round(max(0, min(100, $score)));
        [$grade, $label] = match (true) {
            $score >= 90 => ['A', '优秀'],
            $score >= 80 => ['B', '良好'],
            $score >= 65 => ['C', '一般'],
            $score >= 50 => ['D', '警告'],
            default => ['E', '危险'],
        };

        $balanceScore = 100;
        if ($expired > 0) {
            $balanceScore = 30;
        } elseif ($low > 0) {
            $balanceScore = 60;
        } elseif ($expiring > 0) {
            $balanceScore = 80;
        } elseif (($balanceSummary['known_count'] ?? 0) === 0) {
            $balanceScore = 50;
        }

        return [
            'score' => $score,
            'grade' => $grade,
            'label' => $label,
            'summary' => $score >= 90
                ? '渠道、余额和调用状态都很稳定'
                : ($score >= 80
                    ? '整体稳定，仍有少量需要关注的项'
                    : ($score >= 65 ? '存在需要处理的风险项' : '站点健康度较低，请尽快排查')),
            'metrics' => [
                [
                    'key' => 'channels',
                    'label' => '渠道可用',
                    'value' => "{$activeChannels}/{$totalChannels}",
                    'score' => $totalChannels > 0 ? (int) round($activeChannels * 100 / $totalChannels) : 0,
                ],
                [
                    'key' => 'success',
                    'label' => '7 天成功率',
                    'value' => number_format($successRate, 1).'%',
                    'score' => (int) round(max(0, min(100, $successRate))),
                ],
                [
                    'key' => 'balance',
                    'label' => '余额健康',
                    'value' => $expired > 0
                        ? "已过期 {$expired}"
                        : ($low > 0
                            ? "低余额 {$low}"
                            : (($balanceSummary['known_count'] ?? 0) > 0 ? '正常' : '未填写')),
                    'score' => $balanceScore,
                ],
                [
                    'key' => 'errors',
                    'label' => '24h 错误率',
                    'value' => number_format($errorRate24h, 1).'%',
                    'score' => (int) round(max(0, 100 - $errorRate24h)),
                ],
            ],
            'generated_at' => now()->toDateTimeString(),
        ];
    }

    private function warningLevel(array $items): string
    {
        if ($items === []) {
            return 'low';
        }

        $levels = array_column($items, 'level');
        if (in_array('critical', $levels, true) || count($items) >= 4) {
            return 'high';
        }
        if (in_array('warning', $levels, true)) {
            return 'medium';
        }

        return 'low';
    }

    private function levelLabel(string $level, string $context): string
    {
        return match ($level) {
            'high' => $context === 'error' ? '严重' : '高风险',
            'medium' => $context === 'error' ? '注意' : '中风险',
            default => $context === 'warning' ? '低风险' : '正常',
        };
    }
}
