<?php

namespace App\Jobs;

use App\Models\Chat;
use App\Models\ChatMessage;
use App\Services\Chat\ChatMessageRecorder;
use App\Services\Chat\EvolutionChatClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;

/**
 * Sends one message written in the chat UI through the Evolution API.
 * Single attempt on purpose: a retry after a timeout could deliver the same message twice.
 * The agent can retry manually from the UI when it fails.
 */
class SendChatMessageJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 150;

    public function __construct(public int $chatMessageId)
    {
    }

    public function handle(EvolutionChatClient $client, ChatMessageRecorder $recorder): void
    {
        $message = ChatMessage::with(['chat', 'instance'])->find($this->chatMessageId);

        if (!$message || !$message->from_me || $message->message_id || !$message->chat || !$message->instance) {
            return;
        }

        $chat = $message->chat;

        // a campaign message that waited in the queue is not sent to someone who opted out meanwhile (a person typing in the chat is not blocked)
        if ($message->source === 'campaign' && ($contact = $chat->contact)
            && ((int) $contact->ignore_me === 1 || $contact->consent_status === 'revoked')) {
            $message->update(['status' => 'error']);

            return;
        }

        if ($message->instance->isMessenger()) {
            $this->sendViaMessenger($message, $chat);

            return;
        }
        if ($message->instance->isTelegram()) {
            $this->sendViaTelegram($message, $chat);

            return;
        }
        if ($message->instance->isInstagram()) {
            $this->sendViaInstagram($message, $chat);

            return;
        }
        if ($message->instance->isFacebook()) {
            $this->sendViaFacebook($message, $chat);

            return;
        }
        if ($message->instance->isTiktok()) {
            $this->sendViaTikTok($message, $chat);

            return;
        }
        if ($message->instance->isEmail()) {
            $this->sendViaEmail($message, $chat);

            return;
        }
        if ($message->instance->isWebchat()) {
            // the visitor's browser reads the conversation: nothing to push, the message is delivered once it is saved
            $this->markSent($message, $chat, 'wc-' . Str::lower(Str::random(20)));

            return;
        }

        $instance = $message->instance->instance_name;
        $number = $chat->sendNumber();
        $quoted = $this->quotedPayload($message, $chat);

        try {
            $response = match ($message->type) {
                'image', 'video', 'document' => $client->sendMedia(
                    $instance,
                    $number,
                    $message->type,
                    $message->mimetype ?: 'application/octet-stream',
                    $this->readBase64($message),
                    $message->file_name ?: 'file',
                    $message->body,
                    $quoted
                ),
                'audio' => $client->sendAudio($instance, $number, $this->readBase64($message), $quoted),
                default => $client->sendText($instance, $number, (string) $message->body, $quoted),
            };

            $this->markSent($message, $chat, EvolutionChatClient::extractMessageId($response));
        } catch (\Throwable $e) {
            Log::error('SendChatMessageJob failed: ' . $e->getMessage(), ['chat_message_id' => $message->id]);

            $message->update(['status' => 'error', 'error' => mb_substr($e->getMessage(), 0, 600)]);
            Chat::where('id', $chat->id)->where('last_message_id', $message->id)->update(['last_message_status' => 'error']);
        }
    }

    /** Same mailbox that received the conversation answers it, inside the same e-mail thread. */
    private function sendViaEmail(ChatMessage $message, Chat $chat): void
    {
        try {
            $instance = $message->instance;
            $to = substr((string) $chat->remote_jid, 3); // "em:<address>"
            $options = \App\Services\Email\EmailThread::options($chat);
            if ($message->media_path) {
                $options['attachments'] = [['data' => $this->readBinary($message), 'name' => $message->file_name ?: 'file', 'mime' => $message->mimetype]];
            }

            $id = \App\Services\Email\EmailClient::for($instance)->send(
                $to,
                \App\Services\Email\EmailThread::subject($chat, (string) ($instance->email_from_name ?: '')),
                (string) $message->body,
                $options
            );
            \App\Services\Email\EmailThread::remember($chat, $id);

            $this->markSent($message, $chat, $id);
        } catch (\Throwable $e) {
            Log::error('SendChatMessageJob (email) failed: ' . $e->getMessage(), ['chat_message_id' => $message->id]);

            $message->update(['status' => 'error', 'error' => mb_substr($e->getMessage(), 0, 600)]);
            Chat::where('id', $chat->id)->where('last_message_id', $message->id)->update(['last_message_status' => 'error']);
        }
    }

    /** Viber / VK / WeChat / MAX / RCS: text only. */
    private function sendViaMessenger(ChatMessage $message, Chat $chat): void
    {
        try {
            $driver = \App\Services\Messengers\Messengers::driver($message->instance->channel);
            if (!\App\Services\Channels\ReplyWindow::isOpen($chat)) {
                throw new \RuntimeException(\App\Services\Channels\ReplyWindow::closedMessage($message->instance->channel));
            }
            $remote = substr((string) $chat->remote_jid, 3); // "vb:<id>"
            if (in_array($message->type, ['image', 'video', 'audio', 'document'], true)) {
                if (!$message->media_path || !Storage::exists($message->media_path)) {
                    throw new \RuntimeException('Attachment file not found.');
                }
                $path = $message->media_path;
                $id = $driver->sendMedia($message->instance, $remote, [
                    'type' => $message->type, 'mime' => $message->mimetype ?: 'application/octet-stream', 'name' => $message->file_name ?: basename($path),
                    'size' => Storage::size($path), 'caption' => (string) $message->body,
                    // same signed, short-lived link Instagram uses: it only serves files the agent sent
                    'url' => \Illuminate\Support\Facades\URL::temporarySignedRoute('instagram.media', now()->addMinutes((int) config('instagram.media_link_minutes', 30)), ['message' => $message->id]),
                    'binary' => fn () => Storage::get($path),
                ]);
            } elseif (!$message->body) {
                throw new \RuntimeException(__('Type a message'));
            } else {
                $id = $driver->send($message->instance, $remote, (string) $message->body);
            }

            $this->markSent($message, $chat, $remote . ':' . $id);
        } catch (\Throwable $e) {
            Log::error('SendChatMessageJob (messenger) failed: ' . $e->getMessage(), ['chat_message_id' => $message->id]);

            $message->update(['status' => 'error', 'error' => mb_substr($e->getMessage(), 0, 600)]);
            Chat::where('id', $chat->id)->where('last_message_id', $message->id)->update(['last_message_status' => 'error']);
        }
    }

    /** Same bot that received the conversation answers it. */
    private function sendViaTelegram(ChatMessage $message, Chat $chat): void
    {
        try {
            $client = \App\Services\Telegram\TelegramClient::for($message->instance);
            $chatId = substr((string) $chat->remote_jid, 3); // "tg:<id>"
            $replyTo = $message->quoted_message_id ? (int) substr(strrchr((string) $message->quoted_message_id, ':') ?: '', 1) : null;

            $id = match ($message->type) {
                'image', 'video', 'audio', 'document' => $client->sendFile(
                    $message->type, $chatId, $this->readBinary($message), $message->file_name ?: 'file',
                    $message->body, $message->mimetype, $replyTo ?: null
                ),
                default => $client->sendMessage($chatId, (string) $message->body, $replyTo ?: null),
            };

            $this->markSent($message, $chat, $chatId . ':' . $id);
        } catch (\Throwable $e) {
            Log::error('SendChatMessageJob (telegram) failed: ' . $e->getMessage(), ['chat_message_id' => $message->id]);

            $message->update(['status' => 'error', 'error' => mb_substr($e->getMessage(), 0, 600)]);
            Chat::where('id', $chat->id)->where('last_message_id', $message->id)->update(['last_message_status' => 'error']);
        }
    }

    /** Same Page that received the conversation answers it, inside Messenger's reply window. */
    private function sendViaFacebook(ChatMessage $message, Chat $chat): void
    {
        try {
            if (!\App\Services\Channels\ReplyWindow::isOpen($chat)) {
                throw new \RuntimeException(\App\Services\Channels\ReplyWindow::closedMessage('facebook'));
            }

            $client = \App\Services\Facebook\FacebookClient::for($message->instance);
            $psid = substr((string) $chat->remote_jid, 3);
            $ids = [];

            if (in_array($message->type, ['image', 'video', 'audio', 'document'], true)) {
                if (!$message->media_path || !Storage::exists($message->media_path)) {
                    throw new \RuntimeException('Attachment file not found.');
                }
                // the signed media route is shared with Instagram: it only serves files the agent sent
                $url = \Illuminate\Support\Facades\URL::temporarySignedRoute(
                    'instagram.media', now()->addMinutes((int) config('instagram.media_link_minutes', 30)), ['message' => $message->id]
                );
                $ids[] = $client->sendAttachment($psid, $message->type, $url);
                if ($message->body && $message->type !== 'audio') {
                    $ids = array_merge($ids, $client->sendText($psid, (string) $message->body));
                }
            } else {
                $ids = $client->sendText($psid, (string) $message->body);
            }

            \App\Services\Facebook\FacebookInbound::rememberSent($ids);
            $this->markSent($message, $chat, \App\Services\Instagram\InstagramInbound::msgId($ids[0] ?? ''));
        } catch (\Throwable $e) {
            Log::error('SendChatMessageJob (facebook) failed: ' . $e->getMessage(), ['chat_message_id' => $message->id]);

            $message->update(['status' => 'error', 'error' => mb_substr($e->getMessage(), 0, 600)]);
            Chat::where('id', $chat->id)->where('last_message_id', $message->id)->update(['last_message_status' => 'error']);
        }
    }

    /** Same account that received the conversation answers it, inside Instagram's reply window. */
    private function sendViaInstagram(ChatMessage $message, Chat $chat): void
    {
        try {
            if (!\App\Services\Instagram\InstagramWindow::isOpen($chat)) {
                throw new \RuntimeException(\App\Services\Instagram\InstagramWindow::closedMessage());
            }

            $client = \App\Services\Instagram\InstagramClient::for($message->instance);
            $igsid = substr((string) $chat->remote_jid, 3);
            $ids = [];

            if (in_array($message->type, ['image', 'video', 'audio', 'document'], true)) {
                if (!$message->media_path || !Storage::exists($message->media_path)) {
                    throw new \RuntimeException('Attachment file not found.');
                }
                $url = \Illuminate\Support\Facades\URL::temporarySignedRoute(
                    'instagram.media', now()->addMinutes((int) config('instagram.media_link_minutes', 30)), ['message' => $message->id]
                );
                $ids[] = $client->sendAttachment($igsid, $message->type, $url);
                if ($message->body && $message->type !== 'audio') {
                    $ids = array_merge($ids, $client->sendText($igsid, (string) $message->body));
                }
            } else {
                $ids = $client->sendText($igsid, (string) $message->body);
            }

            \App\Services\Instagram\InstagramInbound::rememberSent($ids);
            $this->markSent($message, $chat, \App\Services\Instagram\InstagramInbound::msgId($ids[0] ?? ''));
        } catch (\Throwable $e) {
            Log::error('SendChatMessageJob (instagram) failed: ' . $e->getMessage(), ['chat_message_id' => $message->id]);

            $message->update(['status' => 'error', 'error' => mb_substr($e->getMessage(), 0, 600)]);
            Chat::where('id', $chat->id)->where('last_message_id', $message->id)->update(['last_message_status' => 'error']);
        }
    }

    /** Same TikTok account that received the conversation answers it: text or one image, inside the reply window. */
    private function sendViaTikTok(ChatMessage $message, Chat $chat): void
    {
        try {
            if (!\App\Services\Channels\ReplyWindow::isOpen($chat)) {
                throw new \RuntimeException(\App\Services\Channels\ReplyWindow::closedMessage('tiktok'));
            }

            $client = \App\Services\TikTok\TikTokClient::for($message->instance);
            $conversation = substr((string) $chat->remote_jid, 3);
            $ids = [];

            if ($message->type === 'image') {
                $ids[] = $client->sendImage($conversation, $this->readBinary($message), $message->file_name ?: 'image');
                if ($message->body) {
                    $ids = array_merge($ids, $client->sendText($conversation, (string) $message->body));
                }
            } elseif ($message->type === 'text') {
                $ids = $client->sendText($conversation, (string) $message->body);
            } else {
                throw new \RuntimeException(__('TikTok only accepts text and one image per message.'));
            }

            \App\Services\TikTok\TikTokInbound::rememberSent($ids);
            $this->markSent($message, $chat, \App\Services\Instagram\InstagramInbound::msgId($ids[0] ?? ''));
        } catch (\Throwable $e) {
            Log::error('SendChatMessageJob (tiktok) failed: ' . $e->getMessage(), ['chat_message_id' => $message->id]);

            $message->update(['status' => 'error', 'error' => mb_substr($e->getMessage(), 0, 600)]);
            Chat::where('id', $chat->id)->where('last_message_id', $message->id)->update(['last_message_status' => 'error']);
        }
    }

    private function readBinary(ChatMessage $message): string
    {
        if (!$message->media_path || !Storage::exists($message->media_path)) {
            throw new \RuntimeException('Attachment file not found.');
        }

        return Storage::get($message->media_path);
    }

    private function markSent(ChatMessage $message, Chat $chat, ?string $waId): void
    {
        try {
            $message->update(['status' => 'sent', 'error' => null, 'message_id' => $waId]);
        } catch (QueryException $e) {
            // The webhook was faster and already created this message: keep that row, drop ours.
            $existing = ChatMessage::where('instance_id', $message->instance_id)->where('message_id', $waId)->first();
            if ($existing) {
                $existing->update(['client_id' => $message->client_id]);
                Chat::where('id', $chat->id)->where('last_message_id', $message->id)->update(['last_message_id' => $existing->id]);
                $message->delete();

                return;
            }
            throw $e;
        }

        Chat::where('id', $chat->id)->where('last_message_id', $message->id)->update(['last_message_status' => 'sent']);
    }

    private function readBase64(ChatMessage $message): string
    {
        if (!$message->media_path || !Storage::exists($message->media_path)) {
            throw new \RuntimeException('Attachment file not found.');
        }

        return base64_encode(Storage::get($message->media_path));
    }

    private function quotedPayload(ChatMessage $message, Chat $chat): ?array
    {
        if (!$message->quoted_message_id) {
            return null;
        }

        $original = ChatMessage::where('instance_id', $message->instance_id)
            ->where('message_id', $message->quoted_message_id)
            ->first();

        return [
            'key' => [
                'id' => $message->quoted_message_id,
                'remoteJid' => $chat->remote_jid,
                'fromMe' => (bool) optional($original)->from_me,
            ],
            'message' => ['conversation' => (string) ($message->quoted_preview ?? '')],
        ];
    }
}
