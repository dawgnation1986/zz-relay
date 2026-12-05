<?php

namespace App\Console\Commands;

use App\Services\TokenGrantService;
use Illuminate\Console\Command;

class ReconcileSubscriptions extends Command
{
    protected $signature = 'subscriptions:reconcile {--user= : 只处理指定用户 ID}';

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

        return self::SUCCESS;
    }
}
