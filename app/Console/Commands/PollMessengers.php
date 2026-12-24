<?php

namespace App\Console\Commands;

use App\Models\Instance;
use App\Services\Messengers\MessengerSync;
use App\Services\Messengers\Messengers;
use Illuminate\Console\Command;

class PollMessengers extends Command
{
    protected $signature = 'messengers:poll';

    protected $description = 'Read new messages of the channels without webhooks (Allegro, Trendyol)';

    public function handle(MessengerSync $sync): int
    {
        $keys = array_keys(array_filter(Messengers::all(), fn ($d) => $d->inboundMode() === 'poll'));
        Instance::whereIn('channel', $keys)->each(function (Instance $instance) use ($sync) {
            try {
                $sync->run($instance);
            } catch (\Throwable $e) {
                $this->warn("#{$instance->id}: {$e->getMessage()}");
            }
        });

        return self::SUCCESS;
    }
}
