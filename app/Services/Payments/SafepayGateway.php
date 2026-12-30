<?php

namespace App\Services\Payments;

use App\Models\Invoice;
use App\Models\PaymentGateway as GatewayConfig;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * Safepay (Pakistan, https://getsafepay.com): a tracker, then the hosted checkout (cards, wallets, Raast). API key = public
 * key, secret = secret key, "shared secret" of the webhook = webhook secret (required: the signed notification is the proof).
 */
class SafepayGateway extends LocalGateway
{
    public function name(): string
    {
        return GatewayConfig::SAFEPAY;
    }

    protected function defaultCurrencies(): array
    {
        return ['PKR'];
    }

    private function environment(): string
    {
        return $this->sandbox() ? 'sandbox' : 'production';
    }

    private function init(float $amount, string $currency): \Illuminate\Http\Client\Response
    {
        $base = $this->sandbox() ? 'https://sandbox.api.getsafepay.com' : 'https://api.getsafepay.com';

        return Http::asJson()->acceptJson()->timeout(30)->post($base . '/order/v1/init', [
            'client' => (string) $this->config->public_key, 'amount' => $amount, 'currency' => $currency, 'environment' => $this->environment(),
        ]);
    }

    protected function create(Invoice $invoice, PayRequest $request): array
    {
        $response = $this->init((float) $this->majorString((int) $invoice->amount_cents, $invoice->currency), strtoupper($invoice->currency));
        $this->check($response, 'safepay init');

        $tracker = (string) $response->json('data.token');
        if ($tracker === '') {
            throw new GatewayException(__('Could not reach the payment provider. Try again in a moment.'));
        }
        $back = $this->back($invoice);
        $checkout = $this->sandbox() ? 'https://sandbox.api.getsafepay.com/components' : 'https://www.getsafepay.com/components';

        return ['id' => $tracker, 'url' => $checkout . '?' . http_build_query([
            'env' => $this->environment(), 'beacon' => $tracker, 'source' => 'custom',
            'order_id' => (string) $invoice->number, 'redirect_url' => $back, 'cancel_url' => $back, 'webhooks' => 'true',
        ])];
    }

    protected function fetch(string $id, string $type): ?array
    {
        return $this->remembered($id) ?? [];
    }

    public function testConnection(): array
    {
        try {
            $response = $this->init(1.0, 'PKR');

            return $response->successful() && $response->json('data.token')
                ? ['ok' => true, 'account' => 'Safepay', 'error' => null]
                : ['ok' => false, 'account' => null, 'error' => 'HTTP ' . $response->status()];
        } catch (\Throwable $e) {
            return ['ok' => false, 'account' => null, 'error' => $e->getMessage()];
        }
    }

    private function tracker(Request $request): string
    {
        return (string) $request->input('data.tracker', '');
    }

    /** X-SFPY-SIGNATURE = HMAC-SHA512(raw body, shared secret): covers the state and the amount, not only the tracker. */
    public function verifyWebhook(Request $request): bool
    {
        $secret = (string) $this->config->webhook_secret;

        return $secret !== '' && hash_equals(hash_hmac('sha512', $request->getContent(), $secret), strtolower((string) $request->header('X-SFPY-SIGNATURE')));
    }

    public function webhookEvents(Request $request): array
    {
        $id = $this->tracker($request);
        $amount = $request->input('data.amount');   // smallest unit of the currency
        $currency = strtoupper((string) $request->input('data.currency'));
        if ($id === '' || $request->input('type') !== 'payment.succeeded' || $request->input('data.state') !== 'TRACKER_ENDED'
            || !is_numeric($amount) || $currency === '') {
            return [];
        }
        $this->remember($id, ['status' => 'paid', 'amount_cents' => (int) $amount, 'currency' => $currency]);

        return [['type' => 'payment', 'id' => $id]];
    }
}
