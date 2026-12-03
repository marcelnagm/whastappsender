<?php

namespace App\Services\Copilot;

use App\Models\Chat;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Task;
use App\Services\Chat\Csat;
use App\Services\Forecast\DealForecast;
use Illuminate\Support\Facades\DB;

/**
 * The closed list of READ-ONLY questions "Ask the CRM" may run. The AI never writes a query: it picks a name from this list and numbers for the
 * declared parameters, and every query is scoped to the account by code. Adding a question means adding it here, so what the AI can see is
 * exactly what this file says.
 */
class CrmQueries
{
    /** @return array<string,array{description:string,params:array<string,array{min:int,max:int,default:int}>}> */
    public static function catalog(): array
    {
        $days = ['days' => ['min' => 1, 'max' => 365, 'default' => 30]];
        $limit = ['limit' => ['min' => 1, 'max' => 20, 'default' => 10]];

        return [
            'open_deals_summary' => ['description' => 'Open deals: how many, total value and the split by pipeline stage.', 'params' => []],
            'deals_won' => ['description' => 'Deals won in the last N days: count, revenue and average value.', 'params' => $days],
            'deals_lost' => ['description' => 'Deals lost in the last N days: count and the most common lost reasons.', 'params' => $days],
            'top_leads' => ['description' => 'Open deals most likely to close, with the chance and the reasons.', 'params' => $limit],
            'churn_risk' => ['description' => 'Customers most at risk of leaving (risk 0-100) with the reasons.', 'params' => $limit + ['min_risk' => ['min' => 0, 'max' => 100, 'default' => 40]]],
            'unanswered_conversations' => ['description' => 'Open conversations where the customer wrote last and nobody answered yet.', 'params' => $limit],
            'overdue_tasks' => ['description' => 'Follow-up tasks that are past their due date and not done.', 'params' => $limit],
            'new_contacts' => ['description' => 'How many contacts were created in the last N days and how many chats were opened.', 'params' => $days],
            'campaign_results' => ['description' => 'Per campaign: messages delivered, replies, deals won, revenue, clicks and ROI in the last N days.', 'params' => ['days' => ['min' => 1, 'max' => 365, 'default' => 90]]],
            'conversation_quality' => ['description' => 'AI quality scores of conversations: average per attendant and the worst ones.', 'params' => $days],
            'satisfaction' => ['description' => 'Customer satisfaction survey (CSAT 1-5) results of the last N days: answers, average, satisfied %, by attendant.', 'params' => $days],
            'urgent_conversations' => ['description' => 'Conversations flagged as urgent (angry, legal threat, cancellation) that are still open.', 'params' => ['days' => ['min' => 1, 'max' => 90, 'default' => 7]]],
        ];
    }

    /** Params reduced to the declared ones, as integers inside their limits. */
    public static function cleanParams(string $name, array $given): array
    {
        $out = [];
        foreach (self::catalog()[$name]['params'] ?? [] as $k => $spec) {
            $v = $given[$k] ?? $spec['default'];
            $out[$k] = is_numeric($v) ? max($spec['min'], min($spec['max'], (int) $v)) : $spec['default'];
        }

        return $out;
    }

    public function run(string $name, int $userId, array $given = []): array
    {
        if (!isset(self::catalog()[$name])) {
            throw new \InvalidArgumentException('unknown query');
        }
        $p = self::cleanParams($name, $given);

        return match ($name) {
            'open_deals_summary' => $this->openDeals($userId),
            'deals_won' => $this->closedDeals($userId, 'won', $p['days']),
            'deals_lost' => $this->closedDeals($userId, 'lost', $p['days']),
            'top_leads' => $this->topLeads($userId, $p['limit']),
            'churn_risk' => $this->churn($userId, $p['min_risk'], $p['limit']),
            'unanswered_conversations' => $this->unanswered($userId, $p['limit']),
            'overdue_tasks' => $this->overdue($userId, $p['limit']),
            'new_contacts' => $this->newContacts($userId, $p['days']),
            'campaign_results' => app(CampaignRoi::class)->report($userId, $p['days']),
            'conversation_quality' => app(ConversationQa::class)->report($userId, $p['days']),
            'satisfaction' => Csat::stats($userId, 'csat', $p['days']),
            'urgent_conversations' => ['alerts' => app(UrgencyWatch::class)->list($userId, $p['days'], true, 20)],
        };
    }

