<?php

namespace App\Services\Copilot;

use App\Models\ChatMessage;
use App\Models\Deal;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Pricing by result: measures what the AI really delivered in a month. A conversation counts as "resolved by AI" when it was closed in the
 * month, the AI answered in it and no person wrote in it. The estimate multiplies the measured results by the rates of config/copilot.php
 * (`outcomes`). It is metering and an estimate: the invoices of the plans are not changed by it.
 */
class OutcomeMeter
{
    /** @return array{month:string,resolved_by_ai:int,ai_messages:int,won_deals:int,won_value:float,rates:array,estimate_cents:int,currency:string} */
    public function usage(User $owner, ?Carbon $month = null): array
    {
        $from = ($month ?: now())->copy()->startOfMonth();
        $to = $from->copy()->endOfMonth();
        $ai = ['ai', 'auto'];

        $ids = DB::table('chats')->where('user_id', $owner->id)->whereBetween('closed_at', [$from, $to])->pluck('id');
        $resolved = 0;
        foreach ($ids as $id) {
            $aiAnswered = ChatMessage::where('chat_id', $id)->where('from_me', true)->whereIn('source', $ai)->exists();
            $human = ChatMessage::where('chat_id', $id)->where('from_me', true)->whereNotNull('sent_by')->where(fn ($q) => $q->whereNull('source')->orWhereNotIn('source', $ai))->exists();
            $resolved += $aiAnswered && !$human ? 1 : 0;
        }
        $messages = ChatMessage::where('user_id', $owner->id)->where('from_me', true)->whereIn('source', $ai)->whereBetween('message_timestamp', [$from, $to])->count();
        $won = Deal::where('user_id', $owner->id)->where('status', 'won')->whereBetween('closed_at', [$from, $to]);

        $rates = ['per_resolved_cents' => (int) config('copilot.outcomes.per_resolved_cents', 0), 'per_ai_message_cents' => (int) config('copilot.outcomes.per_ai_message_cents', 0), 'won_value_pct' => (float) config('copilot.outcomes.won_value_pct', 0)];
        $wonValue = (float) (clone $won)->sum('value');

        return ['month' => $from->format('Y-m'), 'resolved_by_ai' => $resolved, 'ai_messages' => $messages, 'won_deals' => (clone $won)->count(), 'won_value' => round($wonValue, 2), 'rates' => $rates,
            'estimate_cents' => (int) round($resolved * $rates['per_resolved_cents'] + $messages * $rates['per_ai_message_cents'] + $wonValue * 100 * $rates['won_value_pct'] / 100),
            'currency' => (string) config('copilot.outcomes.currency', 'BRL')];
    }
}
