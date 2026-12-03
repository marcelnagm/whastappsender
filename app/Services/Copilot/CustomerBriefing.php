<?php

namespace App\Services\Copilot;

use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\ChatNote;
use App\Models\ChatSummary;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CsatSurvey;
use App\Models\Deal;
use App\Models\Task;
use App\Models\TrackedLink;
use App\Models\UrgencyAlert;
use App\Services\Forecast\DealForecast;

/**
 * Everything worth knowing before answering a customer, in one place: who they are, what they bought, what is open, how they feel and
 * what was said last. It is assembled from data the account already has, with rules: no AI call, no cost, nothing sent anywhere.
 * `highlights` are the few lines a person should read first.
 */
class CustomerBriefing
{
    public function __construct(private DealForecast $forecast)
    {
    }

    /** @return array<string,mixed> */
    public function forContact(Contact $contact, ?Chat $chat = null): array
    {
        $uid = (int) $contact->user_id;
        $deals = Deal::where('user_id', $uid)->where('contact_id', $contact->id)->with('stage:id,name')->orderByDesc('id')->limit(100)->get();
        $open = $deals->where('status', 'open')->values();
        $won = $deals->where('status', 'won');
        $scores = $open->isNotEmpty() ? $this->forecast->scoreMany($open) : [];

        $chats = Chat::where('user_id', $uid)->where('contact_id', $contact->id)->get(['id', 'instance_id', 'last_message_at', 'unread_count', 'closed_at', 'needs_human_at']);
        $chat ??= $chats->sortByDesc('last_message_at')->first();
        $chatIds = $chats->pluck('id');

        $tasks = Task::where('user_id', $uid)->where('contact_id', $contact->id)->whereNull('done_at')->orderBy('due_at')->limit(5)->get(['id', 'title', 'due_at']);
        $csat = CsatSurvey::where('user_id', $uid)->whereIn('chat_id', $chatIds)->where('status', 'answered')->latest('answered_at')->first();
        $summary = $chat ? ChatSummary::where('chat_id', $chat->id)->first() : null;
        $urgent = UrgencyAlert::where('user_id', $uid)->whereIn('chat_id', $chatIds)->whereNull('handled_at')->latest('id')->first();
        $recent = $chat ? ChatMessage::where('chat_id', $chat->id)->where('deleted', false)->whereNotNull('body')->where('body', '!=', '')->latest('id')->limit(5)->get()->reverse()->values() : collect();
        $notes = $chat ? ChatNote::where('chat_id', $chat->id)->latest('id')->limit(3)->get(['body', 'created_at']) : collect();
        $clicks = (int) TrackedLink::where('user_id', $uid)->where('contact_id', $contact->id)->sum('clicks');

        $wonTotal = (float) $won->sum('value');
        $b = [
            'contact' => [
                'id' => $contact->id, 'name' => $contact->name, 'phone' => $contact->contact, 'email' => $contact->email, 'lifecycle' => $contact->lifecycle_stage,
                'company' => $contact->company_id ? Company::whereKey($contact->company_id)->value('name') : null, 'customer_since' => optional($contact->created_at)->toDateString(),
                'consent' => $contact->consent_status, 'opted_out' => (int) $contact->ignore_me === 1 || $contact->consent_status === 'revoked',
            ],
            'deals' => [
                'open' => $open->map(fn ($d) => ['id' => $d->id, 'title' => $d->title, 'value' => (float) $d->value, 'stage' => $d->stage?->name, 'chance' => isset($scores[$d->id]) ? (int) $scores[$d->id]['score'] : null])->all(),
                'won_count' => $won->count(), 'won_total' => $wonTotal, 'last_won_at' => optional($won->sortByDesc('closed_at')->first()?->closed_at)->toDateString(),
                'lost_count' => $deals->where('status', 'lost')->count(),
            ],
            'tasks' => $tasks->map(fn ($t) => ['id' => $t->id, 'title' => $t->title, 'due_at' => optional($t->due_at)->toIso8601String(), 'overdue' => $t->due_at && $t->due_at->isPast()])->all(),
            'conversations' => ['count' => $chats->count(), 'unread' => (int) $chats->sum('unread_count'), 'last_message_at' => optional($chats->max('last_message_at'))?->toIso8601String()],
            'sentiment' => ['summary' => $summary?->summary, 'sentiment' => $summary?->sentiment, 'objections' => $summary?->objections ?? [], 'next_action' => $summary?->next_action],
            'churn' => $contact->churn_risk !== null ? ['risk' => (int) $contact->churn_risk, 'level' => ChurnRisk::level((int) $contact->churn_risk), 'reasons' => $contact->churn_reasons ?? []] : null,
            'csat' => $csat ? ['score' => (int) $csat->score, 'scale' => $csat->scale, 'at' => optional($csat->answered_at)->toDateString()] : null,
            'urgent' => $urgent ? ['level' => $urgent->level, 'reasons' => $urgent->reasons ?? [], 'at' => $urgent->created_at->toIso8601String()] : null,
            'link_clicks' => $clicks,
            'notes' => $notes->map(fn ($n) => ['body' => mb_substr((string) $n->body, 0, 200), 'at' => optional($n->created_at)->toDateString()])->all(),
            'recent_messages' => $recent->map(fn ($m) => ['from' => $m->from_me ? 'us' : 'customer', 'text' => mb_substr((string) $m->body, 0, 160), 'at' => optional($m->message_timestamp)->toIso8601String()])->all(),
        ];
        $b['highlights'] = $this->highlights($b);

        return $b;
    }

