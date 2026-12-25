<?php

namespace App\Console\Commands;

use App\Services\Email\EmailMarketing;
use Illuminate\Console\Command;

class SendEmailCampaigns extends Command
{
    protected $signature = 'email-campaigns:send {--limit=30 : messages per run}';

    protected $description = 'Send the next messages of the running e-mail campaigns';

    public function handle(EmailMarketing $marketing): int
    {
        $this->info($marketing->sendPending((int) $this->option('limit')) . ' processed');

        return self::SUCCESS;
    }
}
