<?php

namespace App\Services\Copilot;

use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\ChatSummary;
use App\Models\User;
use App\Services\AI\AiUsageLog;
use App\Services\AI\Llm\LlmClient;
use App\Services\AI\Llm\LlmException;
use App\Services\Forecast\DealForecast;
use App\Services\Insights\InsightGenerator;
use App\Services\Pipeline\LeadDeals;

/**
 * Summary of a conversation, customer sentiment, objections and the best next action with a ready-to-edit reply.
 * The result is cached until a newer message arrives. The next action starts from the deal forecast (transparent rules);
 * the AI agent only phrases it and reads the objections, and nothing is ever sent without a person.
 */
class ChatSummarizer
{
    public const SENTIMENTS = ['positive', 'neutral', 'negative'];

    public function __construct(private LlmClient $llm, private InsightGenerator $agents, private DealForecast $forecast, private LeadDeals $deals)
    {
    }

    /** @return array{summary:?string,sentiment:?string,objections:array,next_action:?string,suggested_reply:?string,generated_at:?string,stale:bool,error:?string} */
    public function forChat(Chat $chat, User $owner, bool $refresh = false): array
    {
        $last = (int) ChatMessage::where('chat_id', $chat->id)->where('deleted', false)->max('id');
        $cached = ChatSummary::where('chat_id', $chat->id)->first();

        if ($cached && !$refresh && (int) $cached->last_message_id === $last) {
            return $this->present($cached, false);
        }
        if (!$refresh) {
            // reading never spends AI: show the old one (marked stale) or only the rule-based action
            return $cached ? $this->present($cached, true) : $this->rules($chat, null);
        }

        $profile = $this->agents->profileFor($owner);
        if (!$profile) {
            return $this->rules($chat, __('Create and turn on an AI agent (with its API key) to get summaries.'));
        }
        $msgs = ChatMessage::where('chat_id', $chat->id)->where('deleted', false)->whereNotNull('body')->where('body', '!=', '')->orderByDesc('id')->limit(40)->get()->reverse();
        if ($msgs->isEmpty()) {
            return $this->rules($chat, __('There are no messages to summarize yet.'));
        }

        $rule = $this->ruleAction($chat);
        $lines = $msgs->map(fn ($m) => ($m->from_me ? 'ATTENDANT' : 'CUSTOMER') . ': ' . mb_substr((string) $m->body, 0, 400))->implode("\n");
        $system = 'You read a customer conversation of a small business and answer ONLY with JSON: {"summary":"max 3 short sentences","sentiment":"positive|neutral|negative",'
            . '"objections":["short objection", "..."],"next_action":"one short imperative sentence","suggested_reply":"a message the attendant could send now, max 3 sentences"}. '
            . 'Write in the language of the conversation (Portuguese if unclear). Use only what the conversation says: invent no prices, discounts, dates or promises. objections may be empty.';
        $user = "Rule-based hint for the next action: {$rule}\n\nConversation:\n{$lines}";

        try {
            $r = $this->llm->chat($profile, $system, [['role' => 'user', 'content' => $user]]);
        } catch (LlmException $e) {
            return $cached ? $this->present($cached, true, __('The AI agent could not answer now.')) : $this->rules($chat, __('The AI agent could not answer now.'));
        }
        AiUsageLog::record($owner->id, 'copilot_summary', $profile, $profile->provider, $profile->model, $r['tokens_in'] ?? null, $r['tokens_out'] ?? null);

        $p = self::parse($r['reply']);
        $row = ChatSummary::updateOrCreate(['chat_id' => $chat->id], [
            'user_id' => $chat->user_id, 'summary' => $p['summary'], 'sentiment' => $p['sentiment'], 'objections' => $p['objections'],
            'next_action' => $p['next_action'] ?: $rule, 'suggested_reply' => $p['suggested_reply'], 'last_message_id' => $last, 'generated_at' => now(),
        ]);

        return $this->present($row, false);
    }

    /** Tolerant JSON reader: models wrap the object in prose or code fences. */
    public static function parse(string $reply): array
    {
        $out = ['summary' => null, 'sentiment' => null, 'objections' => [], 'next_action' => null, 'suggested_reply' => null];
        if (!preg_match('/\{.*\}/s', $reply, $m) || !is_array($j = json_decode($m[0], true))) {
            $out['summary'] = mb_substr(trim($reply), 0, 600) ?: null;

            return $out;
        }
        $str = fn ($v, $max) => is_string($v) && trim($v) !== '' ? mb_substr(trim($v), 0, $max) : null;
        $out['summary'] = $str($j['summary'] ?? null, 600);
        $s = is_string($j['sentiment'] ?? null) ? strtolower(trim($j['sentiment'])) : '';
        $out['sentiment'] = in_array($s, self::SENTIMENTS, true) ? $s : null;
        $out['objections'] = collect(is_array($j['objections'] ?? null) ? $j['objections'] : [])->filter(fn ($o) => is_string($o) && trim($o) !== '')->map(fn ($o) => mb_substr(trim($o), 0, 160))->take(5)->values()->all();
        $out['next_action'] = $str($j['next_action'] ?? null, 300);
        $out['suggested_reply'] = $str($j['suggested_reply'] ?? null, 1000);

        return $out;
    }

    /** The deal forecast's next step (or a generic one) in words. */
    public function ruleAction(Chat $chat): string
    {
        $deal = $this->deals->openDealFor($chat);
        if ($deal) {
            return $this->forecast->scoreMany(collect([$deal]))[$deal->id]['next'] ?? '';
        }
        $in = ChatMessage::where('chat_id', $chat->id)->where('from_me', false)->max('message_timestamp');
        $out = ChatMessage::where('chat_id', $chat->id)->where('from_me', true)->max('message_timestamp');

        return $in && (!$out || $out < $in) ? __('Reply to the customer') : __('Schedule a follow-up');
    }

    private function rules(Chat $chat, ?string $error): array
    {
        return ['summary' => null, 'sentiment' => null, 'objections' => [], 'next_action' => $this->ruleAction($chat), 'suggested_reply' => null, 'generated_at' => null, 'stale' => false, 'error' => $error];
    }

    private function present(ChatSummary $s, bool $stale, ?string $error = null): array
    {
        return ['summary' => $s->summary, 'sentiment' => $s->sentiment, 'objections' => $s->objections ?? [], 'next_action' => $s->next_action, 'suggested_reply' => $s->suggested_reply,
            'generated_at' => optional($s->generated_at)->format('d/m H:i'), 'stale' => $stale, 'error' => $error];
    }
}
