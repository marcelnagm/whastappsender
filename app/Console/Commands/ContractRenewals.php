<?php

namespace App\Console\Commands;

use App\Services\Accounts\Contracts;
use Illuminate\Console\Command;

class ContractRenewals extends Command
{
    protected $signature = 'contracts:renewals';
    protected $description = 'Warn about contracts ending soon, renew the automatic ones with the adjustment and expire the others';

    public function handle(Contracts $contracts): int
    {
        $r = $contracts->renewals();
        $this->info("Notified {$r['notified']}, renewed {$r['renewed']}, expired {$r['expired']}");

        return self::SUCCESS;
    }
}
