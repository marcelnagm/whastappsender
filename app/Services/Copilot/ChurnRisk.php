<?php

namespace App\Services\Copilot;

use App\Models\ChatSummary;
use App\Models\Contact;
use App\Models\Deal;
use Illuminate\Support\Facades\DB;

/**
 * Risk (0-100) that a customer drifts away, with the reason of every point. It compares the silence of the person today with
 * THEIR OWN usual rhythm (median gap between their messages), looks at unanswered attempts of ours, renewals that are due or
 * overdue, the sentiment of the last summary and how their engagement score compares. Customers without enough history are
 * not scored (null) rather than guessed.
 */
class ChurnRisk
{
    public const MIN_MESSAGES = 3;

    public static function level(?int $risk): ?string
    {
        return $risk === null ? null : ($risk >= 60 ? 'high' : ($risk >= 30 ? 'medium' : 'low'));
    }

    /** @return array{risk:?int,level:?string,reasons:array<int,array{delta:int,text:string}>} */
    public function calculate(Contact $contact): array
    {
        if ((int) $contact->ignore_me === 1 || $contact->consent_status === 'revoked') {
            return ['risk' => null, 'level' => null, 'reasons' => []];
        }
        $ids = \App\Services\Channels\ContactLinks::group($contact)->pluck('id')->all();
        $since = now()->subDays((int) config('contacts.score.window_days'));
        $in = DB::table('chat_messages')->join('chats', 'chats.id', '=', 'chat_messages.chat_id')->whereIn('chats.contact_id', $ids)
            ->where('chat_messages.from_me', false)->where('chat_messages.message_timestamp', '>=', $since)->orderBy('chat_messages.message_timestamp')
            ->pluck('chat_messages.message_timestamp')->map(fn ($t) => strtotime($t))->all();

        $renewal = Deal::where('contact_id', $contact->id)->where('status', 'won')->whereNotNull('renews_at')->whereNull('churned_at')->orderBy('renews_at')->first();
        if (count($in) < self::MIN_MESSAGES && !$renewal) {
            return ['risk' => null, 'level' => null, 'reasons' => []];
        }

        $reasons = [];
        $add = function (int $d, string $t) use (&$reasons) {
            $reasons[] = ['delta' => $d, 'text' => $t];
        };

        if (count($in) >= self::MIN_MESSAGES) {
            $gaps = [];
            for ($i = 1; $i < count($in); $i++) {
                $gaps[] = max(3600, $in[$i] - $in[$i - 1]);
            }
            sort($gaps);
            $median = $gaps[intdiv(count($gaps), 2)] / 86400;
            $silent = (now()->timestamp - end($in)) / 86400;
            $ratio = $silent / max(0.5, $median);
            if ($silent < 2) {
                $add(0, '');
            } elseif ($ratio >= 4) {
                $add(45, __('Silent for :d days, much longer than their usual rhythm', ['d' => (int) $silent]));
            } elseif ($ratio >= 2.5) {
                $add(30, __('Silent for :d days, longer than their usual rhythm', ['d' => (int) $silent]));
            } elseif ($ratio >= 1.5) {
                $add(12, __('Slower than their usual rhythm'));
            }
        }

        // our attempts after their last message
        $lastIn = $in ? end($in) : 0;
        $tries = DB::table('chat_messages')->join('chats', 'chats.id', '=', 'chat_messages.chat_id')->whereIn('chats.contact_id', $ids)
            ->where('chat_messages.from_me', true)->where('chat_messages.message_timestamp', '>', date('Y-m-d H:i:s', $lastIn))->count();
        if ($tries >= 2) {
            $add(15, __('Unanswered messages from us: :n', ['n' => $tries]));
        }

        if ($renewal && $renewal->renews_at) {
            if ($renewal->renews_at->lt(now()->startOfDay())) {
                $add(25, __('Renewal is overdue'));
            } elseif ($renewal->renews_at->lte(now()->addDays(14))) {
                $add(8, __('Renewal due in the next 14 days'));
            }
        }

        $negative = ChatSummary::whereIn('chat_id', DB::table('chats')->whereIn('contact_id', $ids)->pluck('id'))->where('sentiment', 'negative')->exists();
        if ($negative) {
            $add(15, __('The last conversation summary shows negative sentiment'));
        }

        if ($contact->score !== null) {
            if ($contact->score >= 70) {
                $add(-10, __('High engagement score'));
            } elseif ($contact->score <= 20) {
                $add(8, __('Low engagement score'));
            }
        }

        $reasons = array_values(array_filter($reasons, fn ($r) => $r['text'] !== ''));
        $risk = (int) max(0, min(100, array_sum(array_column($reasons, 'delta'))));

        return ['risk' => $risk, 'level' => self::level($risk), 'reasons' => $reasons];
    }

    public function refresh(Contact $contact): array
    {
        $r = $this->calculate($contact);
        Contact::where('id', $contact->id)->update(['churn_risk' => $r['risk'], 'churn_reasons' => json_encode($r['reasons']), 'churn_updated_at' => now()]);

        return $r;
    }

    /** Recalculates the contacts whose risk is missing or older than $hours. @return int updated */
    public function refreshDue(?int $userId = null, int $limit = 500, int $hours = 12): int
    {
        $n = 0;
        Contact::when($userId, fn ($q) => $q->where('user_id', $userId))->where(fn ($q) => $q->whereNull('churn_updated_at')->orWhere('churn_updated_at', '<', now()->subHours($hours)))
            ->whereExists(fn ($e) => $e->select(DB::raw(1))->from('chats')->whereColumn('chats.contact_id', 'contacts.id'))
            ->orderByRaw('churn_updated_at IS NOT NULL')->orderBy('churn_updated_at')->limit($limit)->get()->each(function (Contact $c) use (&$n) {
                $this->refresh($c);
                $n++;
            });

        return $n;
    }
}
