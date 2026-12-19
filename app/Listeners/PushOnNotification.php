<?php

namespace App\Listeners;

use App\Jobs\SendPushJob;
use Illuminate\Notifications\Events\NotificationSent;

/** Every in-app notification also wakes the person's installed app / browser (if they enabled push). */
class PushOnNotification
{
    public function handle(NotificationSent $e): void
    {
        if ($e->channel === 'database' && isset($e->notifiable->id) && \App\Models\PushSubscription::where('user_id', $e->notifiable->id)->exists()) {
            SendPushJob::dispatch((int) $e->notifiable->id);
        }
    }
}
