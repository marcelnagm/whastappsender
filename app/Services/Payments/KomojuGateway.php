<?php

namespace App\Services\Payments;

use App\Models\Invoice;
use App\Models\PaymentGateway as GatewayConfig;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;

/** KOMOJU (Japan, https://doc.komoju.com): hosted session with cards, konbini, PayPay, Pay-easy and bank transfer. */
class KomojuGateway extends LocalGateway
{
    public function name(): string
    {
        return GatewayConfig::KOMOJU;
    }

    protected function defaultCurrencies(): array
    {
        return ['JPY'];
    }

    protected function api(): PendingRequest
    {
        return $this->http()->baseUrl('https://komoju.com/api/v1')->withBasicAuth((string) $this->config->access_token, '');
    }

    /** Internal cents per smallest unit of the currency: KOMOJU counts yen as yen, dollars as cents. */
    private function unit(string $currency): int
    {
        return in_array(strtoupper($currency), ['JPY', 'KRW'], true) ? 100 : 1;
    }

    protected function create(Invoice $invoice, PayRequest $request): array
    {
        $cur = strtoupper($invoice->currency);
        $response = $this->api()->post('/sessions', [
            'amount' => intdiv((int) $invoice->amount_cents, $this->unit($cur)),
            'currency' => $cur,
            'return_url' => $this->back($invoice),
            'email' => $request->email,
            'default_locale' => $this->lang() === 'ja' ? 'ja' : 'en',
            'payment_data' => ['external_order_num' => $this->ref($invoice)],
            'metadata' => ['invoice' => (string) $invoice->number],
        ]);
        $this->check($response, 'komoju session');

        if (!$response->json('session_url')) {
            throw new GatewayException(__('Could not reach the payment provider. Try again in a moment.'));
        }

        return ['id' => (string) $response->json('id'), 'url' => (string) $response->json('session_url')];
    }

    protected function fetch(string $id, string $type): ?array
    {
        $isPayment = $type === 'payment.captured';
        $response = $this->api()->get(($isPayment ? '/payments/' : '/sessions/') . rawurlencode($id));
        if ($response->serverError() || $response->status() === 429) {
            return null;
        }
        if (!$response->successful()) {
            return [];
        }
        $cur = (string) $response->json('currency');

        return [
            'status' => $this->stateFrom($response->json('status'), ['captured', 'completed'], ['expired', 'cancelled', 'failed']),
            'gateway_id' => $isPayment ? ($response->json('session') ?: $id) : $id,
            'invoice_number' => $response->json('metadata.invoice'),
            'amount_cents' => $response->json('amount') !== null ? (int) $response->json('amount') * $this->unit($cur) : null,
            'currency' => $cur,
        ];
    }

    public function testConnection(): array
    {
        try {
            $response = $this->api()->get('/payments', ['per_page' => 1]);

            return $response->successful()
                ? ['ok' => true, 'account' => 'KOMOJU', 'error' => null]
                : ['ok' => false, 'account' => null, 'error' => (string) ($response->json('error.message') ?: 'HTTP ' . $response->status())];
        } catch (\Throwable $e) {
            return ['ok' => false, 'account' => null, 'error' => $e->getMessage()];
        }
    }

    /** X-Komoju-Signature = HMAC-SHA256(raw body, webhook secret). */
    public function verifyWebhook(Request $request): bool
    {
        $secret = (string) $this->config->webhook_secret;

        return $secret === '' || hash_equals(hash_hmac('sha256', $request->getContent(), $secret), (string) $request->header('X-Komoju-Signature'));
    }

    public function webhookEvents(Request $request): array
    {
        $id = (string) $request->input('data.id', '');

        return $request->input('type') === 'payment.captured' && $id !== '' ? [['type' => 'payment.captured', 'id' => $id]] : [];
    }
}
