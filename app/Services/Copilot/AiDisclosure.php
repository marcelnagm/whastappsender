<?php

namespace App\Services\Copilot;

use App\Models\AiProfile;
use App\Models\PrivacySetting;
use Illuminate\Support\Facades\DB;

/**
 * Called by LlmClient for every request to an AI provider: masks personal identifiers when the account asked for it and keeps a log of
 * what left the system (provider, model, size, how many identifiers were masked; never the content).
 */
class AiDisclosure
{
    /** @param array<int,array{role:string,content:string}> $messages @return array<int,array{role:string,content:string}> */
    public function filter(AiProfile $profile, string $systemPrompt, array $messages): array
    {
        try {
            $mask = $profile->user_id && PrivacySetting::where('user_id', $profile->user_id)->value('mask_pii_for_ai');
            $masked = 0;
            $chars = mb_strlen($systemPrompt);
            foreach ($messages as &$m) {
                if ($mask && is_string($m['content'] ?? null)) {
                    [$m['content'], $n] = PiiMasker::mask($m['content']);
                    $masked += $n;
                }
                $chars += mb_strlen((string) ($m['content'] ?? ''));
            }
            unset($m);
            if ($profile->user_id) {
                DB::table('ai_disclosures')->insert(['user_id' => $profile->user_id, 'provider' => $profile->provider, 'model' => $profile->model, 'chars' => $chars, 'masked' => $masked, 'created_at' => now()]);
            }
        } catch (\Throwable $e) {
            // the log is best effort; masking failures must not break the answer
        }

        return $messages;
    }

    /** An audio file went to the provider: size in bytes is logged in place of characters, nothing else. */
    public function record(AiProfile $profile, int $bytes, ?string $model = null): void
    {
        try {
            if ($profile->user_id) {
                DB::table('ai_disclosures')->insert(['user_id' => $profile->user_id, 'provider' => $profile->provider, 'model' => $model ?? $profile->providerConfig()['transcription_model'] ?? $profile->model, 'chars' => $bytes, 'masked' => 0, 'created_at' => now()]);
            }
        } catch (\Throwable $e) {
        }
    }

    /** @return array{calls:int,chars:int,masked:int,masking_on:bool,by_provider:array<int,array{provider:string,model:?string,calls:int,chars:int,masked:int}>} last N days */
    public function summary(int $userId, int $days = 30): array
    {
        $rows = DB::table('ai_disclosures')->where('user_id', $userId)->where('created_at', '>=', now()->subDays($days))
            ->selectRaw('provider, model, count(*) as calls, coalesce(sum(chars),0) as chars, coalesce(sum(masked),0) as masked')->groupBy('provider', 'model')->get();

        return ['calls' => (int) $rows->sum('calls'), 'chars' => (int) $rows->sum('chars'), 'masked' => (int) $rows->sum('masked'), 'masking_on' => (bool) PrivacySetting::where('user_id', $userId)->value('mask_pii_for_ai'),
            'by_provider' => $rows->map(fn ($r) => ['provider' => (string) $r->provider, 'model' => $r->model, 'calls' => (int) $r->calls, 'chars' => (int) $r->chars, 'masked' => (int) $r->masked])->all()];
    }
}
