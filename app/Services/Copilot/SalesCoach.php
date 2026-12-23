<?php

namespace App\Services\Copilot;

use App\Models\AiProfile;
use App\Models\ChatMessage;
use App\Models\CoachingReport;
use App\Models\Deal;
use App\Models\Task;
use App\Models\User;
use App\Services\AI\AiUsageLog;
use App\Services\AI\Llm\LlmClient;
use App\Services\AI\Llm\LlmException;
use App\Services\Insights\InsightGenerator;
use Illuminate\Support\Facades\DB;

/**
 * Coaching from the conversations: per person, how fast they answer, how often they follow up before a deal is lost, win rate and the
 * most common lost reasons, with rule-based tips. On request the AI agent adds a written coaching note based on a few excerpts of
 * won and lost conversations (identifiers masked). The numbers come from the data; the AI only phrases advice and never scores people.
 */
class SalesCoach
{
    public function __construct(private LlmClient $llm, private InsightGenerator $agents)
    {
    }

    /** @return array{agent_id:int,name:string,won:int,lost:int,win_rate:?float,median_reply_minutes:?int,slow_replies_pct:?float,lost_without_followup:int,top_lost_reasons:array,tips:array<int,string>} */
    public function metrics(User $owner, int $agentId, int $days = 30): array
    {
        $since = now()->subDays($days);
        $deals = Deal::where('user_id', $owner->id)->where('assigned_to', $agentId)->whereIn('status', ['won', 'lost'])->where('closed_at', '>=', $since)->get(['id', 'status', 'chat_id', 'lost_reason', 'value']);
        $won = $deals->where('status', 'won')->count();
        $lost = $deals->where('status', 'lost');

        // answer time: customer message -> next message from this person
        $gaps = [];
        $in = ChatMessage::where('user_id', $owner->id)->where('from_me', false)->where('message_timestamp', '>=', $since)->whereIn('chat_id', DB::table('chats')->where('user_id', $owner->id)->where('assigned_to', $agentId)->select('id'))
            ->orderBy('message_timestamp')->limit(2000)->get(['chat_id', 'message_timestamp']);
        $seen = [];
        foreach ($in as $m) {
            if (isset($seen[$m->chat_id]) && $seen[$m->chat_id] > $m->message_timestamp->copy()->subHours(1)) {
                continue; // a burst of messages counts once
            }
            $seen[$m->chat_id] = $m->message_timestamp;
            $reply = ChatMessage::where('chat_id', $m->chat_id)->where('from_me', true)->where('message_timestamp', '>', $m->message_timestamp)->orderBy('message_timestamp')->value('message_timestamp');
            if ($reply) {
                $gaps[] = max(0, (int) \Illuminate\Support\Carbon::parse($reply)->diffInMinutes($m->message_timestamp, true));
            }
        }
        sort($gaps);
        $median = $gaps ? (int) $gaps[intdiv(count($gaps), 2)] : null;
        $slow = $gaps ? round(count(array_filter($gaps, fn ($g) => $g > 60)) / count($gaps) * 100, 1) : null;

        $noFollow = 0;
        foreach ($lost as $d) {
            $hasTask = Task::where('deal_id', $d->id)->exists();
            $outs = $d->chat_id ? ChatMessage::where('chat_id', $d->chat_id)->where('from_me', true)->count() : 0;
            if (!$hasTask && $outs <= 2) {
                $noFollow++;
            }
        }
        $reasons = $lost->filter(fn ($d) => $d->lost_reason)->groupBy('lost_reason')->map->count()->sortDesc()->take(3)->all();

        $tips = [];
        if ($median !== null && $median > 30) {
            $tips[] = __('Median reply time is :m min: answering within 30 minutes raises the chance of closing.', ['m' => $median]);
        }
        if ($slow !== null && $slow >= 30) {
            $tips[] = __(':p% of the answers took more than an hour.', ['p' => $slow]);
        }
        if ($noFollow >= 2) {
            $tips[] = __(':n lost deals had no follow-up task and almost no messages from you: schedule a follow-up after every proposal.', ['n' => $noFollow]);
        }
        if ($reasons) {
            $tips[] = __('Most common lost reason: :r.', ['r' => array_key_first($reasons)]);
        }
        $total = $won + $lost->count();

        return ['agent_id' => $agentId, 'name' => (string) User::whereKey($agentId)->value('name'), 'won' => $won, 'lost' => $lost->count(), 'win_rate' => $total ? round($won / $total * 100, 1) : null,
            'median_reply_minutes' => $median, 'slow_replies_pct' => $slow, 'lost_without_followup' => $noFollow, 'top_lost_reasons' => $reasons, 'tips' => $tips];
    }

    /** @return array<int,array> one entry per person with closed deals or assigned chats in the period */
    public function team(User $owner, int $days = 30): array
    {
        $ids = Deal::where('user_id', $owner->id)->whereNotNull('assigned_to')->where('closed_at', '>=', now()->subDays($days))->distinct()->pluck('assigned_to')->all();

        return array_map(fn ($id) => $this->metrics($owner, (int) $id, $days), $ids);
    }

    /** Written coaching note for one person. Stored as a report. @throws LlmException */
    public function coach(User $owner, int $agentId, int $days = 30): CoachingReport
    {
        $m = $this->metrics($owner, $agentId, $days);
        $text = null;
        if ($profile = $this->agents->profileFor($owner)) {
            $excerpts = $this->excerpts($owner, $agentId, $days);
            $system = 'You are a sales coach for a small business. From the numbers and the conversation excerpts, write at most 5 short bullet points of concrete advice for this salesperson, in the language of the excerpts (Portuguese if unclear). Praise what works, name one habit to change, quote no personal data, never mention the salesperson\'s name or rank people.';
            $r = $this->llm->chat($profile, $system, [['role' => 'user', 'content' => 'Numbers: ' . json_encode(collect($m)->except(['name', 'agent_id', 'tips'])->all()) . "\n\nExcerpts:\n" . $excerpts]]);
            AiUsageLog::record($owner->id, 'copilot_coach', $profile, $profile->provider, $profile->model, $r['tokens_in'] ?? null, $r['tokens_out'] ?? null);
            $text = trim($r['reply']) ?: null;
        }

        return CoachingReport::create(['user_id' => $owner->id, 'agent_id' => $agentId, 'period_days' => $days, 'metrics' => collect($m)->except('tips')->all(), 'tips' => $m['tips'], 'ai_text' => $text]);
    }

    /** A few lines of up to 3 won and 3 lost conversations, identifiers masked. */
    private function excerpts(User $owner, int $agentId, int $days): string
    {
        $out = [];
        foreach (['won', 'lost'] as $status) {
            $deals = Deal::where('user_id', $owner->id)->where('assigned_to', $agentId)->where('status', $status)->whereNotNull('chat_id')->where('closed_at', '>=', now()->subDays($days))->latest('closed_at')->limit(3)->get(['chat_id']);
            foreach ($deals as $d) {
                $lines = ChatMessage::where('chat_id', $d->chat_id)->whereNotNull('body')->where('body', '!=', '')->orderByDesc('id')->limit(8)->get()->reverse()
                    ->map(fn ($x) => ($x->from_me ? 'SELLER: ' : 'CUSTOMER: ') . PiiMasker::mask(mb_substr((string) $x->body, 0, 200))[0])->implode("\n");
                $out[] = strtoupper($status) . " conversation:\n" . $lines;
            }
        }

        return implode("\n\n", $out) ?: '(no conversations)';
    }
}
