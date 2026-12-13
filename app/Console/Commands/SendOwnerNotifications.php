<?php

namespace App\Console\Commands;

use App\Services\Dashboard\DailySummary;
use App\Services\Dashboard\ProactiveAlerts;
use Illuminate\Console\Command;

class SendOwnerNotifications extends Command
{
    protected $signature = 'owner:notify';

    protected $description = 'Send the daily summaries that are due and the proactive alerts';

    public function handle(DailySummary $d, ProactiveAlerts $a): int
    {
        $r = $d->runDue();
        $n = $a->runAll();
        $this->info("summaries sent {$r['sent']}, failed {$r['failed']}; alerts {$n}");

        return self::SUCCESS;
    }
}
