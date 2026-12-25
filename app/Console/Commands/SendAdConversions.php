<?php

namespace App\Console\Commands;

use App\Models\AdConnection;
use App\Services\Ads\AdLeads;
use Illuminate\Console\Command;

class SendAdConversions extends Command
{
    protected $signature = 'ads:conversions';

    protected $description = 'Report won ad leads back to Meta';

    public function handle(AdLeads $ads): int
    {
        foreach (AdConnection::where('send_conversions', true)->get() as $c) {
            try {
                $this->info("user {$c->user_id}: " . $ads->sendConversions($c));
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return self::SUCCESS;
    }
}
