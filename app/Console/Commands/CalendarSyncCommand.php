<?php

namespace App\Console\Commands;

use App\Models\CalendarConnection;
use App\Services\Calendar\CalendarSync;
use Illuminate\Console\Command;

class CalendarSyncCommand extends Command
{
    protected $signature = 'calendar:sync';
    protected $description = 'Sync every connected Google / Outlook calendar (events out, busy blocks in)';

    public function handle(CalendarSync $s): int
    {
        foreach (CalendarConnection::where('status', '!=', 'disabled')->get() as $c) {
            try {
                $this->info("{$c->user_id}/{$c->provider}: " . json_encode($s->sync($c)));
            } catch (\Throwable $e) {
                $this->warn("{$c->user_id}/{$c->provider}: " . $e->getMessage());
            }
        }

        return self::SUCCESS;
    }
}
