<?php

namespace App\Services\AI;

use App\Models\AiProfile;
use App\Models\AiVisibilityCheck;
use App\Models\AiVisibilitySetting;
use App\Models\User;
use App\Services\AI\Llm\LlmClient;

/**
 * Does the brand show up when people ask an AI? Asks each configured AI provider the account's questions and records whether
 * the brand and the competitors are named. It measures what the models answer through their APIs, without web search.
 */
class AiVisibility
{
    public function __construct(private LlmClient $llm)
    {
    }

    public function update(User $owner, array $input): AiVisibilitySetting
    {
        $d = validator($input, ['brand' => 'required|string|min:2|max:80', 'questions' => 'required|array|min:1|max:10', 'questions.*' => 'required|string|max:300',
            'competitors' => 'nullable|array|max:10', 'competitors.*' => 'string|max:80', 'weekly' => 'sometimes|boolean'])->validate();
        $d['questions'] = array_values($d['questions']);
        $d['competitors'] = array_values($d['competitors'] ?? []);

        return AiVisibilitySetting::updateOrCreate(['user_id' => $owner->id], $d);
    }

    public function requestRun(User $owner): void
    {
        $s = AiVisibilitySetting::where('user_id', $owner->id)->first();
        abort_unless($s, 422, __('Set your brand and questions first.'));
        abort_unless($this->profiles($owner->id), 422, __('Create and turn on an AI agent (with its API key) first.'));
        abort_if($s->last_run_at && $s->last_run_at->gt(now()->subHour()), 422, __('Wait an hour before checking again.'));
        $s->update(['run_requested' => true]);
    }

    /** One usable agent per provider, at most three. */
    private function profiles(int $userId): array
    {
        return AiProfile::where('user_id', $userId)->where('enabled', true)->orderBy('id')->get()->filter(function (AiProfile $p) {
            $cfg = $p->providerConfig();

            return $cfg && (!($cfg['needs_key'] ?? true) || trim((string) $p->api_key) !== '' || (!empty($cfg['key_env']) && !empty($cfg['key'])));
        })->unique('provider')->take(3)->values()->all();
    }

    private static function named(string $answer, string $name): bool
    {
        return (bool) preg_match('/(?<![\p{L}\p{N}])' . preg_quote($name, '/') . '(?![\p{L}\p{N}])/iu', $answer);
    }

    public function run(AiVisibilitySetting $s): int
    {
        // marked first: a failure halfway must not repeat paid calls every hour
        $s->update(['run_requested' => false, 'last_run_at' => now()]);
        $n = 0;
        foreach ($this->profiles($s->user_id) as $profile) {
            foreach ($s->questions as $question) {
                $row = ['user_id' => $s->user_id, 'question' => $question, 'provider' => $profile->provider, 'model' => $profile->model, 'created_at' => now()];
                try {
                    $r = $this->llm->chat($profile, 'Answer the question as you would for any person. Name specific companies or products when relevant.', [['role' => 'user', 'content' => $question]]);
                    AiUsageLog::record($s->user_id, 'ai_visibility', $profile, $profile->provider, $profile->model, $r['tokens_in'] ?? null, $r['tokens_out'] ?? null);
                    $answer = (string) $r['reply'];
                    $row += ['answer' => mb_substr($answer, 0, 4000), 'mentioned' => self::named($answer, $s->brand),
                        'competitors' => array_values(array_filter((array) $s->competitors, fn ($c) => self::named($answer, $c)))];
                } catch (\Throwable $e) {
                    $row += ['error' => mb_substr($e->getMessage(), 0, 300)];
                }
                AiVisibilityCheck::create($row);
                $n++;
            }
        }

        return $n;
    }

    public function runDue(): int
    {
        $n = 0;
        $due = AiVisibilitySetting::where('run_requested', true)->orWhere(fn ($q) => $q->where('weekly', true)
            ->where(fn ($w) => $w->whereNull('last_run_at')->orWhere('last_run_at', '<', now()->subDays(7))))->get();
        foreach ($due as $s) {
            $n += $this->run($s);
        }

        return $n;
    }

    public function report(int $userId): array
    {
        $s = AiVisibilitySetting::where('user_id', $userId)->first();
        $rows = AiVisibilityCheck::where('user_id', $userId)->latest('id')->limit(300)->get();
        $ok = $rows->whereNull('error')->where('created_at', '>=', now()->subDays(30));

        return ['settings' => $s ? $s->only(['brand', 'competitors', 'questions', 'weekly', 'run_requested', 'last_run_at']) : null,
            'mention_rate_30d' => $ok->count() ? round($ok->where('mentioned', true)->count() / $ok->count() * 100, 1) : null,
            'competitor_mentions_30d' => collect($s?->competitors)->mapWithKeys(fn ($c) => [$c => $ok->filter(fn ($r) => in_array($c, (array) $r->competitors, true))->count()])->all(),
            'checks' => $rows->take(60)->map->only(['question', 'provider', 'model', 'mentioned', 'competitors', 'answer', 'error', 'created_at'])->values()->all()];
    }
}
