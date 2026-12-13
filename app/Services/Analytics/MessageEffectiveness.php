<?php

namespace App\Services\Analytics;

use App\Models\ChatMessage;
use App\Models\QuickReply;
use Illuminate\Support\Facades\DB;

/**
 * Which messages get an answer: every campaign message text and every quick reply, with how many times it went out and how many
 * times the customer wrote back (campaign: any later message in the chat; quick reply: within 24 h). Counting only, no AI.
 */
class MessageEffectiveness
{
    /** below this many sends a message is listed but never named "best": three sends say nothing */
    public const MIN_SENT = 3;

    public function report(int $userId, ?int $days = null, int $limit = 20, ?\Carbon\Carbon $until = null): array
    {
        $since = Period::since($days, 90, $until);
        $limit = max(1, min($limit, 100));

        $items = DB::table('whatsapp_job as j')->join('campaign_item as i', 'i.id', '=', 'j.campaign_item_id')
            ->where('j.user_id', $userId)->where('j.created_at', '>=', $since)->when($until, fn ($q) => $q->where('j.created_at', '<=', $until))
            ->where('j.status', '!=', 'erro')->whereRaw("lower(coalesce(j.evolution_status,'')) != 'error'")
            ->groupBy('i.id', 'i.name', 'i.text')->selectRaw('i.id as id, i.name as name, i.text as text, count(*) as sent')->get();
        $answered = DB::table('whatsapp_job as j')
            ->join('chats as ch', fn ($q) => $q->on('ch.contact_id', '=', 'j.contact_id')->on('ch.user_id', '=', 'j.user_id'))
            ->join('chat_messages as m', fn ($q) => $q->on('m.chat_id', '=', 'ch.id')->where('m.from_me', false)->whereColumn('m.created_at', '>=', 'j.created_at'))
            ->where('j.user_id', $userId)->whereNotNull('j.campaign_item_id')->where('j.created_at', '>=', $since)->when($until, fn ($q) => $q->where('j.created_at', '<=', $until))
            ->where('j.status', '!=', 'erro')->whereRaw("lower(coalesce(j.evolution_status,'')) != 'error'")
            ->groupBy('j.campaign_item_id')->selectRaw('j.campaign_item_id as id, count(distinct j.contact_id) as n')->pluck('n', 'id');
        $campaign = $items->map(fn ($r) => $this->row('campaign_item', (int) $r->id, (string) ($r->name ?: '#' . $r->id), (string) $r->text, (int) $r->sent, (int) ($answered[$r->id] ?? 0)));

        $replies = QuickReply::where('user_id', $userId)->get(['id', 'shortcut', 'title', 'body']);
        $quick = collect();
        if ($replies->isNotEmpty()) {
            $bodies = $replies->pluck('body')->all();
            $out = ChatMessage::where('user_id', $userId)->where('from_me', true)->where('created_at', '>=', $since)->when($until, fn ($q) => $q->where('created_at', '<=', $until))->whereIn('body', $bodies)->get(['chat_id', 'body', 'created_at']);
            $byBody = $out->groupBy('body');
            foreach ($replies as $q) {
                $sent = $byBody->get($q->body, collect());
                $n = 0;
                foreach ($sent as $m) {
                    $n += ChatMessage::where('chat_id', $m->chat_id)->where('from_me', false)->where('created_at', '>', $m->created_at)->where('created_at', '<=', $m->created_at->copy()->addDay())->exists() ? 1 : 0;
                }
                $quick->push($this->row('quick_reply', (int) $q->id, '/' . $q->shortcut . ' — ' . $q->title, (string) $q->body, $sent->count(), $n));
            }
        }

        $campaign = $campaign->sortByDesc(fn ($r) => [$r['answer_pct'] ?? -1, $r['sent']])->values();
        $quick = $quick->filter(fn ($r) => $r['sent'] > 0)->sortByDesc(fn ($r) => [$r['answer_pct'] ?? -1, $r['sent']])->values();
        $all = $campaign->concat($quick);
        $best = $all->filter(fn ($r) => $r['sent'] >= self::MIN_SENT && $r['answered'] > 0)->sortByDesc(fn ($r) => [$r['answer_pct'], $r['sent']])->first();

        return ['days' => Period::days($days), 'min_sent' => self::MIN_SENT, 'campaign_messages' => $campaign->take($limit)->all(), 'quick_replies' => $quick->take($limit)->all(), 'best' => $best, 'sent' => (int) $all->sum('sent'), 'answered' => (int) $all->sum('answered')];
    }

    private function row(string $kind, int $id, string $name, string $text, int $sent, int $answered): array
    {
        $answered = min($answered, $sent);

        return ['kind' => $kind, 'id' => $id, 'name' => $name, 'preview' => mb_strimwidth(trim($text), 0, 90, '…'), 'sent' => $sent, 'answered' => $answered, 'answer_pct' => $sent > 0 ? round($answered / $sent * 100, 1) : null];
    }
}
