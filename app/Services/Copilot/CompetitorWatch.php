<?php

namespace App\Services\Copilot;

use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\CompetitorMention;
use App\Models\CopilotSetting;
use App\Models\Deal;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Finds the competitors the account listed when a customer names them in a conversation. Plain whole-word matching (no accents or case) on
 * the names in the settings: no AI, so it is free and instant. A mention keeps a short masked snippet, and the report joins it with the deals
 * of those customers to show how many were won or lost after a competitor came up.
 */
class CompetitorWatch
{
    /** @return array<int,string> the names configured (max 30) */
    public static function names(?string $raw): array
    {
        return collect(preg_split('/[,\n;]/', (string) $raw))->map(fn ($n) => trim($n))->filter(fn ($n) => mb_strlen($n) >= 2)->map(fn ($n) => mb_substr($n, 0, 80))->unique(fn ($n) => Str::lower(Str::ascii($n)))->take(30)->values()->all();
    }

    /** @return array<int,string> competitors named in the text */
    public static function find(string $text, array $names): array
    {
        $hay = ' ' . Str::lower(Str::ascii($text)) . ' ';
        $hit = [];
        foreach ($names as $n) {
            $needle = preg_quote(Str::lower(Str::ascii($n)), '/');
            if (preg_match('/(?<![\p{L}\p{N}])' . $needle . '(?![\p{L}\p{N}])/u', $hay)) {
                $hit[] = $n;
            }
        }

        return $hit;
    }

    public function onInbound(Chat $chat, User $owner, ChatMessage $m): int
    {
        $names = self::names(CopilotSetting::where('user_id', $owner->id)->value('competitors'));
        if (!$names || !$m->body || $m->from_me) {
            return 0;
        }
        $n = 0;
        foreach (self::find((string) $m->body, $names) as $name) {
            $row = CompetitorMention::firstOrCreate(['message_id' => $m->id, 'competitor' => $name], ['user_id' => $owner->id, 'chat_id' => $chat->id, 'contact_id' => $chat->contact_id,
                'snippet' => mb_substr(PiiMasker::mask((string) $m->body)[0], 0, 200)]);
            $n += $row->wasRecentlyCreated ? 1 : 0;
        }

        return $n;
    }

    /** Mentions per competitor in the last N days, with the outcome of the deals of the customers who named it. */
    public function report(int $userId, int $days = 30): array
    {
        $rows = CompetitorMention::where('user_id', $userId)->where('created_at', '>=', now()->subDays($days))->get();
        $list = $rows->groupBy('competitor')->map(function ($g, $name) use ($userId) {
            $contacts = $g->pluck('contact_id')->filter()->unique()->values();
            $deals = $contacts->isEmpty() ? collect() : Deal::where('user_id', $userId)->whereIn('contact_id', $contacts)->whereIn('status', ['won', 'lost'])->get(['status', 'value']);

            return ['competitor' => (string) $name, 'mentions' => $g->count(), 'conversations' => $g->pluck('chat_id')->unique()->count(), 'customers' => $contacts->count(),
                'deals_won' => $deals->where('status', 'won')->count(), 'deals_lost' => $deals->where('status', 'lost')->count(), 'lost_value' => round((float) $deals->where('status', 'lost')->sum('value'), 2),
                'examples' => $g->sortByDesc('id')->take(3)->pluck('snippet')->values()->all()];
        })->sortByDesc('mentions')->values()->all();

        return ['days' => $days, 'total_mentions' => $rows->count(), 'competitors' => $list];
    }
}
