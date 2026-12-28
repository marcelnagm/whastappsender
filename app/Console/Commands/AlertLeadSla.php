<?php

namespace App\Console\Commands;

use App\Services\SalesOps\LeadSla;
use Illuminate\Console\Command;

class AlertLeadSla extends Command
{
    protected $signature = 'leads:sla';

    protected $description = 'Create tasks for new leads nobody contacted in time';

    public function handle(LeadSla $sla): int
    {
        $this->info($sla->alert() . ' alerts');

        return self::SUCCESS;
    }
}
