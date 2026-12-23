<?php

namespace App\Services\Copilot;

use App\Models\AiSession;
use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\CopilotAction;
use App\Models\CopilotSetting;
use App\Models\Deal;
use App\Models\User;
use App\Services\AI\AiUsageLog;
use App\Services\AI\Llm\LlmClient;
use App\Services\AI\Llm\LlmException;
use App\Services\Channels\ReplyWindow;
use App\Services\Insights\InsightGenerator;

/**
 * Past customers who went quiet. A candidate has at least one won deal, no message for N days, an open channel and no opt-out or human hand-off,
 * and has not been approached this way in the last 30 days. Listing costs nothing. Drafting asks the AI agent for one short, personal message per
 * customer from the history (masked) and saves it as a PENDING draft, checked against the copilot guard-rails: it goes out only when a person
 * approves it, through the same screen and rules as the follow-up drafts.
 */
class Reengage
{
    public const KIND = 'reengage';

    public function __construct(private LlmClient $llm, private InsightGenerator $agents)
    {
    }

    /** @return array<int,array{chat_id:int,name:?string,days_silent:int,deals_won:int,total_won:float,last_deal:?string}> biggest customers first */
    public function candidates(int $userId, int $days = 60, int $limit = 20): array
    {
        $days = min(max($days, 7), 730);
        $won = Deal::where('user_id', $userId)->where('status', 'won')->whereNotNull('contact_id')->get(['contact_id', 'value', 'title', 'closed_at'])->groupBy('contact_id');
        if ($won->isEmpty()) {
            return [];
        }
        $recent = CopilotAction::where('user_id', $userId)->where('kind', self::KIND)->where('created_at', '>=', now()->subDays(30))->pluck('chat_id')->all();
        $out = [];
        $chats = Chat::with(['contact', 'instance'])->where('user_id', $userId)->whereNull('closed_at')->where('archived', false)->whereIn('contact_id', $won->keys())
            ->where(fn ($q) => $q->whereNull('snoozed_until')->orWhere('snoozed_until', '<', now()))->where('last_message_at', '<', now()->subDays($days))->orderBy('last_message_at')->limit(300)->get();
        foreach ($chats as $chat) {
            $c = $chat->contact;
            if (!$c || !$chat->instance || in_array($chat->id, $recent, true) || (int) $c->ignore_me === 1 || $c->consent_status === 'revoked' || !ReplyWindow::isOpen($chat)
                || AiSession::where('contact_id', $c->id)->where('user_id', $userId)->where('human_handoff', true)->exists()) {
                continue;
            }
            $g = $won[$c->id];
            $out[] = ['chat_id' => $chat->id, 'name' => $chat->displayName(), 'days_silent' => (int) $chat->last_message_at->diffInDays(now(), true), 'deals_won' => $g->count(), 'total_won' => round((float) $g->sum('value'), 2),
                'last_deal' => optional($g->sortByDesc('closed_at')->first())->title];
        }
        usort($out, fn ($a, $b) => $b['total_won'] <=> $a['total_won']);

        return array_slice($out, 0, min(max($limit, 1), 100));
    }

    /**
     * Pending drafts for the candidates. @return array{drafted:int,blocked:int,skipped:int,drafts:array<int,array>}
     */
    public function draft(User $owner, int $days = 60, int $limit = 5, ?int $onlyChat = null): array
    {
        if (!($profile = $this->agents->profileFor($owner))) {
            throw new LlmException(__('Create and turn on an AI agent (with its API key) to draft replies.'));
        }
        $cfg = CopilotSetting::for($owner->id);
        $list = collect($this->candidates($owner->id, $days, 100))->when($onlyChat, fn ($c) => $c->where('chat_id', $onlyChat))->take(min(max($limit, 1), 10))->values();
        $res = ['drafted' => 0, 'blocked' => 0, 'skipped' => 0, 'drafts' => []];
        foreach ($list as $cand) {
            $chat = Chat::find($cand['chat_id']);
            try {
                $body = $this->write($owner, $cfg, $profile, $chat, $cand);
            } catch (\Throwable) {
                $res['skipped']++;
                continue;
            }
            $why = AutoFollowup::violation($body, $cfg);
            $a = CopilotAction::create(['user_id' => $owner->id, 'chat_id' => $chat->id, 'kind' => self::KIND, 'body' => $body, 'status' => $why ? 'blocked' : 'pending', 'reason' => $why]);
            $why ? $res['blocked']++ : $res['drafted']++;
            $res['drafts'][] = ['action_id' => $a->id, 'chat_id' => $chat->id, 'name' => $cand['name'], 'status' => $a->status, 'body' => $body, 'reason' => $why];
        }

        return $res;
    }

    private function write(User $owner, CopilotSetting $cfg, $profile, Chat $chat, array $cand): string
    {
        $msgs = ChatMessage::where('chat_id', $chat->id)->where('deleted', false)->whereNotNull('body')->where('body', '!=', '')->orderByDesc('id')->limit(10)->get()->reverse();
        $lines = $msgs->map(fn ($m) => ($m->from_me ? 'US' : 'CUSTOMER') . ': ' . PiiMasker::mask(mb_substr((string) $m->body, 0, 250))[0])->implode("\n");
        $system = 'You write ONE short, warm WhatsApp message (max 3 sentences) to a past customer who has been silent for a while, to reconnect, in the language of the conversation (Portuguese if unclear). '
            . 'Mention what they bought only if the data below says so, offer to help, and ask one simple question. Invent no prices, discounts, deadlines or promises, do not pressure. Reply with the message text only.'
            . ($cfg->instructions ? "\nOwner's guidance: " . mb_substr($cfg->instructions, 0, 600) : '');
        $user = "Customer: " . ($cand['name'] ?: '') . ". Silent for {$cand['days_silent']} days. Bought: " . ($cand['last_deal'] ?: 'n/a') . ".\nLast messages:\n" . $lines;
        $r = $this->llm->chat($profile, $system, [['role' => 'user', 'content' => $user]]);
        AiUsageLog::record($owner->id, 'copilot_reengage', $profile, $profile->provider, $profile->model, $r['tokens_in'] ?? null, $r['tokens_out'] ?? null);

        return mb_substr(trim((string) $r['reply']), 0, 700);
    }
}
