<?php

namespace App\Services\Receivables;

use App\Models\Charge;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Order;
use App\Models\ReceivableAccount;
use App\Models\User;
use App\Notifications\AutomationNotice;
use App\Services\Webhooks\OutboundWebhooks;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Charges the account's own customers (Pix, boleto or a page where they choose) with the account's own Asaas key, so the
 * money goes straight to the account and not through the platform. Paid notifications are never trusted as received: the
 * payment is read again from Asaas and its status and value are checked before an order or deal is marked as paid.
 * Written from Asaas' public documentation and tested with fakes only: try it in the Asaas sandbox first.
 */
class Receivables
{
    public const METHODS = ['pix', 'boleto', 'any'];

    public function account(int $ownerId): ?ReceivableAccount
    {
        return ReceivableAccount::where('user_id', $ownerId)->first();
    }

    private function base(ReceivableAccount $a): string
    {
        return $a->sandbox ? 'https://api-sandbox.asaas.com/v3' : 'https://api.asaas.com/v3';
    }

    private function http(ReceivableAccount $a): PendingRequest
    {
        return Http::baseUrl($this->base($a))->withHeaders(['access_token' => (string) $a->api_key, 'User-Agent' => 'SAMA-Envios'])->acceptJson()->asJson()->timeout(30);
    }

    public function webhookUrl(int $ownerId): string
    {
        return url('/api/webhooks/receivables/' . $ownerId);
    }

    /** Checks the key, stores it and tries to register the webhook; when that fails the person registers it by hand with the shown url and token. */
    public function connect(int $ownerId, string $apiKey, bool $sandbox): ReceivableAccount
    {
        $acc = ReceivableAccount::firstOrNew(['user_id' => $ownerId]);
        $acc->fill(['provider' => 'asaas', 'api_key' => $apiKey, 'sandbox' => $sandbox, 'status' => 'connected', 'last_error' => null]);
        $acc->webhook_token = $acc->webhook_token ?: Str::random(40);
        $res = $this->http($acc)->get('/finance/balance');
        if (!$res->successful()) {
            throw new \RuntimeException(__('The payment provider refused this key.') . ' (HTTP ' . $res->status() . ')');
        }
        $acc->save();
        try {
            $this->http($acc)->post('/webhooks', ['name' => 'SAMA', 'url' => $this->webhookUrl($ownerId), 'email' => User::find($ownerId)?->email, 'enabled' => true, 'interrupted' => false,
                'apiVersion' => 3, 'authToken' => $acc->webhook_token, 'sendType' => 'SEQUENTIALLY',
                'events' => ['PAYMENT_CONFIRMED', 'PAYMENT_RECEIVED', 'PAYMENT_OVERDUE', 'PAYMENT_DELETED', 'PAYMENT_REFUNDED']]);
        } catch (\Throwable $e) {
            report($e);
        }

        return $acc;
    }

    public function disconnect(int $ownerId): void
    {
        ReceivableAccount::where('user_id', $ownerId)->delete();
    }

    private function customerId(ReceivableAccount $a, Contact $c, ?string $document): string
    {
        $email = $c->email ?: null;
        $res = $this->http($a)->post('/customers', array_filter(['name' => $c->name ?: 'Customer', 'email' => $email, 'mobilePhone' => preg_replace('/\D+/', '', (string) $c->contact),
            'cpfCnpj' => $document ? preg_replace('/\D+/', '', $document) : null, 'externalReference' => 'sama-' . $c->id]));
        abort_if(!$res->successful() || !$res->json('id'), 422, __('Could not register the payer at the payment provider. Check the CPF/CNPJ and try again.') . ' ' . ($res->json('errors.0.description') ?? ''));

        return (string) $res->json('id');
    }

