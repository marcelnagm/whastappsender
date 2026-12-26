<?php

namespace App\Console\Commands;

use App\Services\AI\AiVisibility;
use Illuminate\Console\Command;

class RunAiVisibility extends Command
{
    protected $signature = 'ai-visibility:run';

    protected $description = 'Run the requested and weekly AI visibility checks';

    public function handle(AiVisibility $s): int
    {
        $this->info($s->runDue() . ' checks');

        return self::SUCCESS;
    }
}
