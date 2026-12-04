<?php

namespace App\Console\Commands;

use App\Models\Channel;
use App\Services\BalanceAlertService;
use App\Services\ChannelHealthService;
use Illuminate\Console\Command;

class CheckChannels extends Command
{
    protected $signature = 'channels:health {--id= : 只检查指定渠道 ID}';

    protected $description = '检查上游渠道连通性、刷新余额，连续失败自动停用';

    public function handle(ChannelHealthService $health, BalanceAlertService $balances): int
    {
        $query = Channel::query()->orderBy('id');
        if ($this->option('id')) {
            $query->whereKey((int) $this->option('id'));
        }

        $channels = $query->get();
        if ($channels->isEmpty()) {
            $this->warn('没有渠道');

            return self::SUCCESS;
        }

        foreach ($channels as $channel) {
            $result = $health->check($channel);
            $this->line(sprintf(
                '[%s] %s #%d %s',
                $result['ok'] ? 'OK' : 'FAIL',
                $channel->name,
                $channel->id,
                $result['message']
            ));
        }

        $alert = $balances->check();
        if ($alert['enabled']) {
            $this->line($alert['message']);
        }

        return self::SUCCESS;
    }
}
