<?php

namespace App\Console\Commands;

use App\Services\SalesOps\LeadAssigner;
use Illuminate\Console\Command;

class ReassignStaleLeads extends Command
{
    protected $signature = 'leads:reassign-stale';
    protected $description = 'Move conversations nobody answered within the assignment rule fallback time to the next person';

    public function handle(LeadAssigner $assigner): int
    {
        $this->info('Reassigned: ' . $assigner->reassignStale());

        return self::SUCCESS;
    }
}
