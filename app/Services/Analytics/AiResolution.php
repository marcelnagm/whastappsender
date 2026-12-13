<?php

namespace App\Services\Analytics;

use Illuminate\Support\Facades\DB;

/** How much the AI handles alone: conversations it answered vs handed to a person, replies sent or failed, and what happened to its follow-up drafts. */
class AiResolution
{
    public function report(int $userId, ?int $days = null, ?\Carbon\Carbon $until = null): array
    {
        $since = Period::since($days, 90, $until);
        $s = DB::table('ai_sessions')->where('user_id', $userId)->where('created_at', '>=', $since)->when($until, fn ($q) => $q->where('created_at', '<=', $until))
            ->selectRaw('count(*) as total')->selectRaw('sum(case when human_handoff then 1 else 0 end) as handoff')->first();
        $total = (int) $s->total;
        $handoff = (int) $s->handoff;
        $m = DB::table('ai_messages as a')->join('ai_sessions as s', 's.id', '=', 'a.ai_session_id')->where('s.user_id', $userId)->where('a.created_at', '>=', $since)->when($until, fn ($q) => $q->where('a.created_at', '<=', $until))->where('a.direction', 'outbound')
            ->selectRaw('count(*) as total')->selectRaw("sum(case when a.status = 'error' then 1 else 0 end) as failed")->first();
        $drafts = DB::table('copilot_actions')->where('user_id', $userId)->where('created_at', '>=', $since)->when($until, fn ($q) => $q->where('created_at', '<=', $until))->groupBy('status')->selectRaw('status, count(*) as n')->pluck('n', 'status');
        $decided = (int) ($drafts['sent'] ?? 0) + (int) ($drafts['rejected'] ?? 0);

        return ['days' => Period::days($days), 'conversations' => $total, 'handled_by_ai' => $total - $handoff, 'handed_to_human' => $handoff,
            'resolved_pct' => $total > 0 ? round(($total - $handoff) / $total * 100, 1) : null,
            'ai_replies' => (int) $m->total - (int) $m->failed, 'ai_failures' => (int) $m->failed,
            'followups' => ['sent' => (int) ($drafts['sent'] ?? 0), 'rejected' => (int) ($drafts['rejected'] ?? 0), 'blocked' => (int) ($drafts['blocked'] ?? 0), 'pending' => (int) ($drafts['pending'] ?? 0),
                'approval_pct' => $decided > 0 ? round((int) ($drafts['sent'] ?? 0) / $decided * 100, 1) : null]];
    }
}
