<?php

namespace App\Services\Messengers;

use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\Contact;
use App\Models\Instance;
use App\Services\Channels\InboundAiBridge;
use App\Services\Chat\ChatMessageRecorder;
use Carbon\Carbon;
use Illuminate\Database\QueryException;

/**
 * One decoded messenger event -> chats / chat_messages, a CRM contact (jid "<prefix>:<remote id>", status = channel key so WhatsApp
 * campaigns skip it) and, when the account has AI replies on, the AI agent of that account. Media arrives as a "[type]" placeholder.
 */
class MessengerInbound
{
    public function __construct(private ChatMessageRecorder $recorder)
    {
    }

    public function handle(Instance $instance, array $event): ?ChatMessage
    {
        if (!$instance->isMessenger() || empty($event['remote_id'])) {
            return null;
        }

        $driver = Messengers::driver($instance->channel);
        $jid = $driver->prefix() . ':' . $event['remote_id'];
        $messageId = $event['remote_id'] . ':' . $event['message_id'];
        $name = !empty($event['name']) ? mb_substr((string) $event['name'], 0, 120) : null;
        $type = ($event['type'] ?? 'text') === 'text' ? 'text' : 'unsupported';
        $body = $type === 'text' ? (string) $event['text'] : '[' . __('attachment not supported') . ']';

        $contact = Contact::where('user_id', $instance->user_id)->where('contact', $jid)->first();
        if (!$contact) {
            $contact = Contact::create(['user_id' => $instance->user_id, 'contact' => $jid, 'name' => $name, 'status' => $driver->contactChannel()]);
        } elseif ($name && !$contact->name) {
            $contact->update(['name' => $name]);
        }

        $chat = Chat::where('instance_id', $instance->id)->where('remote_jid', $jid)->first();
        if (!$chat) {
            try {
                $chat = Chat::create(['user_id' => $instance->user_id, 'instance_id' => $instance->id, 'remote_jid' => $jid, 'phone' => null, 'name' => $name, 'contact_id' => $contact->id]);
            } catch (QueryException $e) {
                $chat = Chat::where('instance_id', $instance->id)->where('remote_jid', $jid)->first() ?? throw $e;
            }
        } elseif (!$chat->contact_id) {
            $chat->update(['contact_id' => $contact->id]);
        }

        try {
            $message = ChatMessage::create([
                'chat_id' => $chat->id, 'instance_id' => $instance->id, 'user_id' => $instance->user_id, 'message_id' => $messageId,
                'from_me' => false, 'type' => $type, 'body' => $body, 'status' => 'received',
                'message_timestamp' => !empty($event['timestamp']) ? Carbon::createFromTimestamp((int) $event['timestamp']) : now(),
            ]);
        } catch (QueryException $e) {
            return ChatMessage::where('instance_id', $instance->id)->where('message_id', $messageId)->first(); // delivered twice
        }

        $this->recorder->touchChat($chat, $message, true);
        InboundAiBridge::run($instance, $contact, $jid, $messageId, trim((string) ($type === 'text' ? $event['text'] : '')), $type);

        return $message;
    }
}