    /**
     * @param array{method?:string,due_days?:int,description?:string,document?:string,amount?:float|int|string} $opt
     */
    public function charge(int $ownerId, Contact $contact, float $amount, array $opt = [], ?Order $order = null, ?Deal $deal = null): Charge
    {
        $acc = $this->account($ownerId);
        abort_if(!$acc, 422, __('Connect your payment provider first.'));
        $method = in_array($opt['method'] ?? 'any', self::METHODS, true) ? ($opt['method'] ?? 'any') : 'any';
        abort_if($amount < 5 || $amount > 1000000, 422, __('The amount must be between :a and :b.', ['a' => '5.00', 'b' => '1,000,000.00']));
        $days = max(1, min(60, (int) ($opt['due_days'] ?? ($method === 'boleto' ? 3 : 1))));
        $due = now('America/Sao_Paulo')->addDays($days);
        $desc = mb_substr((string) ($opt['description'] ?? ($order ? __('Order #:n', ['n' => $order->number]) : __('Payment'))), 0, 200);

        $c = Charge::create(['user_id' => $ownerId, 'token' => Str::lower(Str::random(40)), 'order_id' => $order?->id, 'deal_id' => $deal?->id ?? $order?->deal_id, 'contact_id' => $contact->id,
            'method' => $method, 'amount' => round($amount, 2), 'description' => $desc, 'due_date' => $due->toDateString(), 'status' => 'pending']);
        try {
            $customer = $this->customerId($acc, $contact, $opt['document'] ?? null);
            $res = $this->http($acc)->post('/payments', ['customer' => $customer, 'billingType' => ['pix' => 'PIX', 'boleto' => 'BOLETO', 'any' => 'UNDEFINED'][$method], 'value' => round($amount, 2),
                'dueDate' => $due->format('Y-m-d'), 'description' => $desc, 'externalReference' => $c->token]);
            abort_if(!$res->successful() || !$res->json('id'), 422, __('The payment provider refused the charge.') . ' ' . ($res->json('errors.0.description') ?? ''));
            $c->fill(['provider_id' => $res->json('id'), 'invoice_url' => $res->json('invoiceUrl'), 'boleto_url' => $res->json('bankSlipUrl')])->save();
            if ($method === 'pix') {
                $q = $this->http($acc)->get('/payments/' . $c->provider_id . '/pixQrCode');
                $c->fill(['pix_payload' => $q->json('payload'), 'pix_qr' => $q->json('encodedImage')])->save();
            } elseif ($method === 'boleto') {
                $c->boleto_line = $this->http($acc)->get('/payments/' . $c->provider_id . '/identificationField')->json('identificationField');
                $c->save();
            }
        } catch (\Throwable $e) {
            $c->delete();
            throw $e;
        }

        return $c->fresh();
    }

    /** Pix copy-and-paste, boleto line or the provider page, as a message the customer can use. */
    public function message(Charge $c): string
    {
        $t = __('Payment of :v (:d), due :due.', ['v' => number_format((float) $c->amount, 2, ',', '.'), 'd' => $c->description, 'due' => $c->due_date->format('d/m/Y')]);
        if ($c->pix_payload) {
            $t .= "\n\n" . __('Pix copy and paste:') . "\n" . $c->pix_payload;
        }
        if ($c->boleto_line) {
            $t .= "\n\n" . __('Boleto line:') . "\n" . $c->boleto_line . ($c->boleto_url ? "\n" . $c->boleto_url : '');
        }
        if (!$c->pix_payload && !$c->boleto_line && $c->invoice_url) {
            $t .= "\n\n" . __('Pay here:') . ' ' . $c->invoice_url;
        }

        return $t;
    }

    /** @return array{sent:bool,reason:?string} */
    public function send(Charge $c, ?int $by = null): array
    {
        $contact = $c->contact_id ? Contact::find($c->contact_id) : null;
        $chat = $contact ? \App\Services\Channels\ContactLinks::chats($contact)->first() : null;
        if (!$chat) {
            return ['sent' => false, 'reason' => __('No conversation with this customer.')];
        }
        $r = app(\App\Services\Copilot\ChatSender::class)->send($chat, $this->message($c), 'charge', $by);

        return ['sent' => !is_string($r), 'reason' => is_string($r) ? $r : null];
    }

    public function cancel(Charge $c): Charge
    {
        abort_if($c->status === 'paid', 422, __('A paid charge cannot be cancelled.'));
        if ($c->provider_id && ($acc = $this->account((int) $c->user_id))) {
            try {
                $this->http($acc)->delete('/payments/' . $c->provider_id);
            } catch (\Throwable $e) {
                report($e);
            }
        }
        $c->update(['status' => 'cancelled']);

        return $c;
    }

