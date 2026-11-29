<?php

namespace App\Services\Copilot;

use App\Models\AiProfile;
use App\Models\ChatMessage;
use App\Models\User;
use App\Services\AI\AiUsageLog;
use App\Services\AI\Llm\LlmClient;
use App\Services\AI\Llm\LlmException;
use App\Services\Chat\EvolutionChatClient;
use Illuminate\Support\Facades\Storage;

/**
 * Voice notes to text. The transcription (Whisper on Groq or OpenAI, with the account's own key) becomes the body of the audio message, so
 * search, summaries, the AI agent and the retention policy all see it like any other text. The message keeps `transcript_at` to tell it
 * from a caption. On demand from the chat (or API/MCP), or automatically for inbound WhatsApp voice notes when the account turns it on.
 */
class AudioTranscriber
{
    public function __construct(private LlmClient $llm)
    {
    }

    /** The first enabled agent of the account whose provider can transcribe. */
    public function profileFor(User $owner): ?AiProfile
    {
        return AiProfile::where('user_id', $owner->id)->where('enabled', true)->orderBy('id')->get()->first(fn (AiProfile $p) => LlmClient::canTranscribe($p) && $this->hasKey($p));
    }

    private function hasKey(AiProfile $p): bool
    {
        $cfg = $p->providerConfig();

        return trim((string) $p->api_key) !== '' || (!empty($cfg['key_env']) && trim((string) env($cfg['key_env'])) !== '');
    }

    /**
     * @return array{text:string,already:bool}
     *
     * @throws LlmException when it cannot be transcribed (no capable agent, too large, no media, provider error)
     */
    public function transcribe(ChatMessage $message, User $owner, bool $force = false): array
    {
        if ($message->type !== 'audio') {
            throw new LlmException(__('Only voice notes and audio messages can be transcribed.'));
        }
        if ($message->transcript_at && $message->body && !$force) {
            return ['text' => (string) $message->body, 'already' => true];
        }
        if (!($profile = $this->profileFor($owner))) {
            throw new LlmException(__('Turn on an AI agent on Groq or OpenAI (with its API key) to transcribe audio.'));
        }

        $binary = $this->binary($message);
        if (strlen($binary) > (int) config('copilot.transcription.max_mb', 20) * 1048576) {
            throw new LlmException(__('The audio is too large to transcribe.'));
        }

        $text = $this->llm->transcribe($profile, $binary, 'audio.' . $this->extension($message->mimetype));
        AiUsageLog::record($owner->id, 'transcription', $profile, $profile->provider, $profile->model, null, null);
        if ($text === '') {
            throw new LlmException(__('No speech was recognised in this audio.'));
        }
        $message->forceFill(['body' => $text, 'transcript_at' => now()])->save();

        return ['text' => $text, 'already' => false];
    }

    /** The audio file: stored copy, else fetched from the WhatsApp instance and stored. */
    private function binary(ChatMessage $m): string
    {
        if ($m->media_path && Storage::exists($m->media_path)) {
            return (string) Storage::get($m->media_path);
        }
        $m->loadMissing('instance');
        if (!$m->message_id || !$m->instance || !$m->instance->isWhatsapp()) {
            throw new LlmException(__('The audio file is not available.'));
        }
        try {
            $data = app(EvolutionChatClient::class)->mediaBase64($m->instance->instance_name, $m->message_id);
        } catch (\Throwable $e) {
            throw new LlmException(__('The audio file is not available.'));
        }
        $bin = base64_decode((string) preg_replace('/^data:[^;]+;base64,/', '', (string) ($data['base64'] ?? '')), true);
        if ($bin === false || $bin === '') {
            throw new LlmException(__('The audio file is not available.'));
        }
        $mime = (string) ($data['mimetype'] ?? $m->mimetype ?: 'audio/ogg');
        $path = config('chat.media_path', 'chat-media') . '/' . $m->instance_id . '/' . $m->id . '.' . $this->extension($mime);
        Storage::put($path, $bin);
        $m->update(['media_path' => $path, 'mimetype' => $mime]);

        return $bin;
    }

    private function extension(?string $mime): string
    {
        $m = strtolower(explode(';', (string) $mime)[0]);

        return match (true) {
            str_contains($m, 'mpeg'), str_contains($m, 'mp3') => 'mp3',
            str_contains($m, 'mp4'), str_contains($m, 'm4a'), str_contains($m, 'aac') => 'm4a',
            str_contains($m, 'wav') => 'wav',
            str_contains($m, 'webm') => 'webm',
            default => 'ogg',
        };
    }
}
