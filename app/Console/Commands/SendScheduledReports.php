<?php

namespace App\Console\Commands;

use App\Services\Analytics\ReportScheduler;
use Illuminate\Console\Command;

class SendScheduledReports extends Command
{
    protected $signature = 'reports:send-scheduled';

    protected $description = 'E-mail the reports that are due (daily, Mondays, 1st of the month)';

    public function handle(ReportScheduler $s): int
    {
        $r = $s->runDue();
        $this->info("sent {$r['sent']}, failed {$r['failed']}");

        return self::SUCCESS;
    }
}
