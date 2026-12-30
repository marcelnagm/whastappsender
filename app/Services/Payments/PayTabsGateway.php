<?php

namespace App\Services\Payments;

use App\Models\Invoice;
use App\Models\PaymentGateway as GatewayConfig;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;

/**
 * PayTabs (Saudi Arabia, UAE, Egypt, Oman, Jordan, Kuwait; https://support.paytabs.com/en/support/solutions/articles/60000711300).
 * Profile ID = public key, Server key = secret; "domain" is the regional endpoint of the account (secure.paytabs.sa, secure.paytabs.com, secure-egypt.paytabs.com...).
 */
class PayTabsGateway extends LocalGateway
{
    public function name(): string
    {
        return GatewayConfig::PAYTABS;
    }

    protected function defaultCurrencies(): array
    {
        return ['SAR', 'AED', 'EGP', 'OMR', 'JOD', 'KWD', 'USD'];
    }

    protected function api(): PendingRequest
    {
        $domain = preg_replace('#^https?://#', '', rtrim($this->extra('domain', 'secure.paytabs.com'), '/'));

        return $this->http()->baseUrl('https://' . $domain)->withHeaders(['Authorization' => (string) $this->config->access_token]);
    }

    protected function create(Invoice $invoice, PayRequest $request): array
    {
        $cur = strtoupper($invoice->currency);
        $body = [
            'profile_id' => (int) $this->config->public_key,
            'tran_type' => 'sale',
            'tran_class' => 'ecom',
            'cart_id' => (string) $invoice->number,
            'cart_currency' => $cur,
            'cart_amount' => (float) $this->majorString((int) $invoice->amount_cents, $cur),
            'cart_description' => mb_substr($this->description($invoice), 0, 128),
            'return' => $this->back($invoice),
            'customer_details' => ['name' => $request->name, 'email' => $request->email],
            'hide_shipping' => true,
        ];
        if ($hook = $this->notificationUrl(true)) {
            $body['callback'] = $hook;
        }

        $response = $this->api()->post('/payment/request', $body);
        $this->check($response, 'paytabs request');

        if (!$response->json('redirect_url') || !$response->json('tran_ref')) {
            throw new GatewayException((string) ($response->json('message') ?: __('Could not reach the payment provider. Try again in a moment.')));
        }

        return ['id' => (string) $response->json('tran_ref'), 'url' => (string) $response->json('redirect_url')];
    }

    protected function fetch(string $id, string $type): ?array
    {
        $response = $this->api()->post('/payment/query', ['profile_id' => (int) $this->config->public_key, 'tran_ref' => $id]);
        if ($response->serverError() || $response->status() === 429) {
            return null;
        }
        if (!$response->successful()) {
            return [];
        }

        $status = $this->stateFrom($response->json('payment_result.response_status'), ['A'], ['C', 'D', 'E', 'X', 'V']);
        // an approved authorization, refund or void is not money received
        if ($status === 'paid' && in_array(strtolower((string) $response->json('tran_type')), ['auth', 'refund', 'void', 'register'], true)) {
            $status = 'pending';
        }

        return [
            'status' => $status,
            'invoice_number' => $response->json('cart_id'),
            'amount_cents' => $this->fromMajor($response->json('cart_amount'), (string) $response->json('cart_currency')),
            'currency' => $response->json('cart_currency'),
        ];
    }

    public function testConnection(): array
    {
        try {
            $response = $this->api()->post('/payment/query', ['profile_id' => (int) $this->config->public_key, 'tran_ref' => 'TST000000000000']);

            // an unknown transaction is answered normally; wrong credentials are refused
            return in_array($response->status(), [401, 403], true)
                ? ['ok' => false, 'account' => null, 'error' => (string) ($response->json('message') ?: 'HTTP ' . $response->status())]
                : ['ok' => true, 'account' => 'PayTabs #' . (int) $this->config->public_key, 'error' => null];
        } catch (\Throwable $e) {
            return ['ok' => false, 'account' => null, 'error' => $e->getMessage()];
        }
    }

    public function webhookEvents(Request $request): array
    {
        $id = (string) $request->input('tran_ref', '');

        return $id !== '' ? [['type' => 'transaction', 'id' => $id]] : [];
    }
}
