<?php

namespace App\Console\Commands;

use App\Models\Setting;
use App\Models\UserSubscription;
use App\Services\MailConfigService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class SendSubscriptionReminders extends Command
{
    protected $signature = 'subscriptions:remind {--dry-run : 只列出即将到期的订阅，不发送邮件}';

    protected $description = '向即将到期的月付套餐用户发送续费提醒';

    public function handle(MailConfigService $mailConfig): int
    {
        $days = max(1, (int) Setting::get('subscription_reminder_days', 7));
        $subscriptions = UserSubscription::query()
            ->with('user')
            ->where('status', 'active')
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->whereNull('reminded_at')
            ->where('expires_at', '>', now())
            ->where('expires_at', '<=', now()->addDays($days))
            ->orderBy('expires_at')
            ->get();

        if ($subscriptions->isEmpty()) {
            $this->info('没有需要提醒的订阅');
            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            foreach ($subscriptions as $subscription) {
                $this->line(sprintf(
                    '%s <%s> %s 到期于 %s',
                    $subscription->user?->username ?: $subscription->user_id,
                    $subscription->user?->email ?: '无邮箱',
                    $subscription->plan_name,
                    $subscription->expires_at?->toDateTimeString()
                ));
            }
            return self::SUCCESS;
        }

        $mailConfig->apply();
        $sent = 0;
        foreach ($subscriptions as $subscription) {
            $user = $subscription->user;
            if (! $user || ! $user->email) {
                continue;
            }

            try {
                Mail::raw(
                    "你的 {$subscription->plan_name} 套餐将在 {$subscription->expires_at?->toDateTimeString()} 到期。\n"
                    ."到期后不会自动续费，如需继续使用请前往套餐页面续费。",
                    function ($message) use ($user) {
                        $message->to($user->email)->subject('套餐即将到期提醒');
                    }
                );
                $subscription->forceFill(['reminded_at' => now()])->save();
                $sent++;
            } catch (\Throwable $e) {
                Log::warning('subscription reminder failed', [
                    'subscription_id' => $subscription->id,
                    'user_id' => $subscription->user_id,
                    'error' => $e->getMessage(),
                ]);
                $this->error('发送失败：'.$user->username.' - '.$e->getMessage());
            }
        }

        $this->info("已发送 {$sent} 封到期提醒");
        return self::SUCCESS;
    }
}
