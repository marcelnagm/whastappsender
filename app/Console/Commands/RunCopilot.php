<?php

namespace App\Console\Commands;

use App\Services\Copilot\AutoFollowup;
use App\Services\Copilot\ChurnRisk;
use Illuminate\Console\Command;

class RunCopilot extends Command
{
    protected $signature = 'copilot:run {--user= : only this user id} {--no-followup : only refresh churn risk}';
    protected $description = 'Sales copilot: draft/send autonomous follow-ups inside the guard-rails and refresh churn risk';

    public function handle(AutoFollowup $followup, ChurnRisk $churn): int
    {
        $user = $this->option('user') ? (int) $this->option('user') : null;
        $this->info($churn->refreshDue($user, (int) config('copilot.churn_batch')) . ' contact(s) churn risk refreshed.');
        if (!$this->option('no-followup')) {
            $r = $followup->run($user);
            $this->info("Follow-ups: {$r['drafted']} drafted, {$r['sent']} sent, {$r['blocked']} blocked, {$r['skipped']} skipped.");
        }

        return self::SUCCESS;
    }
}
