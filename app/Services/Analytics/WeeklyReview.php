<?php

namespace App\Services\Analytics;

use App\Models\Contact;
use App\Models\Deal;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The weekly meeting on one page: the same indicators for the last N days and the N days before, the change of each (and whether that
 * change is good news), the highlights (who sold most, best product, biggest deal, main loss reason, topics on the rise) and a few talking
 * points written from the numbers. Counting only, no AI.
 */
class WeeklyReview
{
    /** key => [label, kind (money|number|minutes), lower is better] */
    public const METRICS = [
        'revenue_won' => ['Revenue won', 'money', false],
        'deals_won' => ['Deals won', 'number', false],
        'deals_lost' => ['Deals lost', 'number', true],
        'new_deals' => ['New deals', 'number', false],
        'new_contacts' => ['New contacts', 'number', false],
        'messages_in' => ['Messages received', 'number', false],
        'messages_out' => ['Messages sent', 'number', false],
        'answered_pct' => ['Conversations answered (%)', 'number', false],
        'first_reply_min' => ['Median first reply (min)', 'minutes', true],
        'campaign_messages' => ['Campaign messages sent', 'number', false],
    ];

    public function report(User $user, ?int $days = null): array
    {
        $d = min(max($days ?: 7, 7), 28);
        $end = now();
        $curFrom = $end->copy()->subDays($d)->startOfDay();
        $prevEnd = $curFrom->copy()->subSecond();
        $cur = $this->numbers($user->id, $d, null);
        $prev = $this->numbers($user->id, $d, $prevEnd);
        $rows = [];
        foreach (self::METRICS as $k => [$label, $kind, $lower]) {
            $a = $cur[$k];
            $b = $prev[$k];
            $chg = $a !== null && $b !== null && $b != 0 ? round(($a - $b) / abs($b) * 100, 1) : null;
            $good = $chg === null || $chg == 0 ? null : ($lower ? $chg < 0 : $chg > 0);
            $rows[] = ['key' => $k, 'label' => __($label), 'kind' => $kind, 'current' => $a, 'previous' => $b, 'change_pct' => $chg, 'trend' => $chg === null ? null : ($chg > 0 ? 'up' : ($chg < 0 ? 'down' : 'flat')), 'good' => $good];
        }
        $hl = $this->highlights($user, $d);

        return ['days' => $d, 'window' => ['from' => $curFrom->toDateString(), 'to' => $end->toDateString()], 'previous_window' => ['from' => $prevEnd->copy()->subDays($d)->startOfDay()->toDateString(), 'to' => $prevEnd->toDateString()],
            'metrics' => $rows, 'highlights' => $hl, 'points' => $this->points($rows, $hl, $user->id)];
    }

    /** the indicators of a window ending at $until (null = now) */
    private function numbers(int $uid, int $d, ?Carbon $until): array
    {
        $to = $until ?? now();
        $from = $to->copy()->subDays($d)->startOfDay();
        $in = fn ($q, string $col) => $q->where($col, '>=', $from)->where($col, '<=', $to);
        $won = $in(Deal::where('user_id', $uid)->where('status', 'won'), 'closed_at');
        $msgs = fn (bool $mine) => $in(DB::table('chat_messages')->where('user_id', $uid)->where('from_me', $mine), 'created_at')->count();
        $q = app(ServiceQuality::class)->report($uid, $d, $until ?? now());

        return ['revenue_won' => round((float) (clone $won)->sum('value'), 2), 'deals_won' => (clone $won)->count(),
            'deals_lost' => $in(Deal::where('user_id', $uid)->where('status', 'lost'), 'closed_at')->count(),
            'new_deals' => $in(Deal::where('user_id', $uid), 'created_at')->count(), 'new_contacts' => $in(Contact::where('user_id', $uid), 'created_at')->count(),
            'messages_in' => $msgs(false), 'messages_out' => $msgs(true), 'answered_pct' => $q['answered_pct'], 'first_reply_min' => $q['median_minutes'],
            'campaign_messages' => $in(DB::table('whatsapp_job')->where('user_id', $uid)->where('status', '!=', 'erro'), 'created_at')->count()];
    }

    private function highlights(User $u, int $d): array
    {
        $id = $u->id;
        $s = app(SellerRanking::class)->report($id, $d);
        $p = app(TopProducts::class)->report($id, $d, 1);
        $l = app(LostReasons::class)->report($id, $d);
        $t = app(ConversationTopics::class)->report($id, $d, 5);
        $big = Deal::where('user_id', $id)->where('status', 'won')->where('closed_at', '>=', now()->subDays($d)->startOfDay())->orderByDesc('value')->first(['id', 'title', 'value']);
        $top = collect($s['members'])->first(fn ($m) => $m['member_id'] !== null && $m['won'] > 0);

        return ['top_seller' => $top ? ['name' => $top['name'], 'value_won' => $top['value_won'], 'won' => $top['won']] : null,
            'top_product' => $p['list'] ? ['name' => $p['list'][0]['name'], 'revenue' => $p['list'][0]['revenue']] : null,
            'biggest_deal' => $big ? ['deal_id' => $big->id, 'title' => $big->title, 'value' => round((float) $big->value, 2)] : null,
            'top_loss_reason' => $l['top_reason'] ? ['reason' => $l['top_reason'], 'deals' => collect($l['reasons'])->firstWhere('reason', $l['top_reason'])['deals']] : null,
            'rising_topics' => $t['rising']];
    }

    private function points(array $rows, array $hl, int $uid): array
    {
        $m = collect($rows)->keyBy('key');
        $out = [];
        $r = $m['revenue_won'];
        if ($r['change_pct'] !== null && abs($r['change_pct']) >= 5) {
            $out[] = $r['change_pct'] > 0 ? __('Revenue is up :pct% on the previous period.', ['pct' => $r['change_pct']]) : __('Revenue is down :pct% on the previous period.', ['pct' => abs($r['change_pct'])]);
        }
        if ($hl['top_seller']) {
            $out[] = __(':name sold the most: :value.', ['name' => $hl['top_seller']['name'], 'value' => number_format($hl['top_seller']['value_won'], 2)]);
        }
        if ($hl['top_product']) {
            $out[] = __(':product is the best seller: :value.', ['product' => $hl['top_product']['name'], 'value' => number_format($hl['top_product']['revenue'], 2)]);
        }
        if ($hl['top_loss_reason']) {
            $out[] = __('Main reason for lost deals: :reason.', ['reason' => $hl['top_loss_reason']['reason']]);
        }
        $f = $m['first_reply_min'];
        if ($f['current'] !== null && $f['previous'] !== null && $f['change_pct'] !== null && abs($f['change_pct']) >= 10) {
            $out[] = $f['change_pct'] > 0 ? __('Replies are slower: median :m min against :p min.', ['m' => $f['current'], 'p' => $f['previous']]) : __('Replies are faster: median :m min against :p min.', ['m' => $f['current'], 'p' => $f['previous']]);
        }
        if ($hl['rising_topics']) {
            $out[] = __('Topics on the rise: :topics.', ['topics' => implode(', ', $hl['rising_topics'])]);
        }
        $cold = app(ColdLeads::class)->report($uid, 30, 24, 1)['count'];
        $stuck = app(StageBottlenecks::class)->report($uid)['stuck_deals'];
        if ($cold || $stuck) {
            $out[] = __(':n deals are past their usual time in a stage and :m leads wait for an answer.', ['n' => $stuck, 'm' => $cold]);
        }

        return $out;
    }
}
