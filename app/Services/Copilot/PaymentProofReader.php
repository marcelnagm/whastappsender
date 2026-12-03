<?php

namespace App\Services\Copilot;

use App\Models\AiProfile;
use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\Deal;
use App\Models\PaymentProof;
use App\Models\User;
use App\Notifications\AutomationNotice;
use App\Services\AI\AiUsageLog;
use App\Services\AI\Llm\LlmClient;
use App\Services\AI\Llm\LlmException;
use App\Services\Chat\EvolutionChatClient;
use Illuminate\Support\Facades\Storage;

/**
 * A customer sends a picture of a transfer or Pix receipt: a vision model reads amount, date, payer, bank and reference, and the amount is
 * compared with the customer's open deals and renewals due. The result is a SUGGESTION for a person (confirm or dismiss): nothing is marked
 * as paid by itself, because an image can be edited or old, and only the bank statement proves a payment.
 */
class PaymentProofReader
{
    public function __construct(private LlmClient $llm)
    {
    }

    public function profileFor(User $owner): ?AiProfile
    {
        return AiProfile::where('user_id', $owner->id)->where('enabled', true)->orderBy('id')->get()->first(function (AiProfile $p) {
            $cfg = $p->providerConfig();

            return LlmClient::canSee($p) && (trim((string) $p->api_key) !== '' || (!empty($cfg['key_env']) && trim((string) env($cfg['key_env'])) !== ''));
        });
    }

    /** @throws LlmException */
    public function read(ChatMessage $message, User $owner, bool $force = false): PaymentProof
    {
        if ($message->type !== 'image' || $message->from_me) {
            throw new LlmException(__('Only images sent by the customer can be read as payment proof.'));
        }
        $old = PaymentProof::where('message_id', $message->id)->first();
        if ($old && !$force) {
            return $old;
        }
        if ($old && $old->status !== 'pending') {
            throw new LlmException(__('This proof was already decided.'));
        }
        if (!($profile = $this->profileFor($owner))) {
            throw new LlmException(__('Turn on an AI agent on Groq or OpenAI (with its API key) to read payment proofs.'));
        }
        [$binary, $mime] = $this->binary($message);
        if (strlen($binary) > (int) config('copilot.proof.max_mb', 8) * 1048576) {
            throw new LlmException(__('The image is too large to read.'));
        }

        $text = $this->llm->vision($profile, $binary, $mime, 'This image may be a bank transfer or Pix payment receipt. Answer ONLY with JSON: '
            . '{"is_payment_proof":true|false,"amount":number or null,"currency":"BRL|USD|EUR|...|null","date":"as printed or null","payer":"name or null","bank":"name or null","reference":"transaction id or null","confidence":"high|medium|low"}. '
            . 'is_payment_proof is false for anything that is not a payment receipt (photos, documents, screenshots of chats). Read only what is printed; never guess a value.');
        AiUsageLog::record($owner->id, 'copilot_proof', $profile, $profile->provider, $profile->model, null, null);

        $p = self::parse($text);
        if (!$p) {
            throw new LlmException(__('The AI agent could not read this image.'));
        }
        $chat = Chat::findOrFail($message->chat_id);
        [$deal, $match] = $p['is_proof'] ? $this->match($chat, $p['amount']) : [null, 'none'];

        $row = PaymentProof::updateOrCreate(['message_id' => $message->id], $p + ['user_id' => $owner->id, 'chat_id' => $chat->id, 'deal_id' => $deal?->id, 'match' => $match, 'status' => 'pending']);
        if ($row->wasRecentlyCreated && $p['is_proof']) {
            $this->notify($chat, $row, $deal);
        }

        return $row;
    }

    /** @return ?array{is_proof:bool,amount:?float,currency:?string,paid_on:?string,payer:?string,bank:?string,reference:?string,confidence:?string} */
    public static function parse(string $reply): ?array
    {
        if (!preg_match('/\{.*\}/s', $reply, $m) || !is_array($j = json_decode($m[0], true)) || !array_key_exists('is_payment_proof', $j)) {
            return null;
        }
        $str = fn ($v, $n) => is_string($v) && trim($v) !== '' && strtolower(trim($v)) !== 'null' ? mb_substr(trim($v), 0, $n) : null;
        $amount = $j['amount'] ?? null;
        if (is_string($amount)) {   // "1.234,56" or "1,234.56"
            $c = preg_replace('/[^\d.,]/', '', $amount);
            $c = preg_match('/,\d{1,2}$/', $c) ? str_replace(',', '.', str_replace('.', '', $c)) : str_replace(',', '', $c);
            $amount = is_numeric($c) ? (float) $c : null;
        }
        $amount = is_numeric($amount) && (float) $amount > 0 ? round((float) $amount, 2) : null;
        $conf = is_string($j['confidence'] ?? null) ? strtolower(trim($j['confidence'])) : null;
        $is = filter_var($j['is_payment_proof'], FILTER_VALIDATE_BOOLEAN) && $amount !== null;   // a receipt without a readable amount proves nothing

        return ['is_proof' => $is, 'amount' => $amount, 'currency' => $str($j['currency'] ?? null, 8), 'paid_on' => $str($j['date'] ?? null, 40), 'payer' => $str($j['payer'] ?? null, 120),
            'bank' => $str($j['bank'] ?? null, 80), 'reference' => $str($j['reference'] ?? null, 120), 'confidence' => in_array($conf, ['high', 'medium', 'low'], true) ? $conf : null];
    }

