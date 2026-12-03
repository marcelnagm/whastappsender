<?php

namespace App\Services\Copilot;

use App\Jobs\SendChatMessageJob;
use App\Models\AiSession;
use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\CopilotAction;
use App\Models\CopilotSetting;
use App\Models\Deal;
use App\Models\User;
use App\Services\AI\AiUsageLog;
use App\Services\AI\Llm\LlmClient;
use App\Services\AI\Llm\LlmException;
use App\Services\Billing\Entitlements;
use App\Services\Channels\ReplyWindow;
use App\Services\Chat\ChatMessageRecorder;
use App\Services\Forecast\DealForecast;
use App\Services\Insights\InsightGenerator;

/**
 * Autonomous follow-up: when a customer with a promising open deal has gone quiet after OUR last message, the AI agent drafts
 * a nudge and, inside the account's guard-rails, sends it (or leaves it for a person to approve, which is the default).
 *
 * Guard-rails, all checked in code and never left to the model: master switch and plan, quiet hours, daily cap, attempts in a
 * row without an answer, minimum chance to close, opt-out, channel reply window, deal/chat state, forbidden words and a
 * discount ceiling on what the model wrote. A draft that breaks a rule is stored as "blocked" with the reason.
 */
class AutoFollowup
{
    public function __construct(private LlmClient $llm, private InsightGenerator $agents, private DealForecast $forecast)
    {
    }

    /** @return array{drafted:int,sent:int,blocked:int,skipped:int} */
    public function run(?int $onlyUser = null): array
    {
        $r = ['drafted' => 0, 'sent' => 0, 'blocked' => 0, 'skipped' => 0];
        if (!config('copilot.followup.enabled')) {
            return $r;
        }
        $settings = CopilotSetting::where('followup_enabled', true)->when($onlyUser, fn ($q) => $q->where('user_id', $onlyUser))->get();
        foreach ($settings as $cfg) {
            $owner = User::find($cfg->user_id);
            if ($owner && $owner->active !== false) {
                foreach ($this->runFor($owner, $cfg) as $k => $v) {
                    $r[$k] += $v;
                }
            }
        }

        return $r;
    }

    /** @return array{drafted:int,sent:int,blocked:int,skipped:int} */
    public function runFor(User $owner, CopilotSetting $cfg): array
    {
        $r = ['drafted' => 0, 'sent' => 0, 'blocked' => 0, 'skipped' => 0];
        $ent = app(Entitlements::class);
        if (!$ent->can($owner, 'ai_auto_reply') || $cfg->isQuietHour() || !($profile = $this->agents->profileFor($owner))) {
            return $r;
        }

        $budget = min(config('copilot.followup.max_per_run'), $this->dailyLeft($owner, $cfg));
        if ($budget <= 0) {
            return $r;
        }

        $deals = Deal::where('user_id', $owner->id)->where('status', 'open')->whereNotNull('chat_id')->with(['contact:id,score,name,ignore_me,consent_status'])->orderBy('id')->limit(300)->get();
        $scores = $this->forecast->scoreMany($deals);

        foreach ($deals as $deal) {
            if ($budget <= 0) {
                break;
            }
            $chat = Chat::with('instance')->where('user_id', $owner->id)->find($deal->chat_id);
            if (!$chat || !$this->eligible($owner, $cfg, $chat, $deal, (int) ($scores[$deal->id]['score'] ?? 0))) {
                $r['skipped']++;
                continue;
            }
            if (!$ent->allows($owner, 'ai_replies_per_month')) {
                break;
            }

            try {
                $body = $this->draft($owner, $cfg, $profile, $chat, $deal, $scores[$deal->id]);
            } catch (LlmException $e) {
                $r['skipped']++;
                continue;
            }
            $budget--;
            $action = CopilotAction::create(['user_id' => $owner->id, 'chat_id' => $chat->id, 'deal_id' => $deal->id, 'body' => $body, 'status' => 'pending']);
            $r['drafted']++;

            if ($why = self::violation($body, $cfg)) {
                $action->update(['status' => 'blocked', 'reason' => $why, 'decided_at' => now()]);
                $r['blocked']++;
            } elseif (!$cfg->require_approval && $this->send($action, null)) {
                $r['sent']++;
            }
        }

        return $r;
    }

