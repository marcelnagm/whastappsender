<?php

namespace App\Services\Copilot;

use App\Models\Campaign;
use App\Models\Deal;
use Illuminate\Support\Facades\DB;

/**
 * Campaign → conversation → sale. For every campaign: messages delivered, contacts who answered within the window, deals won by those
 * contacts within the window after their message, the revenue and, when a cost per message is configured, the return. This is attribution
 * by time window (a contact who bought for another reason inside the window is counted too), so the numbers are a guide, not proof.
 */
class CampaignRoi
{
    /** @return array{window_days:int,cost_per_message:float,campaigns:array<int,array<string,mixed>>,totals:array<string,mixed>} */
    public function report(int $userId, int $days = 90, ?int $window = null, ?float $costPerMessage = null): array
    {
        $window = $window ?? (int) config('copilot.roi.window_days', 7);
        $cost = $costPerMessage ?? (float) config('copilot.roi.cost_per_message', 0);
        $since = now()->subDays($days);

        $jobs = DB::table('whatsapp_job')->where('user_id', $userId)->where('status', 'processado')->whereNotNull('campaign_id')->whereNotNull('contact_id')->where('updated_at', '>=', $since)
            ->get(['campaign_id', 'contact_id', 'updated_at']);
        $clicks = app(LinkTracker::class)->byCampaign($userId);
        $names = Campaign::whereIn('id', $jobs->pluck('campaign_id')->unique())->pluck('name', 'id');

        $rows = [];
        foreach ($jobs->groupBy('campaign_id') as $cid => $group) {
            // first message per contact in this campaign
            $first = $group->groupBy('contact_id')->map(fn ($g) => $g->min('updated_at'));
            $replied = 0;
            $wonDeals = 0;
            $revenue = 0.0;
            foreach ($first as $contactId => $at) {
                $end = \Illuminate\Support\Carbon::parse($at)->addDays($window);
                $answered = DB::table('chat_messages')->join('chats', 'chats.id', '=', 'chat_messages.chat_id')->where('chats.contact_id', $contactId)
                    ->where('chat_messages.from_me', false)->whereBetween('chat_messages.message_timestamp', [$at, $end])->exists();
                $replied += $answered ? 1 : 0;
                $won = Deal::where('user_id', $userId)->where('contact_id', $contactId)->where('status', 'won')->whereBetween('closed_at', [$at, $end])->get(['value']);
                $wonDeals += $won->count();
                $revenue += (float) $won->sum('value');
            }
            $sent = $group->count();
            $spent = round($sent * $cost, 2);
            $rows[] = ['campaign_id' => (int) $cid, 'name' => (string) ($names[$cid] ?? '#' . $cid), 'sent' => $sent, 'contacts' => $first->count(), 'replied' => $replied,
                'reply_rate' => $first->count() ? round($replied / $first->count() * 100, 1) : 0.0, 'clicks' => $clicks[(int) $cid]['clicks'] ?? 0, 'contacts_clicked' => $clicks[(int) $cid]['contacts'] ?? 0, 'won_deals' => $wonDeals, 'revenue' => round($revenue, 2), 'cost' => $spent,
                'roi_pct' => $spent > 0 ? round(($revenue - $spent) / $spent * 100, 1) : null, 'cost_per_won' => $wonDeals && $spent > 0 ? round($spent / $wonDeals, 2) : null];
        }
        usort($rows, fn ($a, $b) => $b['revenue'] <=> $a['revenue']);

        return ['window_days' => $window, 'cost_per_message' => $cost, 'campaigns' => $rows, 'totals' => [
            'sent' => array_sum(array_column($rows, 'sent')), 'clicks' => array_sum(array_column($rows, 'clicks')), 'replied' => array_sum(array_column($rows, 'replied')), 'won_deals' => array_sum(array_column($rows, 'won_deals')),
            'revenue' => round(array_sum(array_column($rows, 'revenue')), 2), 'cost' => round(array_sum(array_column($rows, 'cost')), 2)]];
    }
}
