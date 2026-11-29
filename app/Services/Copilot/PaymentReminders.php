<?php

namespace App\Services\Copilot;

use App\Models\Chat;
use App\Models\CommerceSetting;
use App\Models\CopilotSetting;
use App\Models\Deal;
use App\Models\User;
use App\Services\Channels\ContactLinks;
use App\Services\Pipeline\Renewals;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Conversational payment reminders: a subscription deal (won, billing cycle, renewal date) gets a message in the customer's own
 * chat before and after the renewal date, carrying the account's payment instructions (Pix copy-and-paste, payment link...). The
 * steps are days from the renewal date (default -2, 0, 3, 7). Only the latest due step is sent; older ones are marked skipped so a
 * late start never floods a customer. Marking the renewal as paid moves the date forward, which ends the cycle of reminders.
 * The CRM does not charge the account's customers itself: payment is made with the instructions and confirmed by a person.
 */
class PaymentReminders
{
    public function __construct(private ChatSender $sender)
    {
    }

    /** @return array{sent:int,skipped:int} */
    public function run(?Carbon $today = null, ?int $onlyUser = null): array
    {
        $r = ['sent' => 0, 'skipped' => 0];
        foreach (CommerceSetting::where('dunning_enabled', true)->when($onlyUser, fn ($q) => $q->where('user_id', $onlyUser))->get() as $cfg) {
            foreach ($this->runFor($cfg, $today) as $k => $v) {
                $r[$k] += $v;
            }
        }

        return $r;
    }

    public function runFor(CommerceSetting $cfg, ?Carbon $today = null): array
    {
        $r = ['sent' => 0, 'skipped' => 0];
        $today = ($today ?: now())->copy()->startOfDay();
        if ((CopilotSetting::for($cfg->user_id))->isQuietHour()) {
            return $r;
        }
        $days = $cfg->days();
        $first = min($days);
        $deals = Deal::where('user_id', $cfg->user_id)->where('status', 'won')->whereNotNull('billing_cycle')->whereNull('churned_at')->whereNotNull('renews_at')
            ->where('renews_at', '<=', $today->copy()->subDays($first)->toDateString())->with('contact')->orderBy('renews_at')->limit(200)->get();

        foreach ($deals as $deal) {
            $renews = Carbon::parse($deal->renews_at)->startOfDay();
            $due = array_values(array_filter($days, fn ($d) => $renews->copy()->addDays($d)->lte($today)));
            $sent = DB::table('dunning_notices')->where('deal_id', $deal->id)->where('renews_at', $renews->toDateString())->pluck('day')->map(fn ($d) => (int) $d)->all();
            $pending = array_values(array_diff($due, $sent));
            if (!$pending) {
                continue;
            }
            $step = max($pending);
            foreach (array_diff($pending, [$step]) as $old) {
                $this->note($deal, $renews, $old, 'skipped', null);
                $r['skipped']++;
            }
            $chat = $this->chatOf($deal);
            if (!$chat) {
                continue;
            }
            $res = $this->sender->send($chat, $this->message($deal, $cfg, $step, $renews), 'reminder');
            if (is_string($res)) {
                continue; // blocked now (opt-out, reply window): try again on the next run
            }
            $this->note($deal, $renews, $step, 'sent', $res->id);
            $r['sent']++;
        }

        return $r;
    }

    public function message(Deal $deal, CommerceSetting $cfg, int $day, Carbon $renews): string
    {
        $name = trim((string) ($deal->contact->name ?? ''));
        $first = explode(' ', $name)[0] ?? '';
        $amount = number_format((float) $deal->value, 2, ',', '.');
        $date = $renews->format('d/m/Y');
        $head = match (true) {
            $day < 0 => __('Hi :name! A friendly reminder: your payment for :deal (:amount) is due on :date.', ['name' => $first, 'deal' => $deal->title, 'amount' => $amount, 'date' => $date]),
            $day === 0 => __('Hi :name! Your payment for :deal (:amount) is due today (:date).', ['name' => $first, 'deal' => $deal->title, 'amount' => $amount, 'date' => $date]),
            $day < 7 => __('Hi :name! We have not received the payment for :deal (:amount), due on :date. Can we help?', ['name' => $first, 'deal' => $deal->title, 'amount' => $amount, 'date' => $date]),
            default => __('Hi :name! Your payment for :deal (:amount, due on :date) is still open. Reply here if you need a hand, otherwise please pay below to keep it active.', ['name' => $first, 'deal' => $deal->title, 'amount' => $amount, 'date' => $date]),
        };
        $how = trim((string) $cfg->payment_instructions);

        return trim($head . ($how !== '' ? "\n\n" . $how : '') . "\n\n" . __('If you have already paid, just reply "paid" and we will confirm.'));
    }

    /** The customer's chat: the one of the deal, else the most recent of the person (any linked channel). */
    private function chatOf(Deal $deal): ?Chat
    {
        $chat = $deal->chat_id ? Chat::with('instance')->where('user_id', $deal->user_id)->find($deal->chat_id) : null;
        if (!$chat && $deal->contact) {
            $chat = ContactLinks::chats($deal->contact)->first();
        }

        return $chat;
    }

    private function note(Deal $deal, Carbon $renews, int $day, string $status, ?int $messageId): void
    {
        DB::table('dunning_notices')->insertOrIgnore(['user_id' => $deal->user_id, 'deal_id' => $deal->id, 'renews_at' => $renews->toDateString(), 'day' => $day, 'status' => $status,
            'message_id' => $messageId, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** A person confirms the payment: the renewal date moves forward and the reminders for this cycle stop. */
    public function markPaid(Deal $deal): Deal
    {
        abort_if($deal->status !== 'won' || !$deal->billing_cycle, 422, __('Only subscription deals have renewals.'));
        app(Renewals::class)->renew($deal);

        return $deal->fresh();
    }

    /** What would be sent today, without sending (for the screen and the API). */
    public function upcoming(User $owner, ?Carbon $today = null): array
    {
        $cfg = CommerceSetting::for($owner->id);
        $today = ($today ?: now())->copy()->startOfDay();

        return app(Renewals::class)->upcoming($owner, 30, $today)->map(function (Deal $d) use ($cfg, $today) {
            $renews = Carbon::parse($d->renews_at)->startOfDay();

            return ['deal_id' => $d->id, 'title' => $d->title, 'value' => (float) $d->value, 'renews_at' => $renews->toDateString(), 'days_overdue' => (int) $renews->diffInDays($today, false),
                'next_message' => $this->message($d, $cfg, (int) $renews->diffInDays($today, false), $renews)];
        })->values()->all();
    }
}