    public function dailyLeft(User $owner, CopilotSetting $cfg): int
    {
        $today = CopilotAction::where('user_id', $owner->id)->whereIn('status', ['sent', 'pending'])->where('created_at', '>=', now()->startOfDay())->count();

        return max(0, (int) $cfg->max_per_day - $today);
    }

    /** Every condition a chat has to meet before the agent may even draft. */
    public function eligible(User $owner, CopilotSetting $cfg, Chat $chat, Deal $deal, int $chance): bool
    {
        if ($chance < $cfg->min_chance || $chat->closed_at || ($chat->snoozed_until && $chat->snoozed_until->isFuture()) || !$chat->instance) {
            return false;
        }
        $c = $chat->contact_id ? \App\Models\Contact::find($chat->contact_id) : null;
        if ($c && ((int) $c->ignore_me === 1 || $c->consent_status === 'revoked')) {
            return false;
        }
        if (!ReplyWindow::isOpen($chat)) {
            return false;
        }
        if ($c && AiSession::where('contact_id', $c->id)->where('user_id', $owner->id)->where('human_handoff', true)->exists()) {
            return false;
        }

        // smart timing: wait for the hours when this customer usually writes (the run repeats every 15 minutes, so it is only postponed)
        if ($cfg->smart_timing && !app(SendTime::class)->isGoodNow((int) $owner->id, $chat->contact_id ? (int) $chat->contact_id : null)) {
            return false;
        }

        $lastIn = ChatMessage::where('chat_id', $chat->id)->where('from_me', false)->where('deleted', false)->max('message_timestamp');
        $lastOut = ChatMessage::where('chat_id', $chat->id)->where('from_me', true)->where('deleted', false)->max('message_timestamp');
        // only when WE spoke last and the customer has been quiet long enough: a waiting customer is for a person (or the AI auto-reply)
        if (!$lastOut || ($lastIn && $lastIn >= $lastOut) || \Carbon\Carbon::parse($lastOut)->gt(now()->subHours($cfg->min_silence_hours))) {
            return false;
        }
        if (CopilotAction::where('chat_id', $chat->id)->where('status', 'pending')->exists()) {
            return false;
        }
        $tries = CopilotAction::where('chat_id', $chat->id)->where('status', 'sent')->when($lastIn, fn ($q) => $q->where('decided_at', '>', $lastIn))->count();

        return $tries < $cfg->max_per_contact;
    }

    private function draft(User $owner, CopilotSetting $cfg, $profile, Chat $chat, Deal $deal, array $forecast): string
    {
        $msgs = ChatMessage::where('chat_id', $chat->id)->where('deleted', false)->whereNotNull('body')->where('body', '!=', '')->orderByDesc('id')->limit(15)->get()->reverse();
        $lines = $msgs->map(fn ($m) => ($m->from_me ? 'ATTENDANT' : 'CUSTOMER') . ': ' . mb_substr((string) $m->body, 0, 300))->implode("\n");
        $discount = (int) $cfg->max_discount_pct > 0 ? "You may mention a discount of at most {$cfg->max_discount_pct}%, and only if it helps." : 'Never mention discounts, promotions or prices that are not in the conversation.';
        $system = 'You write ONE short WhatsApp follow-up message (max 3 sentences, friendly, no emojis spam) to a customer who stopped answering, in the language of the conversation (Portuguese if unclear). '
            . "Use only facts from the conversation. Invent no prices, dates or promises. {$discount} Do not pressure. Reply with the message text only."
            . ($cfg->instructions ? "\nOwner's guidance: " . mb_substr($cfg->instructions, 0, 800) : '');
        $name = trim((string) ($deal->contact->name ?? $chat->name));
        $user = "Customer: {$name}. Deal: {$deal->title}. Next step by the rules: {$forecast['next']}.\nConversation:\n{$lines}";

        $r = $this->llm->chat($profile, $system, [['role' => 'user', 'content' => $user]]);
        AiUsageLog::record($owner->id, 'copilot_followup', $profile, $profile->provider, $profile->model, $r['tokens_in'] ?? null, $r['tokens_out'] ?? null);

        return trim($r['reply']);
    }

