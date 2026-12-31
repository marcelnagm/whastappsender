<?php

namespace App\Services\Voice;

use App\Jobs\SendChatMessageJob;
use App\Models\CallNote;
use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\User;
use App\Services\AI\AiUsageLog;
use App\Services\AI\Llm\LlmClient;
use App\Services\AI\Llm\LlmException;
use App\Services\Chat\ChatMessageRecorder;
use App\Services\Copilot\AudioTranscriber;
use App\Services\Copilot\CallSummarizer;
use App\Services\Copilot\ChatSender;
use Illuminate\Support\Facades\Storage;

/**
 * Voice on top of the existing transcription: (1) summary + follow-up tasks from a customer's voice note, (2) a voice reply
 * (text to speech) sent to the customer as a WhatsApp voice note. Uses the account's own AI agent (Groq or OpenAI).
 */
class VoiceAssistant
{
    public function __construct(private LlmClient $llm, private AudioTranscriber $audio, private CallSummarizer $calls)
    {
    }

    /** First enabled agent of the account whose provider can speak. */
    public function speechProfile(User $owner): ?\App\Models\AiProfile
    {
        return \App\Models\AiProfile::where('user_id', $owner->id)->where('enabled', true)->orderBy('id')->get()
            ->first(fn ($p) => LlmClient::canSpeak($p) && $this->audio->hasKey($p));
    }

    /**
     * Notes (summary, decisions, tasks) of an inbound voice note. Transcribes it first when needed.
     *
     * @throws LlmException
     */
    public function summarize(ChatMessage $message, User $owner, bool $createTasks = true): CallNote
    {
        $text = $this->audio->transcribe($message, $owner)['text'];
        $note = $this->calls->summarize($owner, $text, null, '', ['chat_id' => $message->chat_id, 'create_tasks' => $createTasks,
            'title' => __('Voice note of :d', ['d' => ($message->message_timestamp ?? now())->format('d/m H:i')])]);
        $note->update(['source' => 'audio']);

        return $note->fresh();
    }

    /**
     * Speaks the text to the customer as a voice note (WhatsApp only), through the same queue and checks as any message.
     *
     * @throws LlmException
     */
    public function reply(Chat $chat, string $text, User $owner, ?int $by = null): ChatMessage
    {
        $text = trim($text);
        if ($text === '') {
            throw new LlmException(__('Write the text to be spoken.'));
        }
        if (mb_strlen($text) > (int) config('copilot.voice.max_chars', 1000)) {
            throw new LlmException(__('The text is too long for a voice note.'));
        }
        $chat->loadMissing('instance');
        if (!$chat->instance || !$chat->instance->isWhatsapp()) {
            throw new LlmException(__('Voice replies are available on WhatsApp conversations only.'));
        }
        if ($why = ChatSender::blocked($chat)) {
            throw new LlmException($why);
        }
        if (!($profile = $this->speechProfile($owner))) {
            if (\App\Models\AiProfile::where('user_id', $owner->id)->where('enabled', true)->get()->contains(fn ($p) => LlmClient::speechTurnedOff($p))) {
                throw new LlmException(LlmClient::speechOffMessage());
            }
            throw new LlmException(__('Turn on an AI agent on Groq or OpenAI (with its API key) to speak.'));
        }

        [$binary, $ext] = $this->llm->speak($profile, $text);
        AiUsageLog::record($owner->id, 'speech', $profile, $profile->provider, $profile->model, null, null);

        $m = ChatMessage::create(['chat_id' => $chat->id, 'instance_id' => $chat->instance_id, 'user_id' => $chat->user_id, 'from_me' => true, 'sent_by' => $by,
            'source' => 'voice', 'type' => 'audio', 'body' => $text, 'transcript_at' => now(), 'mimetype' => $ext === 'wav' ? 'audio/wav' : 'audio/mpeg',
            'file_name' => 'voice.' . $ext, 'status' => 'pending', 'message_timestamp' => now()]);
        $path = config('chat.media_path', 'chat-media') . '/' . $chat->instance_id . '/' . $m->id . '.' . $ext;
        Storage::put($path, $binary);
        $m->update(['media_path' => $path]);
        app(ChatMessageRecorder::class)->touchChat($chat, $m, true);
        SendChatMessageJob::dispatch($m->id)->onQueue('default');

        return $m;
    }
}