    /** Provider event: re-read the payment and apply what it really says. */
    public function handle(ReceivableAccount $acc, array $event): bool
    {
        $pid = (string) ($event['payment']['id'] ?? '');
        $c = $pid ? Charge::where('user_id', $acc->user_id)->where('provider_id', $pid)->first() : null;
        if (!$c) {
            return false;
        }
        $res = $this->http($acc)->get('/payments/' . $pid);
        if (!$res->successful()) {
            return false;
        }
        $status = (string) $res->json('status');
        $value = (float) $res->json('value');
        if (in_array($status, ['RECEIVED', 'CONFIRMED', 'RECEIVED_IN_CASH'], true)) {
            if ($value + 0.001 < (float) $c->amount) {
                return false; // paid less than asked
            }
            $this->markPaid($c);
        } elseif ($status === 'OVERDUE' && $c->status === 'pending') {
            $c->update(['status' => 'overdue']);
            app(OutboundWebhooks::class)->emit('payment.overdue', (int) $c->user_id, ['extra' => ['payment' => $this->row($c)]]);
        } elseif (in_array($status, ['REFUNDED', 'REFUND_REQUESTED'], true)) {
            $c->update(['status' => 'refunded']);
        } elseif ($status === 'DELETED') {
            $c->update(['status' => 'cancelled']);
        }

        return true;
    }

    public function markPaid(Charge $c): Charge
    {
        if ($c->status === 'paid') {
            return $c;
        }
        $c->update(['status' => 'paid', 'paid_at' => now()]);
        if ($c->order_id && ($o = Order::find($c->order_id))) {
            app(\App\Services\Catalog\Catalog::class)->setStatus($o, 'paid'); // closes its deal as won
        } elseif ($c->deal_id && ($d = Deal::find($c->deal_id)) && $d->status === 'open') {
            app(\App\Services\Copilot\ChatCheckout::class)->confirmPayment($d);
        }
        User::find($c->user_id)?->notify(new AutomationNotice(__('Payment received: :v (:d)', ['v' => number_format((float) $c->amount, 2), 'd' => $c->description]), route('salesops.index', 'payments')));
        app(OutboundWebhooks::class)->emit('payment.received', (int) $c->user_id, ['extra' => ['payment' => $this->row($c)]]);

        return $c;
    }

    public function row(Charge $c): array
    {
        return ['id' => $c->id, 'order_id' => $c->order_id, 'deal_id' => $c->deal_id, 'contact_id' => $c->contact_id, 'method' => $c->method, 'amount' => (float) $c->amount, 'description' => $c->description,
            'due_date' => $c->due_date->toDateString(), 'status' => $c->status, 'invoice_url' => $c->invoice_url, 'boleto_url' => $c->boleto_url, 'boleto_line' => $c->boleto_line, 'pix_payload' => $c->pix_payload,
            'paid_at' => optional($c->paid_at)->toIso8601String()];
    }

    /** Reminders before / on / after the due date, with the offsets the account already uses for renewals. Returns how many were sent. */
    public function remind(?\Carbon\Carbon $today = null): int
    {
        $today = ($today ?? now('America/Sao_Paulo'))->copy()->startOfDay();
        $sent = 0;
        foreach (Charge::whereIn('status', ['pending', 'overdue'])->where('due_date', '>=', $today->copy()->subDays(30))->limit(500)->get() as $c) {
            $cfg = \App\Models\CommerceSetting::for((int) $c->user_id);
            if (!$cfg->dunning_enabled) {
                continue;
            }
            $offset = (int) $c->due_date->copy()->startOfDay()->diffInDays($today, false); // negative before the due date
            $done = (array) $c->reminders;
            if (!in_array($offset, $cfg->days(), true) || in_array($offset, $done, true)) {
                continue;
            }
            $r = $this->send($c);
            if ($r['sent']) {
                $c->update(['reminders' => array_values(array_merge($done, [$offset]))]);
                $sent++;
            }
        }

        return $sent;
    }
}
