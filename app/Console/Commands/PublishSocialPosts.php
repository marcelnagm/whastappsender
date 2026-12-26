<?php

namespace App\Console\Commands;

use App\Services\Social\SocialPublisher;
use Illuminate\Console\Command;

class PublishSocialPosts extends Command
{
    protected $signature = 'social:publish';

    protected $description = 'Publish the due social posts and refresh their numbers';

    public function handle(SocialPublisher $s): int
    {
        $this->info($s->publishDue() . ' published');
        $s->refreshMetrics();

        return self::SUCCESS;
    }
}