    public function forChat(Chat $chat): ?array
    {
        $contact = $chat->contact_id ? Contact::where('user_id', $chat->user_id)->find($chat->contact_id) : null;

        return $contact ? $this->forContact($contact, $chat) : null;
    }

    /** The lines to read first, most important first. */
    private function highlights(array $b): array
    {
        $h = [];
        if ($b['contact']['opted_out']) {
            $h[] = __('The customer opted out: do not send marketing messages.');
        }
        if ($b['urgent']) {
            $h[] = __('Urgent: :why', ['why' => implode(', ', array_map(fn ($r) => UrgencyWatch::label($r), $b['urgent']['reasons']))]);
        }
        if ($b['churn'] && $b['churn']['level'] !== 'low') {
            $h[] = __('Risk of leaving: :n/100', ['n' => $b['churn']['risk']]);
        }
        if ($b['csat'] && (($b['csat']['scale'] === 'nps' && $b['csat']['score'] <= 6) || ($b['csat']['scale'] === 'csat' && $b['csat']['score'] <= 2))) {
            $h[] = __('Last satisfaction answer was low: :n', ['n' => $b['csat']['score']]);
        }
        foreach (array_slice($b['deals']['open'], 0, 2) as $d) {
            $h[] = __('Open deal ":t" (:v) in :s', ['t' => $d['title'], 'v' => number_format($d['value'], 2, ',', '.'), 's' => $d['stage'] ?? '-']) . ($d['chance'] !== null ? ' · ' . __('chance :n%', ['n' => $d['chance']]) : '');
        }
        if ($b['deals']['won_count'] > 0) {
            $h[] = __('Bought :n time(s), :v in total', ['n' => $b['deals']['won_count'], 'v' => number_format($b['deals']['won_total'], 2, ',', '.')]);
        } elseif (!$b['deals']['open']) {
            $h[] = __('No purchases yet');
        }
        $late = count(array_filter($b['tasks'], fn ($t) => $t['overdue']));
        if ($late) {
            $h[] = __(':n overdue task(s) for this customer', ['n' => $late]);
        }
        if ($b['sentiment']['sentiment'] === 'negative') {
            $h[] = __('Last conversation had a negative tone');
        }
        if ($b['sentiment']['next_action']) {
            $h[] = __('Suggested next step: :a', ['a' => $b['sentiment']['next_action']]);
        }

        return $h;
    }
}
