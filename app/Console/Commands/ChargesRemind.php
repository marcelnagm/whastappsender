<?php

namespace App\Console\Commands;

use App\Services\Receivables\Receivables;
use Illuminate\Console\Command;

class ChargesRemind extends Command
{
    protected $signature = 'charges:remind';
    protected $description = 'Remind customers of Pix / boleto charges (offsets of the payment reminder setting)';

    public function handle(Receivables $s): int
    {
        $this->info('reminders sent: ' . $s->remind());

        return self::SUCCESS;
    }
}
