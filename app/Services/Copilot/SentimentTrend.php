<?php

namespace App\Services\Copilot;

use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\ChatSentiment;
use App\Models\CopilotSetting;
use App\Models\User;
use App\Notifications\AutomationNotice;
use App\Services\AI\AiUsageLog;
use App\Services\AI\Llm\LlmClient;
use App\Services\AI\Llm\LlmException;
use App\Services\Insights\InsightGenerator;

/**
 * How the customer feels, from -2 (very negative) to +2 (very positive), read from their own recent messages (masked, last 15). Each reading
 * keeps the previous one, so the trend (better / worse) is known. With "sentiment alerts" on, the daily run reads the chats that had a new
 * customer message and warns the owner when one turned negative or got clearly worse. Cached until a newer message arrives.
 */
class SentimentTrend
{
    public const LABELS = [-2 => 'very_negative', -1 => 'negative', 0 => 'neutral', 1 => 'positive', 2 => 'very_positive'];

    public function __construct(private LlmClient $llm, private InsightGenerator $agents)
    {
    }

    /** @return array{chat_id:int,score:int,label:string,previous_score:?int,trend:string,summary:?string,cached:bool} */
    public function read(Chat $chat, User $owner, bool $refresh = false): array
    {
        $last = (int) ChatMessage::where('chat_id', $chat->id)->where('deleted', false)->max('id');
        $row = ChatSentiment::where('chat_id', $chat->id)->first();
        if ($row && !$refresh && (int) $row->last_message_id === $last) {
            return $this->present($row, true);
        }
        $msgs = ChatMessage::where('chat_id', $chat->id)->where('deleted', false)->where('from_me', false)->whereNotNull('body')->where('body', '!=', '')->orderByDesc('id')->limit(15)->get()->reverse();
        if ($msgs->count() < 2) {
            throw new LlmException(__('The customer needs to have written at least 2 messages to read the sentiment.'));
        }
        if (!($profile = $this->agents->profileFor($owner))) {
            throw new LlmException(__('Create and turn on an AI agent (with its API key) to read the sentiment.'));
        }
        $system = 'You read how a customer feels from their own messages, oldest first. Answer ONLY with JSON: {"score":-2..2,"summary":"one short sentence why"}. '
            . '-2 = very negative (angry, threatening), -1 = negative (frustrated, disappointed), 0 = neutral, 1 = positive, 2 = very positive (delighted). '
            . 'Weigh the most recent messages more. Use only what the messages show. Write the summary in the language of the messages (Portuguese if unclear).';
        $r = $this->llm->chat($profile, $system, [['role' => 'user', 'content' => $msgs->map(fn ($m) => 'CUSTOMER: ' . PiiMasker::mask(mb_substr((string) $m->body, 0, 300))[0])->implode("\n")]]);
        AiUsageLog::record($owner->id, 'copilot_sentiment', $profile, $profile->provider, $profile->model, $r['tokens_in'] ?? null, $r['tokens_out'] ?? null);
        $p = self::parse((string) $r['reply']);
        if (!$p) {
            throw new LlmException(__('The AI agent could not read the sentiment.'));
        }
        $prev = $row?->score;
        $row = ChatSentiment::updateOrCreate(['chat_id' => $chat->id], ['user_id' => $chat->user_id, 'score' => $p['score'], 'previous_score' => $prev, 'trend' => self::trend($prev, $p['score']),
            'summary' => $p['summary'], 'last_message_id' => $last]);

        return $this->present($row, false);
    }

    /** @return ?array{score:int,summary:?string} */
    public static function parse(string $reply): ?array
    {
        if (!preg_match('/\{.*\}/s', $reply, $m) || !is_array($j = json_decode($m[0], true)) || !isset($j['score']) || !is_numeric($j['score'])) {
            return null;
        }

        return ['score' => (int) min(2, max(-2, round((float) $j['score']))), 'summary' => is_string($j['summary'] ?? null) && trim($j['summary']) !== '' ? mb_substr(trim($j['summary']), 0, 300) : null];
    }

    public static function trend(?int $previous, int $now): string
    {
        return $previous === null || $now === $previous ? 'flat' : ($now > $previous ? 'up' : 'down');
    }

    /** Customers whose mood is negative or getting worse, the worst first. Reading never spends AI. */
    public function report(int $userId, int $days = 30): array
    {
        $rows = ChatSentiment::where('user_id', $userId)->where('updated_at', '>=', now()->subDays($days))->get();
        $chats = Chat::whereIn('id', $rows->pluck('chat_id'))->get()->keyBy('id');
        $item = fn ($r) => ['chat_id' => (int) $r->chat_id, 'name' => $chats[$r->chat_id]?->displayName(), 'score' => (int) $r->score, 'label' => self::LABELS[$r->score], 'previous_score' => $r->previous_score, 'trend' => $r->trend, 'summary' => $r->summary];

        return ['days' => $days, 'read' => $rows->count(), 'average' => $rows->count() ? round($rows->avg('score'), 2) : null,
            'negative' => $rows->where('score', '<', 0)->sortBy('score')->take(20)->map($item)->values()->all(),
            'worsening' => $rows->where('trend', 'down')->sortBy('score')->take(20)->map($item)->values()->all(),
            'improving' => $rows->where('trend', 'up')->sortByDesc('score')->take(10)->map($item)->values()->all()];
    }

    /** Daily run: chats with a new customer message, for the accounts that turned alerts on. @return int alerts sent */
    public function runAll(int $perAccount = 30): int
    {
        $sent = 0;
        foreach (CopilotSetting::where('sentiment_alerts', true)->get() as $cfg) {
            $owner = User::find($cfg->user_id);
            if (!$owner) {
                continue;
            }
            $ids = ChatMessage::where('user_id', $owner->id)->where('from_me', false)->where('created_at', '>=', now()->subDay())->distinct()->limit($perAccount)->pluck('chat_id');
            foreach (Chat::whereIn('id', $ids)->whereNull('closed_at')->get() as $chat) {
                try {
                    $r = $this->read($chat, $owner);
                } catch (\Throwable) {
                    continue;
                }
                $row = ChatSentiment::where('chat_id', $chat->id)->first();
                if (!$r['cached'] && $r['score'] < 0 && $r['trend'] !== 'up' && !($row->alerted_at && $row->alerted_at->gt(now()->subDay()))) {
                    $owner->notify(new AutomationNotice(__('Customer getting unhappy: :name', ['name' => $chat->displayName()]), route('chat.index', ['chat' => $chat->id])));
                    $row->update(['alerted_at' => now()]);
                    $sent++;
                }
            }
        }

        return $sent;
    }

    private function present(ChatSentiment $r, bool $cached): array
    {
        return ['chat_id' => (int) $r->chat_id, 'score' => (int) $r->score, 'label' => self::LABELS[$r->score] ?? 'neutral', 'previous_score' => $r->previous_score, 'trend' => $r->trend, 'summary' => $r->summary, 'cached' => $cached];
    }
}
