<?php

namespace App\Console\Commands;

use App\Services\Push\WebPush;
use Illuminate\Console\Command;

class WebPushKeys extends Command
{
    protected $signature = 'webpush:keys';
    protected $description = 'Generate the VAPID key for browser push notifications';

    public function handle(): int
    {
        [$private, $public] = WebPush::generateKeys();
        $this->line('Add to .env (keep the private key secret; changing it disconnects every subscribed device):');
        $this->line('WEBPUSH_VAPID_PRIVATE=' . $private);
        $this->line('# public key (derived, informational): ' . $public);

        return self::SUCCESS;
    }
}
