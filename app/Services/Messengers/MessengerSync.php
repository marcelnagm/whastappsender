<?php

namespace App\Services\Messengers;

use App\Models\ChatMessage;
use App\Models\Instance;

/** One polling round of an account: returns how many new messages were stored. */
class MessengerSync
{
    public function __construct(private MessengerInbound $inbound)
    {
    }

    /** @throws MessengerException */
    public function run(Instance $instance): int
    {
        $driver = Messengers::driver($instance->channel);
        if ($driver->inboundMode() !== 'poll') {
            throw new MessengerException(__(':channel delivers messages by webhook; there is nothing to synchronize.', ['channel' => $driver->label()]));
        }

        $new = 0;
        foreach ($driver->poll($instance) as $event) {
            $exists = ChatMessage::where('instance_id', $instance->id)->where('message_id', $event['remote_id'] . ':' . $event['message_id'])->exists();
            if (!$exists && $this->inbound->handle($instance, $event)) {
                $new++;
            }
        }

        return $new;
    }
}
