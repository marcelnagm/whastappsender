<?php

namespace App\Console\Commands;

use App\Services\Contacts\Assets;
use Illuminate\Console\Command;

class WarnWarranties extends Command
{
    protected $signature = 'assets:warranty';

    protected $description = 'Create follow-up tasks for warranties ending soon';

    public function handle(Assets $assets): int
    {
        $this->info($assets->warnExpiring() . ' tasks');

        return self::SUCCESS;
    }
}
