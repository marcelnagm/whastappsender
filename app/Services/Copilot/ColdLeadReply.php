<?php

namespace App\Services\Copilot;

use App\Models\Chat;
use App\Models\CopilotAction;
use App\Models\CopilotSetting;
use App\Models\User;
use App\Services\AI\Llm\LlmException;
use App\Services\Analytics\ColdLeads;

/**
 * One click from the list of leads nobody answered: the AI drafts the reply to the customer's last message (from the conversation and the
 * knowledge base, guard-rails applied) and it waits as a pending draft. Nothing is sent until a person approves it (approve_copilot_draft).
 */
class ColdLeadReply
{
    public const KIND = 'cold_reply';
    public const MAX = 10;

    public function __construct(private ReplySuggest $suggest)
    {
    }

    /** @return array{drafted:int,blocked:int,skipped:int,existing:int,drafts:array<int,array<string,mixed>>} */
    public function draft(User $owner, ?int $chatId = null, int $limit = 5): array
    {
        $limit = min(max($limit, 1), self::MAX);
        $leads = collect(app(ColdLeads::class)->report($owner->id, 30, 24, 100)['leads']);
        if ($chatId !== null) {
            $leads = $leads->where('chat_id', $chatId);
            if ($leads->isEmpty()) {
                throw new LlmException(__('This conversation is not waiting for an answer.'));
            }
        }
        $cfg = CopilotSetting::for($owner->id);
        $res = ['drafted' => 0, 'blocked' => 0, 'skipped' => 0, 'existing' => 0, 'drafts' => []];
        foreach ($leads->take($limit) as $lead) {
            $open = CopilotAction::where('user_id', $owner->id)->where('chat_id', $lead['chat_id'])->where('kind', self::KIND)->where('status', 'pending')->first();
            if ($open) { // one open draft per conversation
                $res['existing']++;
                $res['drafts'][] = $this->row($open, $lead['name'], 'existing');
                continue;
            }
            $chat = Chat::where('user_id', $owner->id)->find($lead['chat_id']);
            try {
                $s = $this->suggest->suggest($chat, $owner);
            } catch (LlmException $e) {
                if (!$res['drafted'] && !$res['blocked'] && count($res['drafts']) === 0 && $leads->count() === 1) {
                    throw $e; // a single, explicit request tells why
                }
                $res['skipped']++;
                continue;
            }
            $why = AutoFollowup::violation($s['draft'], $cfg) ?: ($s['warning'] ?? null);
            $blocked = AutoFollowup::violation($s['draft'], $cfg) !== null;
            $a = CopilotAction::create(['user_id' => $owner->id, 'chat_id' => $chat->id, 'kind' => self::KIND, 'body' => $s['draft'], 'status' => $blocked ? 'blocked' : 'pending', 'reason' => $why]);
            $blocked ? $res['blocked']++ : $res['drafted']++;
            $res['drafts'][] = $this->row($a, $lead['name'], $a->status);
        }

        return $res;
    }

    private function row(CopilotAction $a, ?string $name, string $state): array
    {
        return ['action_id' => $a->id, 'chat_id' => $a->chat_id, 'name' => $name, 'status' => $state, 'body' => $a->body, 'reason' => $a->reason];
    }
}
