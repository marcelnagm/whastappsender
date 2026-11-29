<?php

namespace App\Console\Commands;

use App\Services\Copilot\IdentityResolver;
use App\Services\Copilot\PaymentReminders;
use App\Services\Copilot\RetentionRunner;
use Illuminate\Console\Command;

class RunCopilotGrowth extends Command
{
    protected $signature = 'copilot:daily {--dry-run : retention only counts}';
    protected $description = 'Copilot daily jobs: payment reminders, high-confidence identity links and data retention';

    public function handle(PaymentReminders $reminders, IdentityResolver $identity, RetentionRunner $retention): int
    {
        $r = $reminders->run();
        $this->info("Payment reminders: {$r['sent']} sent, {$r['skipped']} skipped.");
        $this->info($identity->autoLink() . ' identity link(s) created.');
        $t = $retention->runAll((bool) $this->option('dry-run'));
        $this->info(($this->option('dry-run') ? '[dry run] ' : '') . "Retention: {$t['messages']} message(s), {$t['contacts']} contact(s).");

        return self::SUCCESS;
    }
}