    /** Why a draft may not go out, or null when it respects the guard-rails. */
    public static function violation(string $body, CopilotSetting $cfg): ?string
    {
        $t = mb_strtolower($body);
        if (trim($body) === '') {
            return __('Empty draft');
        }
        if (mb_strlen($body) > 700) {
            return __('Draft is too long');
        }
        foreach ($cfg->forbidden() as $w) {
            if (str_contains($t, $w)) {
                return __('Contains a forbidden word: :w', ['w' => $w]);
            }
        }
        $max = (int) $cfg->max_discount_pct;
        preg_match_all('/(\d{1,3})(?:[.,]\d+)?\s?%/u', $body, $m);
        foreach ($m[1] as $pct) {
            if ((int) $pct > $max) {
                return $max > 0 ? __('Mentions a discount above :n%', ['n' => $max]) : __('Mentions a percentage or discount, which is not allowed');
            }
        }
        if ($max === 0 && preg_match('/\b(desconto|discount|descuento|promo[cç][aã]o|promoci[oó]n|promotion)\b/u', $t)) {
            return __('Mentions a percentage or discount, which is not allowed');
        }

        return null;
    }

    /** Sends an approved/allowed draft. Re-checks what may have changed since it was written. */
    public function send(CopilotAction $a, ?User $by): bool
    {
        $chat = Chat::with(['instance', 'contact'])->where('user_id', $a->user_id)->find($a->chat_id);
        $owner = User::find($a->user_id);
        $stop = fn (string $status, string $why) => tap(false, fn () => $a->update(['status' => $status, 'reason' => $why, 'decided_by' => $by?->id, 'decided_at' => now()]));

        if (!$chat || !$chat->instance || !$owner) {
            return $stop('expired', __('The conversation no longer exists'));
        }
        if (ChatMessage::where('chat_id', $chat->id)->where('from_me', false)->where('message_timestamp', '>', $a->created_at)->exists()) {
            return $stop('expired', __('The customer wrote in the meantime'));
        }
        if ($chat->contact && ((int) $chat->contact->ignore_me === 1 || $chat->contact->consent_status === 'revoked')) {
            return $stop('blocked', __('The customer opted out'));
        }
        if (!ReplyWindow::isOpen($chat)) {
            return $stop('expired', __('The channel reply window is closed'));
        }
        $ent = app(Entitlements::class);
        if (!$ent->can($owner, 'ai_auto_reply') || !$ent->allows($owner, 'ai_replies_per_month')) {
            return $stop('blocked', __('Your plan does not allow another AI message'));
        }

        $message = ChatMessage::create([
            'chat_id' => $chat->id, 'instance_id' => $chat->instance_id, 'user_id' => $chat->user_id, 'from_me' => true, 'sent_by' => $by?->id,
            'source' => 'copilot', 'type' => 'text', 'body' => $a->body, 'status' => 'pending', 'message_timestamp' => now(),
        ]);
        app(ChatMessageRecorder::class)->touchChat($chat, $message, true);
        SendChatMessageJob::dispatch($message->id)->onQueue('default');
        $ent->consume($owner, 'ai_replies');
        $a->update(['status' => 'sent', 'message_id' => $message->id, 'decided_by' => $by?->id, 'decided_at' => now()]);

        return true;
    }
}
