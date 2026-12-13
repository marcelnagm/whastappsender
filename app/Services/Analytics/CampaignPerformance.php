<?php

namespace App\Services\Analytics;

use Illuminate\Support\Facades\DB;

/**
 * How each campaign did: messages sent, delivered, read, answered and failed, with the rates that matter.
 * "Answered" = the contact wrote back in the chat after the message went out. Counting only, no AI.
 */
class CampaignPerformance
{
    private const DELIVERED = ['delivered', 'delivered_ack', 'delivery_ack', 'read', 'played'];
    private const READ = ['read', 'played'];

    public function report(int $userId, ?int $days = null, int $limit = 20, ?\Carbon\Carbon $until = null): array
    {
        $since = Period::since($days, 90, $until);
        $in = fn (array $v) => "lower(coalesce(j.evolution_status,'')) in ('" . implode("','", $v) . "')";
        $rows = DB::table('whatsapp_job as j')->leftJoin('campaign as c', 'c.id', '=', 'j.campaign_id')
            ->where('j.user_id', $userId)->whereNotNull('j.campaign_id')->where('j.created_at', '>=', $since)->when($until, fn ($q) => $q->where('j.created_at', '<=', $until))
            ->groupBy('j.campaign_id', 'c.name')
            ->selectRaw('j.campaign_id as id, c.name as name, count(*) as messages')
            ->selectRaw("sum(case when j.status = 'erro' or lower(coalesce(j.evolution_status,'')) = 'error' then 1 else 0 end) as failed")
            ->selectRaw('sum(case when ' . $in(self::DELIVERED) . ' then 1 else 0 end) as delivered')
            ->selectRaw('sum(case when ' . $in(self::READ) . ' then 1 else 0 end) as read_count')
            ->get();

        // contacts that wrote back after a message of that campaign (one per contact and campaign)
        $answered = DB::table('whatsapp_job as j')
            ->join('chats as ch', fn ($q) => $q->on('ch.contact_id', '=', 'j.contact_id')->on('ch.user_id', '=', 'j.user_id'))
            ->join('chat_messages as m', fn ($q) => $q->on('m.chat_id', '=', 'ch.id')->where('m.from_me', false)->whereColumn('m.created_at', '>=', 'j.created_at'))
            ->where('j.user_id', $userId)->whereNotNull('j.campaign_id')->where('j.created_at', '>=', $since)->when($until, fn ($q) => $q->where('j.created_at', '<=', $until))
            ->groupBy('j.campaign_id')->selectRaw('j.campaign_id as id, count(distinct j.contact_id) as n')->pluck('n', 'id');

        $pct = fn (int $a, int $b) => $b > 0 ? round($a / $b * 100, 1) : null;
        $list = $rows->map(function ($r) use ($answered, $pct) {
            $ok = (int) $r->messages - (int) $r->failed; // messages that actually left
            $a = min((int) ($answered[$r->id] ?? 0), max($ok, 0));

            return ['campaign_id' => (int) $r->id, 'name' => $r->name ?? '#' . $r->id, 'messages' => (int) $r->messages, 'failed' => (int) $r->failed, 'delivered' => (int) $r->delivered,
                'read' => (int) $r->read_count, 'answered' => $a, 'delivery_pct' => $pct((int) $r->delivered, $ok), 'read_pct' => $pct((int) $r->read_count, $ok), 'answer_pct' => $pct($a, $ok), 'failure_pct' => $pct((int) $r->failed, (int) $r->messages)];
        })->sortByDesc(fn ($r) => [$r['answer_pct'] ?? -1, $r['messages']])->values();

        $msgs = (int) $list->sum('messages');
        $failed = (int) $list->sum('failed');
        $ok = $msgs - $failed;
        $best = $list->first(fn ($r) => $r['answer_pct'] !== null && $r['answered'] > 0);

        return ['days' => Period::days($days), 'campaigns' => $list->count(), 'messages' => $msgs, 'failed' => $failed, 'answered' => (int) $list->sum('answered'),
            'delivery_pct' => $pct((int) $list->sum('delivered'), $ok), 'answer_pct' => $pct((int) $list->sum('answered'), $ok), 'best' => $best['name'] ?? null, 'list' => $list->take(max(1, min($limit, 100)))->all()];
    }
}
