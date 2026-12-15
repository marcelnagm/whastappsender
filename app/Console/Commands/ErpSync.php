<?php

namespace App\Console\Commands;

use App\Models\ErpConnection;
use App\Services\Erp\Erp;
use Illuminate\Console\Command;

class ErpSync extends Command
{
    protected $signature = 'erp:sync';
    protected $description = 'Sync every connected ERP (SAP B1): products, customers and won-deal orders';

    public function handle(Erp $erp): int
    {
        foreach (ErpConnection::all() as $c) {
            try {
                $r = $erp->sync($c);
                $this->info("account {$c->user_id}: " . json_encode($r));
            } catch (\Throwable $e) {
                $this->warn("account {$c->user_id}: " . $e->getMessage());
            }
        }

        return self::SUCCESS;
    }
}
