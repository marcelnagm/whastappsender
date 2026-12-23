<?php

namespace App\Services\Payments;

use App\Models\Invoice;
use App\Models\PaymentGateway as GatewayConfig;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** YooKassa (Russia, https://yookassa.ru/developers/api): shop ID = public key, secret key = secret. Hosted confirmation page. */
class YooKassaGateway extends LocalGateway
{
    public function name(): string
    {
        return GatewayConfig::YOOKASSA;
    }

    protected function defaultCurrencies(): array
    {
        return ['RUB'];
    }

    protected function api(): PendingRequest
    {
        return $this->http()->baseUrl('https://api.yookassa.ru/v3')->withBasicAuth((string) $this->config->public_key, (string) $this->config->access_token);
    }

    protected function create(Invoice $invoice, PayRequest $request): array
    {
        $response = $this->api()->withHeaders(['Idempotence-Key' => (string) Str::uuid()])->post('/payments', [
            'amount' => ['value' => $this->majorString((int) $invoice->amount_cents, $invoice->currency), 'currency' => strtoupper($invoice->currency)],
            'capture' => true,
            'confirmation' => ['type' => 'redirect', 'return_url' => $this->back($invoice)],
            'description' => mb_substr($this->description($invoice), 0, 128),
            'metadata' => ['invoice' => (string) $invoice->number],
        ]);
        $this->check($response, 'yookassa payment');

        if (!$response->json('confirmation.confirmation_url')) {
            throw new GatewayException(__('Could not reach the payment provider. Try again in a moment.'));
        }

        return ['id' => (string) $response->json('id'), 'url' => (string) $response->json('confirmation.confirmation_url')];
    }

    protected function fetch(string $id, string $type): ?array
    {
        $response = $this->api()->get('/payments/' . rawurlencode($id));
        if ($response->serverError() || $response->status() === 429) {
            return null;
        }
        if (!$response->successful()) {
            return [];
        }

        return [
            'status' => $this->stateFrom($response->json('status'), ['succeeded'], ['canceled']),
            'invoice_number' => $response->json('metadata.invoice'),
            'amount_cents' => $this->fromMajor($response->json('amount.value'), (string) $response->json('amount.currency')),
            'currency' => $response->json('amount.currency'),
        ];
    }

    public function testConnection(): array
    {
        try {
            $response = $this->api()->get('/me');

            return $response->successful()
                ? ['ok' => true, 'account' => 'YooKassa #' . $response->json('account_id'), 'error' => null]
                : ['ok' => false, 'account' => null, 'error' => $response->json('description') ?: 'HTTP ' . $response->status()];
        } catch (\Throwable $e) {
            return ['ok' => false, 'account' => null, 'error' => $e->getMessage()];
        }
    }

    public function webhookEvents(Request $request): array
    {
        $id = (string) $request->input('object.id', '');

        return $request->input('event') === 'payment.succeeded' && $id !== '' ? [['type' => 'payment.succeeded', 'id' => $id]] : [];
    }
}