    private function openDeals(int $uid): array
    {
        $rows = Deal::where('deals.user_id', $uid)->where('deals.status', 'open')->leftJoin('pipeline_stages', 'pipeline_stages.id', '=', 'deals.stage_id')
            ->groupBy('pipeline_stages.name')->get([DB::raw('pipeline_stages.name as stage'), DB::raw('count(*) as deals'), DB::raw('coalesce(sum(deals.value),0) as value')]);

        return ['count' => (int) $rows->sum('deals'), 'total_value' => round((float) $rows->sum('value'), 2),
            'by_stage' => $rows->map(fn ($r) => ['stage' => $r->stage, 'deals' => (int) $r->deals, 'value' => round((float) $r->value, 2)])->all()];
    }

    private function closedDeals(int $uid, string $status, int $days): array
    {
        $d = Deal::where('user_id', $uid)->where('status', $status)->where('closed_at', '>=', now()->subDays($days))->get(['value', 'lost_reason']);
        $out = ['days' => $days, 'count' => $d->count(), 'total_value' => round((float) $d->sum('value'), 2), 'average_value' => $d->count() ? round((float) $d->avg('value'), 2) : null];
        if ($status === 'lost') {
            $out['top_reasons'] = $d->pluck('lost_reason')->filter()->countBy()->sortDesc()->take(5)->all();
        }

        return $out;
    }

    private function topLeads(int $uid, int $limit): array
    {
        $deals = Deal::where('user_id', $uid)->where('status', 'open')->orderByDesc('id')->limit(200)->get();
        if ($deals->isEmpty()) {
            return ['leads' => []];
        }
        $scores = app(DealForecast::class)->scoreMany($deals);

        return ['leads' => $deals->map(fn ($d) => ['deal' => $d->title, 'value' => (float) $d->value, 'chance' => (int) $scores[$d->id]['score'], 'reasons' => array_slice((array) ($scores[$d->id]['reasons'] ?? []), 0, 3)])
            ->sortByDesc('chance')->take($limit)->values()->all()];
    }

    private function churn(int $uid, int $min, int $limit): array
    {
        return ['customers' => Contact::where('user_id', $uid)->whereNotNull('churn_risk')->where('churn_risk', '>=', $min)->orderByDesc('churn_risk')->limit($limit)->get()
            ->map(fn ($c) => ['name' => $c->name, 'risk' => (int) $c->churn_risk, 'reasons' => collect($c->churn_reasons ?? [])->pluck('text')->take(3)->all()])->all()];
    }

    private function unanswered(int $uid, int $limit): array
    {
        $q = Chat::where('user_id', $uid)->whereNull('closed_at')->where('last_message_from_me', false)->where('unread_count', '>', 0);

        return ['count' => (clone $q)->count(), 'oldest_waiting' => $q->orderBy('last_message_at')->limit($limit)->get()
            ->map(fn ($c) => ['name' => $c->displayName(), 'waiting_since' => optional($c->last_message_at)->toIso8601String(), 'unread' => (int) $c->unread_count])->all()];
    }

    private function overdue(int $uid, int $limit): array
    {
        $q = Task::where('user_id', $uid)->whereNull('done_at')->where('due_at', '<', now());

        return ['count' => (clone $q)->count(), 'tasks' => $q->orderBy('due_at')->limit($limit)->get(['title', 'due_at'])->map(fn ($t) => ['title' => $t->title, 'due_at' => $t->due_at->toIso8601String()])->all()];
    }

    private function newContacts(int $uid, int $days): array
    {
        $since = now()->subDays($days);

        return ['days' => $days, 'new_contacts' => Contact::where('user_id', $uid)->where('created_at', '>=', $since)->count(), 'new_chats' => Chat::where('user_id', $uid)->where('created_at', '>=', $since)->count(),
            'total_contacts' => Contact::where('user_id', $uid)->count()];
    }
}
