<?php

namespace App\Console\Commands;

use App\Services\Web\WebTracking;
use Illuminate\Console\Command;

class PruneWebTracking extends Command
{
    protected $signature = 'web:prune';

    protected $description = 'Delete website page history older than 90 days';

    public function handle(WebTracking $s): int
    {
        $this->info($s->prune() . ' views removed');

        return self::SUCCESS;
    }
}
