<?php

namespace App\Services\Copilot;

use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\CopilotSetting;
use App\Models\KbArticle;
use App\Models\User;
use App\Services\AI\AiUsageLog;
use App\Services\AI\Llm\LlmClient;
use App\Services\AI\Llm\LlmException;
use App\Services\Insights\InsightGenerator;
use Illuminate\Support\Str;

/**
 * A draft answer for the attendant to edit, built from the conversation (last 12 messages, masked) and the knowledge-base articles that match
 * what the customer just wrote. The agent is told to use only that material and to say when it does not know. It is never sent; the draft is
 * checked against the copilot guard-rails (forbidden words, discounts) and the problem, if any, comes back as a warning.
 */
class ReplySuggest
{
    public function __construct(private LlmClient $llm, private InsightGenerator $agents)
    {
    }

    /** Active articles whose title, keywords or body contain words of the text, best first. */
    public function articles(int $userId, string $text, int $limit = 3)
    {
        $words = collect(preg_split('/[^\p{L}\p{N}]+/u', Str::lower(Str::ascii($text))))->filter(fn ($w) => mb_strlen($w) >= 4)->unique()->take(12)->values();
        if ($words->isEmpty()) {
            return collect();
        }

        return KbArticle::where('user_id', $userId)->where('active', true)->get()->map(function ($a) use ($words) {
            $hay = Str::lower(Str::ascii($a->title . ' ' . $a->keywords . ' ' . $a->body));
            $head = Str::lower(Str::ascii($a->title . ' ' . $a->keywords));

            return ['a' => $a, 'score' => $words->sum(fn ($w) => (str_contains($head, $w) ? 2 : 0) + (str_contains($hay, $w) ? 1 : 0))];
        })->filter(fn ($r) => $r['score'] > 0)->sortByDesc('score')->take($limit)->pluck('a')->values();
    }

    /** @return array{draft:string,sources:array<int,array{id:int,title:string}>,warning:?string} */
    public function suggest(Chat $chat, User $owner): array
    {
        $msgs = ChatMessage::where('chat_id', $chat->id)->where('deleted', false)->whereNotNull('body')->where('body', '!=', '')->orderByDesc('id')->limit(12)->get()->reverse();
        $lastIn = $msgs->where('from_me', false)->last();
        if (!$lastIn) {
            throw new LlmException(__('The customer has not written yet.'));
        }
        if (!($profile = $this->agents->profileFor($owner))) {
            throw new LlmException(__('Create and turn on an AI agent (with its API key) to draft replies.'));
        }
        $arts = $this->articles($owner->id, (string) $lastIn->body);
        $kb = $arts->map(fn ($a) => '## ' . $a->title . "\n" . mb_substr((string) $a->body, 0, 700))->implode("\n\n");
        $cfg = CopilotSetting::for($owner->id);
        $system = 'You draft ONE reply to the last customer message, for an attendant to review, in the language of the customer (Portuguese if unclear). Short, friendly and direct (at most 4 sentences). '
            . 'Use ONLY facts from the conversation and the KNOWLEDGE below. If the answer is not there, say you will check and come back, and ask what is needed. Invent no prices, dates, discounts or promises. Answer ONLY with the reply text.'
            . ($cfg->instructions ? "\nOwner's guidance: " . mb_substr($cfg->instructions, 0, 600) : '')
            . ($kb !== '' ? "\n\nKNOWLEDGE:\n" . $kb : '');
        $lines = $msgs->map(fn ($m) => ($m->from_me ? 'US' : 'CUSTOMER') . ': ' . PiiMasker::mask(mb_substr((string) $m->body, 0, 300))[0])->implode("\n");
        $r = $this->llm->chat($profile, $system, [['role' => 'user', 'content' => $lines]]);
        AiUsageLog::record($owner->id, 'copilot_reply', $profile, $profile->provider, $profile->model, $r['tokens_in'] ?? null, $r['tokens_out'] ?? null);
        $draft = mb_substr(trim((string) $r['reply']), 0, 700);
        if ($draft === '') {
            throw new LlmException(__('The AI agent could not draft a reply.'));
        }

        return ['draft' => $draft, 'sources' => $arts->map(fn ($a) => ['id' => $a->id, 'title' => $a->title])->all(), 'warning' => AutoFollowup::violation($draft, $cfg)];
    }
}
