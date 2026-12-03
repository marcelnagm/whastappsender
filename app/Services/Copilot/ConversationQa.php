<?php

namespace App\Services\Copilot;

use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\ChatQa;
use App\Models\User;
use App\Services\AI\AiUsageLog;
use App\Services\AI\Llm\LlmClient;
use App\Services\AI\Llm\LlmException;
use App\Services\Insights\InsightGenerator;
use Illuminate\Support\Facades\DB;

/**
 * Quality of a conversation as the AI agent sees it: courtesy, clarity and resolution from 1 to 5 plus the problems it found. It judges the
 * attendant's side (a person or the AI) and reads at most the last 40 messages with personal identifiers masked. The score is a guide
 * for coaching, not a verdict on a person: it is cached until a newer message arrives and it never reaches the customer.
 */
class ConversationQa
{
    public function __construct(private LlmClient $llm, private InsightGenerator $agents)
    {
    }

    /** @return array{chat_id:int,score:float,courtesy:int,clarity:int,resolution:int,summary:?string,issues:array,cached:bool,scored_at:?string} */
    public function score(Chat $chat, User $owner, bool $refresh = false): array
    {
        $last = (int) ChatMessage::where('chat_id', $chat->id)->where('deleted', false)->max('id');
        $row = ChatQa::where('chat_id', $chat->id)->first();
        if ($row && !$refresh && (int) $row->last_message_id === $last) {
            return $this->present($row, true);
        }

        $msgs = ChatMessage::where('chat_id', $chat->id)->where('deleted', false)->whereNotNull('body')->where('body', '!=', '')->orderByDesc('id')->limit(40)->get()->reverse();
        $min = (int) config('copilot.qa.min_messages', 4);
        if ($msgs->count() < $min || !$msgs->contains('from_me', true) || !$msgs->contains('from_me', false)) {
            throw new LlmException(__('The conversation needs at least :n messages from both sides to be scored.', ['n' => $min]));
        }
        if (!($profile = $this->agents->profileFor($owner))) {
            throw new LlmException(__('Create and turn on an AI agent (with its API key) to score conversations.'));
        }

        $lines = $msgs->map(fn ($m) => ($m->from_me ? (in_array($m->source, ['ai', 'auto'], true) ? 'AI ASSISTANT' : 'ATTENDANT') : 'CUSTOMER') . ': ' . PiiMasker::mask(mb_substr((string) $m->body, 0, 400))[0])->implode("\n");
        $system = 'You audit the service quality of a business conversation. Judge ONLY the ATTENDANT / AI ASSISTANT side. Answer ONLY with JSON: '
            . '{"courtesy":1-5,"clarity":1-5,"resolution":1-5,"summary":"one short sentence","issues":["short problem", "..."]}. '
            . 'courtesy = politeness and empathy; clarity = clear, correct and complete answers; resolution = whether the customer need was solved or moved forward. '
            . 'Use only what the conversation shows, never invent facts. issues may be empty. Write summary and issues in the language of the conversation (Portuguese if unclear).';
        $r = $this->llm->chat($profile, $system, [['role' => 'user', 'content' => $lines]]);
        AiUsageLog::record($owner->id, 'copilot_qa', $profile, $profile->provider, $profile->model, $r['tokens_in'] ?? null, $r['tokens_out'] ?? null);

        $p = self::parse((string) $r['reply']);
        if (!$p) {
            throw new LlmException(__('The AI agent could not score this conversation.'));
        }
        $row = ChatQa::updateOrCreate(['chat_id' => $chat->id], $p + ['user_id' => $chat->user_id, 'agent_id' => $chat->assigned_to, 'last_message_id' => $last]);

        return $this->present($row, false);
    }

    /** @return ?array{courtesy:int,clarity:int,resolution:int,score:float,summary:?string,issues:array} null when the reply has no valid grades */
    public static function parse(string $reply): ?array
    {
        if (!preg_match('/\{.*\}/s', $reply, $m) || !is_array($j = json_decode($m[0], true))) {
            return null;
        }
        $g = [];
        foreach (['courtesy', 'clarity', 'resolution'] as $k) {
            $v = $j[$k] ?? null;
            if (!is_numeric($v)) {
                return null;
            }
            $g[$k] = (int) min(5, max(1, round((float) $v)));
        }
        $issues = collect(is_array($j['issues'] ?? null) ? $j['issues'] : [])->filter(fn ($i) => is_string($i) && trim($i) !== '')->map(fn ($i) => mb_substr(trim($i), 0, 200))->take(5)->values()->all();
        $summary = is_string($j['summary'] ?? null) && trim($j['summary']) !== '' ? mb_substr(trim($j['summary']), 0, 300) : null;

        return $g + ['score' => round(array_sum($g) / 3, 1), 'summary' => $summary, 'issues' => $issues];
    }

    /** Average per attendant over the period and the conversations that scored worst. Reading never spends AI. */
    public function report(int $userId, int $days = 30): array
    {
        $rows = ChatQa::where('user_id', $userId)->where('updated_at', '>=', now()->subDays($days))->get();
        $names = DB::table('users')->whereIn('id', $rows->pluck('agent_id')->filter()->unique())->pluck('name', 'id');
        $by = $rows->groupBy(fn ($r) => (string) ($r->agent_id ?? 0))->map(fn ($g, $id) => [
            'agent_id' => (int) $id ?: null, 'name' => (int) $id ? ($names[(int) $id] ?? '#' . $id) : __('Unassigned'), 'conversations' => $g->count(),
            'score' => round($g->avg('score'), 1), 'courtesy' => round($g->avg('courtesy'), 1), 'clarity' => round($g->avg('clarity'), 1), 'resolution' => round($g->avg('resolution'), 1),
        ])->sortBy('score')->values()->all();
        $worst = $rows->sortBy('score')->take(5)->map(fn ($r) => ['chat_id' => $r->chat_id, 'score' => $r->score, 'summary' => $r->summary, 'issues' => $r->issues ?? []])->values()->all();

        return ['days' => $days, 'conversations' => $rows->count(), 'average' => $rows->count() ? round($rows->avg('score'), 1) : null, 'by_agent' => $by, 'worst' => $worst];
    }

    private function present(ChatQa $r, bool $cached): array
    {
        return ['chat_id' => (int) $r->chat_id, 'score' => (float) $r->score, 'courtesy' => (int) $r->courtesy, 'clarity' => (int) $r->clarity, 'resolution' => (int) $r->resolution,
            'summary' => $r->summary, 'issues' => $r->issues ?? [], 'cached' => $cached, 'scored_at' => optional($r->updated_at)->toIso8601String()];
    }
}
