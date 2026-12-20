<?php

namespace App\Jobs;

use App\Models\ChatMessage;
use App\Models\User;
use App\Services\Copilot\AudioTranscriber;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/** Transcribes an inbound voice note in the background (account option "auto_transcribe"). A failure is logged, never retried in a loop. */
class TranscribeAudioJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public int $messageId)
    {
    }

    public function handle(AudioTranscriber $svc): void
    {
        $m = ChatMessage::find($this->messageId);
        $owner = $m ? User::find($m->user_id) : null;
        if (!$m || !$owner || $m->from_me) {
            return;
        }
        try {
            $r = $svc->transcribe($m, $owner);
            $min = (int) config('copilot.voice.summary_min_chars', 300);
            if (mb_strlen($r['text']) >= $min && \App\Models\CopilotSetting::where('user_id', $m->user_id)->where('voice_summary', true)->exists()
                && \Illuminate\Support\Facades\Cache::add('voice-summary:' . $m->id, 1, 86400)) {
                app(\App\Services\Voice\VoiceAssistant::class)->summarize($m, $owner);
            }
        } catch (\Throwable $e) {
            Log::info('Audio transcription skipped: ' . $e->getMessage());
        }
    }
}
