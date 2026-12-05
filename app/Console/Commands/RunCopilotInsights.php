<?php

namespace App\Console\Commands;

use App\Services\Copilot\Digest;
use App\Services\Copilot\SentimentTrend;
use Illuminate\Console\Command;

class RunCopilotInsights extends Command
{
    protected $signature = 'copilot:insights';
    protected $description = 'Copilot insights: sentiment alerts for active chats and the daily/weekly business summary';

    public function handle(SentimentTrend $sentiment, Digest $digest): int
    {
        $this->info($sentiment->runAll() . ' sentiment alert(s) sent.');
        $this->info($digest->runAll() . ' summary(ies) generated.');

        return self::SUCCESS;
    }
}
