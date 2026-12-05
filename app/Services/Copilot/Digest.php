<?php

namespace App\Services\Copilot;

use App\Models\CopilotSetting;
use App\Models\Digest as DigestRow;
use App\Models\User;
use App\Notifications\AutomationNotice;

/**
 * The summary of the business that arrives on its own: new contacts, deals won and lost, the open pipeline, conversations waiting, overdue
 * follow-ups, urgent customers, unhappy customers and the month against the goal. It is assembled from the closed list of CrmQueries (the same
 * numbers "Ask your CRM" can see), kept for history and announced to the owner as an in-app notification. No AI is spent.
 */
class Digest
{
    public function __construct(private CrmQueries $q, private RevenueForecast $revenue)
    {
    }

    /** @return array<string,mixed> */
    public function build(User $owner, string $period = 'daily'): array
    {
        $days = $period === 'weekly' ? 7 : 1;
        $q = fn (string $n, array $p = []) => $this->q->run($n, $owner->id, $p);
        $rev = $this->revenue->forecast($owner);

        return ['period' => $period, 'days' => $days, 'generated_at' => now()->toIso8601String(),
            'new_contacts' => $q('new_contacts', ['days' => $days]),
            'won' => $q('deals_won', ['days' => $days]),
            'lost' => $q('deals_lost', ['days' => $days]),
            'open_deals' => $q('open_deals_summary'),
            'waiting' => $q('unanswered_conversations', ['limit' => 5]),
            'overdue_tasks' => $q('overdue_tasks', ['limit' => 5]),
            'urgent' => $q('urgent_conversations', ['days' => max(2, $days)]),
            'unhappy' => array_slice(app(SentimentTrend::class)->report($owner->id, max(2, $days))['negative'], 0, 5),
            'month' => ['month' => $rev['month'], 'team' => $rev['team']]];
    }

    /** A one-line text for the notification. */
    public static function headline(array $d): string
    {
        $won = $d['won'] ?? [];
        $parts = [__(':n won', ['n' => (int) ($won['count'] ?? 0)]), __(':n waiting', ['n' => (int) ($d['waiting']['count'] ?? 0)]), __(':n overdue', ['n' => (int) ($d['overdue_tasks']['count'] ?? 0)])];

        return ($d['period'] === 'weekly' ? __('Weekly summary') : __('Daily summary')) . ': ' . implode(' · ', $parts);
    }

    public function generate(User $owner, string $period = 'daily', bool $notify = true): DigestRow
    {
        $data = $this->build($owner, $period);
        $row = DigestRow::create(['user_id' => $owner->id, 'period' => $period, 'data' => $data]);
        if ($notify) {
            $owner->notify(new AutomationNotice(self::headline($data), route('copilot.index')));
        }

        return $row;
    }

    /** Scheduled run: accounts that asked for it (daily every day, weekly on Mondays). @return int digests generated */
    public function runAll(?\Carbon\CarbonInterface $at = null): int
    {
        $at ??= now();
        $n = 0;
        foreach (CopilotSetting::whereIn('digest_frequency', ['daily', 'weekly'])->get() as $cfg) {
            if ($cfg->digest_frequency === 'weekly' && !$at->isMonday()) {
                continue;
            }
            if ($owner = User::find($cfg->user_id)) {
                $this->generate($owner, $cfg->digest_frequency);
                $n++;
            }
        }

        return $n;
    }

    public function history(int $userId, int $limit = 10): array
    {
        return DigestRow::where('user_id', $userId)->latest('id')->limit($limit)->get()->map(fn ($r) => ['id' => $r->id, 'period' => $r->period, 'created_at' => $r->created_at->toIso8601String(), 'data' => $r->data])->all();
    }
}
