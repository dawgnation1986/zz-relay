<?php

namespace App\Console\Commands;

use App\Models\PointTransaction;
use App\Models\User;
use App\Services\SubscriptionAuditService;
use App\Services\TokenGrantService;
use App\Services\WalletService;
use Illuminate\Console\Command;

class ReconcileSubscriptions extends Command
{
    protected $signature = 'subscriptions:reconcile {--user= : 只处理指定用户 ID} {--audit : 同时输出发放异常}';

    protected $description = '按订阅周期补建缺失的套餐余额发放记录';

    public function handle(TokenGrantService $grants): int
    {
        $userId = $this->option('user');
        $result = $grants->reconcileAll($userId ? (int) $userId : null);

        $this->info(sprintf(
            '已对账 %d 个订阅，补建 %d 条发放记录，合计 %s。',
            $result['subscriptions'],
            $result['created'],
            number_format($result['amount'])
        ));

        if ($this->option('audit')) {
            $audit = app(SubscriptionAuditService::class)->summary();
            $this->info(sprintf('发放异常 %d 条。', $audit['count']));

            foreach ($audit['items'] as $issue) {
                $this->warn(sprintf(
                    '%s · %s · %s',
                    $issue['order_no'],
                    $issue['username'] ?: '用户#'.$issue['user_id'],
                    $issue['message']
                ));
            }

            $wallet = app(WalletService::class);
            $bad = 0;
            User::query()->orderBy('id')->chunkById(200, function ($users) use ($wallet, &$bad) {
                foreach ($users as $user) {
                    $check = $wallet->reconcile($user);
                    if ($check['ok']) {
                        continue;
                    }
                    $bad++;
                    $this->warn(sprintf(
                        '余额流水不平 · %s · 流水 %s / 余额 %s / 差额 %s',
                        $user->username ?: '用户#'.$user->id,
                        number_format($check['ledger']),
                        number_format($check['balance']),
                        number_format($check['difference'])
                    ));
                }
            });
            $this->info(sprintf('余额流水异常 %d 条。', $bad));

            $pointBad = 0;
            User::query()->orderBy('id')->chunkById(200, function ($users) use (&$pointBad) {
                foreach ($users as $user) {
                    $ledger = (int) PointTransaction::query()->where('user_id', $user->id)->sum('amount');
                    if ($ledger === (int) $user->points) {
                        continue;
                    }
                    $pointBad++;
                    $this->warn(sprintf(
                        '额度流水不平 · %s · 流水 %s / 余额 %s / 差额 %s',
                        $user->username ?: '用户#'.$user->id,
                        number_format($ledger),
                        number_format((int) $user->points),
                        number_format((int) $user->points - $ledger)
                    ));
                }
            });
            $this->info(sprintf('额度流水异常 %d 条。', $pointBad));
        }

        return self::SUCCESS;
    }
}