    /** The customer's open deals, and subscriptions whose renewal is due within a week, with the same amount (±0.01). @return array{0:?Deal,1:string} */
    public function match(Chat $chat, ?float $amount): array
    {
        if (!$chat->contact_id || $amount === null) {
            return [null, 'none'];
        }
        $cands = Deal::where('user_id', $chat->user_id)->where('contact_id', $chat->contact_id)
            ->where(fn ($q) => $q->where('status', 'open')->orWhere(fn ($r) => $r->where('status', 'won')->whereNotNull('billing_cycle')->where('renews_at', '<=', now()->addDays(7)->toDateString())))
            ->get()->filter(fn ($d) => abs((float) $d->value - $amount) < 0.011)->values();

        return $cands->count() === 1 ? [$cands->first(), 'exact'] : [null, $cands->count() > 1 ? 'multiple' : 'none'];
    }

    /** A person decides. Confirming closes the order (open deal) or renews the subscription; dismissing only records the decision. */
    public function review(PaymentProof $proof, User $by, string $action): PaymentProof
    {
        abort_unless($proof->status === 'pending', 422, __('This proof was already decided.'));
        if ($action === 'confirm') {
            $deal = $proof->deal_id ? Deal::where('user_id', $proof->user_id)->find($proof->deal_id) : null;
            abort_unless($deal, 422, __('No deal matches this proof: confirm the payment on the deal itself.'));
            $deal->status === 'open' ? app(ChatCheckout::class)->confirmPayment($deal) : app(PaymentReminders::class)->markPaid($deal);
        }
        $proof->update(['status' => $action === 'confirm' ? 'confirmed' : 'dismissed', 'decided_at' => now(), 'decided_by' => $by->id]);

        return $proof->fresh();
    }

    /** @return array<int,array<string,mixed>> */
    public function list(int $userId, string $status = 'pending', int $limit = 50): array
    {
        $rows = PaymentProof::where('user_id', $userId)->where('is_proof', true)->when($status !== 'all', fn ($q) => $q->where('status', $status))->latest('id')->limit($limit)->get();
        $names = Chat::whereIn('id', $rows->pluck('chat_id'))->get()->keyBy('id');
        $deals = Deal::whereIn('id', $rows->pluck('deal_id')->filter())->pluck('title', 'id');

        return $rows->map(fn ($r) => $this->present($r) + ['customer' => $names[$r->chat_id]?->displayName(), 'deal_title' => $deals[$r->deal_id] ?? null])->all();
    }

    public function present(PaymentProof $r): array
    {
        return ['id' => $r->id, 'chat_id' => $r->chat_id, 'message_id' => $r->message_id, 'is_proof' => (bool) $r->is_proof, 'amount' => $r->amount, 'currency' => $r->currency, 'paid_on' => $r->paid_on,
            'payer' => $r->payer, 'bank' => $r->bank, 'reference' => $r->reference, 'confidence' => $r->confidence, 'deal_id' => $r->deal_id, 'match' => $r->match, 'status' => $r->status];
    }

    private function notify(Chat $chat, PaymentProof $p, ?Deal $deal): void
    {
        $to = ($chat->assigned_to ? User::find($chat->assigned_to) : null) ?: User::find($chat->user_id);
        $to?->notify(new AutomationNotice(__('Payment proof from :name: :v', ['name' => $chat->displayName(), 'v' => number_format((float) $p->amount, 2, ',', '.')])
            . ($deal ? ' · ' . __('matches ":t"', ['t' => $deal->title]) : ''), route('chat.index', ['chat' => $chat->id])));
    }

    /** @return array{0:string,1:string} binary and mime */
    private function binary(ChatMessage $m): array
    {
        $mime = strtolower(explode(';', (string) ($m->mimetype ?: 'image/jpeg'))[0]);
        if ($m->media_path && Storage::exists($m->media_path)) {
            return [(string) Storage::get($m->media_path), $mime];
        }
        $m->loadMissing('instance');
        if (!$m->message_id || !$m->instance || !$m->instance->isWhatsapp()) {
            throw new LlmException(__('The image file is not available.'));
        }
        try {
            $data = app(EvolutionChatClient::class)->mediaBase64($m->instance->instance_name, $m->message_id);
        } catch (\Throwable $e) {
            throw new LlmException(__('The image file is not available.'));
        }
        $bin = base64_decode((string) preg_replace('/^data:[^;]+;base64,/', '', (string) ($data['base64'] ?? '')), true);
        if ($bin === false || $bin === '') {
            throw new LlmException(__('The image file is not available.'));
        }
        $mime = strtolower(explode(';', (string) ($data['mimetype'] ?? $mime))[0]);
        $ext = str_contains($mime, 'png') ? 'png' : (str_contains($mime, 'webp') ? 'webp' : 'jpg');
        $path = config('chat.media_path', 'chat-media') . '/' . $m->instance_id . '/' . $m->id . '.' . $ext;
        Storage::put($path, $bin);
        $m->update(['media_path' => $path, 'mimetype' => $mime]);

        return [$bin, $mime];
    }
}
