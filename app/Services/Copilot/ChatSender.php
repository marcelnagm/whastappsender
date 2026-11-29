<?php

namespace App\Services\Copilot;

use App\Jobs\SendChatMessageJob;
use App\Models\Chat;
use App\Models\ChatMessage;
use App\Services\Channels\ReplyWindow;
use App\Services\Chat\ChatMessageRecorder;

/** One door for the copilot features that write to a customer: the same checks and the same queue as sequences. */
class ChatSender
{
    /** Why a message may not go to this chat now, or null. */
    public static function blocked(Chat $chat): ?string
    {
        $chat->loadMissing(['instance', 'contact']);
        if (!$chat->instance) {
            return __('The conversation no longer exists');
        }
        if ($chat->contact && ((int) $chat->contact->ignore_me === 1 || $chat->contact->consent_status === 'revoked')) {
            return __('The customer opted out');
        }
        if (!ReplyWindow::isOpen($chat)) {
            return __('The channel reply window is closed');
        }

        return null;
    }

    /** @return ChatMessage|string the queued message, or the reason it was not sent */
    public function send(Chat $chat, string $body, string $source, ?int $by = null): ChatMessage|string
    {
        if ($why = self::blocked($chat)) {
            return $why;
        }
        $body = app(LinkTracker::class)->rewriteIfEnabled($body, (int) $chat->user_id, ['contact_id' => $chat->contact_id, 'chat_id' => $chat->id]);
        $m = ChatMessage::create(['chat_id' => $chat->id, 'instance_id' => $chat->instance_id, 'user_id' => $chat->user_id, 'from_me' => true, 'sent_by' => $by,
            'source' => $source, 'type' => 'text', 'body' => mb_substr($body, 0, 4096), 'status' => 'pending', 'message_timestamp' => now()]);
        app(ChatMessageRecorder::class)->touchChat($chat, $m, true);
        SendChatMessageJob::dispatch($m->id)->onQueue('default');

        return $m;
    }
}
