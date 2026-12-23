<?php

namespace App\Services\Payments;

use App\Models\Invoice;
use App\Models\PaymentGateway as GatewayConfig;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;

/** Xendit (Indonesia, https://docs.xendit.co/docs/invoice): hosted invoice with QRIS, virtual accounts, e-wallets (OVO, DANA, GoPay), cards. */
class XenditGateway extends LocalGateway
{
    public function name(): string
    {
        return GatewayConfig::XENDIT;
    }

    protected function defaultCurrencies(): array
    {
        return ['IDR'];
    }

    protected function api(): PendingRequest
    {
        return $this->http()->baseUrl('https://api.xendit.co')->withBasicAuth((string) $this->config->access_token, '');
    }

    protected function create(Invoice $invoice, PayRequest $request): array
    {
        $cur = strtoupper($invoice->currency);
        $back = $this->back($invoice);
        $response = $this->api()->post('/v2/invoices', [
            'external_id' => $this->ref($invoice),
            'amount' => $this->major((int) $invoice->amount_cents, $cur),
            'currency' => $cur,
            'payer_email' => $request->email,
            'description' => mb_substr($this->description($invoice), 0, 255),
            'success_redirect_url' => $back,
            'failure_redirect_url' => $back,
            'invoice_duration' => 604800,
            'metadata' => ['invoice' => (string) $invoice->number],
        ]);
        $this->check($response, 'xendit invoice');

        if (!$response->json('invoice_url')) {
            throw new GatewayException(__('Could not reach the payment provider. Try again in a moment.'));
        }

        return ['id' => (string) $response->json('id'), 'url' => (string) $response->json('invoice_url')];
    }

    protected function fetch(string $id, string $type): ?array
    {
        $response = $this->api()->get('/v2/invoices/' . rawurlencode($id));
        if ($response->serverError() || $response->status() === 429) {
            return null;
        }
        if (!$response->successful()) {
            return [];
        }
        $cur = (string) $response->json('currency');

        return [
            'status' => $this->stateFrom($response->json('status'), ['PAID', 'SETTLED'], ['EXPIRED']),
            'invoice_number' => $response->json('metadata.invoice'),
            'amount_cents' => $this->fromMajor($response->json('amount'), $cur),
            'currency' => $cur,
        ];
    }

    public function testConnection(): array
    {
        try {
            $response = $this->api()->get('/balance');

            return $response->successful()
                ? ['ok' => true, 'account' => 'Xendit', 'error' => null]
                : ['ok' => false, 'account' => null, 'error' => (string) ($response->json('message') ?: 'HTTP ' . $response->status())];
        } catch (\Throwable $e) {
            return ['ok' => false, 'account' => null, 'error' => $e->getMessage()];
        }
    }

    /** Xendit sends the callback token configured in its dashboard in x-callback-token. */
    public function verifyWebhook(Request $request): bool
    {
        $secret = (string) $this->config->webhook_secret;

        return $secret === '' || hash_equals($secret, (string) $request->header('x-callback-token'));
    }

    public function webhookEvents(Request $request): array
    {
        $id = (string) $request->input('id', '');

        return $id !== '' && in_array(strtoupper((string) $request->input('status')), ['PAID', 'SETTLED'], true) ? [['type' => 'invoice', 'id' => $id]] : [];
    }
}
