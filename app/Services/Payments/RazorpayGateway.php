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
            'amount' => $this->units((int) $invoice->amount_cents, $invoice->currency),   // smallest unit (paise)
            'currency' => strtoupper($invoice->currency),
            'accept_partial' => false,
            'description' => mb_substr($this->description($invoice), 0, 2000),
            // unique per link and at most 40 characters: a second attempt for the same invoice needs a new one
            'reference_id' => mb_substr((string) $invoice->number, 0, 33) . '-' . bin2hex(random_bytes(3)),
            'notes' => ['invoice' => (string) $invoice->number],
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
            'invoice_number' => $response->json('notes.invoice') ?: $response->json('reference_id'),
            'amount_cents' => $this->fromUnits((int) $response->json('amount_paid'), (string) $response->json('currency')) ?: null,
            'currency' => $response->json('currency'),
        ];
    }

    /** Our cents (1/100) → Razorpay's smallest unit: JPY has none, KWD/BHD/OMR have three (last digit 0). */
    private function units(int $cents, string $currency): int
    {
        return match (strtoupper($currency)) {
            'JPY' => (int) ceil($cents / 100),
            'KWD', 'BHD', 'OMR' => $cents * 10,
            default => $cents,
        };
    }

    private function fromUnits(int $units, string $currency): int
    {
        return match (strtoupper($currency)) {
            'JPY' => $units * 100,
            'KWD', 'BHD', 'OMR' => intdiv($units, 10),
            default => $units,
        };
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
