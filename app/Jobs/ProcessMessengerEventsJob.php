<?php

namespace App\Jobs;

use App\Models\Instance;
use App\Services\Messengers\MessengerInbound;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ProcessMessengerEventsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;
    public int $timeout = 120;

    public function __construct(public int $instanceId, public array $events)
    {
    }

    public function handle(MessengerInbound $inbound): void
    {
        $instance = Instance::find($this->instanceId);
        if ($instance && $instance->isMessenger()) {
            foreach ($this->events as $event) {
                $inbound->handle($instance, $event);
            }
        }
    }
}
