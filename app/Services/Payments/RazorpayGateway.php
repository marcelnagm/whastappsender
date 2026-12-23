<?php

namespace App\Services\Payments;

use App\Models\Invoice;
use App\Models\PaymentGateway as GatewayConfig;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;

/** Razorpay (India, https://razorpay.com/docs/api/payments/payment-links/): a Payment Link per invoice. Key ID = public key, Key secret = secret. */
class RazorpayGateway extends LocalGateway
{
    public function name(): string
    {
        return GatewayConfig::RAZORPAY;
    }

    protected function defaultCurrencies(): array
    {
        return ['INR'];
    }

    protected function api(): PendingRequest
    {
        return $this->http()->baseUrl('https://api.razorpay.com/v1')->withBasicAuth((string) $this->config->public_key, (string) $this->config->access_token);
    }

    protected function create(Invoice $invoice, PayRequest $request): array
    {
        $response = $this->api()->post('/payment_links', [
            'amount' => (int) $invoice->amount_cents,       // paise
            'currency' => strtoupper($invoice->currency),
            'accept_partial' => false,
            'description' => mb_substr($this->description($invoice), 0, 2000),
            'reference_id' => (string) $invoice->number,
            'customer' => array_filter(['name' => $request->name, 'email' => $request->email]),
            'notify' => ['sms' => false, 'email' => false],
            'reminder_enable' => false,
            'callback_url' => $this->back($invoice),
            'callback_method' => 'get',
        ]);
        $this->check($response, 'razorpay payment link');

        if (!$response->json('short_url')) {
            throw new GatewayException(__('Could not reach the payment provider. Try again in a moment.'));
        }

        return ['id' => (string) $response->json('id'), 'url' => (string) $response->json('short_url')];
    }

    protected function fetch(string $id, string $type): ?array
    {
        $response = $this->api()->get('/payment_links/' . rawurlencode($id));
        if ($response->serverError() || $response->status() === 429) {
            return null;
        }
        if (!$response->successful()) {
            return [];
        }

        return [
            'status' => $this->stateFrom($response->json('status'), ['paid'], ['expired', 'cancelled']),
            'invoice_number' => $response->json('reference_id'),
            'amount_cents' => (int) $response->json('amount_paid') ?: null,
            'currency' => $response->json('currency'),
        ];
    }

    public function testConnection(): array
    {
        try {
            $response = $this->api()->get('/payment_links', ['count' => 1]);

            return $response->successful()
                ? ['ok' => true, 'account' => 'Razorpay', 'error' => null]
                : ['ok' => false, 'account' => null, 'error' => $response->json('error.description') ?: 'HTTP ' . $response->status()];
        } catch (\Throwable $e) {
            return ['ok' => false, 'account' => null, 'error' => $e->getMessage()];
        }
    }

    /** X-Razorpay-Signature = HMAC-SHA256(raw body, webhook secret). */
    public function verifyWebhook(Request $request): bool
    {
        $secret = (string) $this->config->webhook_secret;

        return $secret === '' || hash_equals(hash_hmac('sha256', $request->getContent(), $secret), (string) $request->header('X-Razorpay-Signature'));
    }

    public function webhookEvents(Request $request): array
    {
        $id = (string) $request->input('payload.payment_link.entity.id', '');

        return $request->input('event') === 'payment_link.paid' && $id !== '' ? [['type' => 'payment_link.paid', 'id' => $id]] : [];
    }
}
