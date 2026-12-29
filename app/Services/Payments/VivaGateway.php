<?php

namespace App\Services\Payments;

use App\Models\Invoice;
use App\Models\PaymentGateway as GatewayConfig;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Viva.com Smart Checkout (Greece and Europe; https://developer.viva.com/smart-checkout/). Client ID = public key, client
 * secret = secret; "source code" is the payment source of the Viva account. The webhook URL is validated by Viva with a GET
 * that must answer {"Key": "..."}: paste that verification key in the webhook secret field.
 */
class VivaGateway extends LocalGateway
{
    private const NUMERIC = ['EUR' => 978, 'GBP' => 826, 'PLN' => 985, 'CZK' => 203, 'HUF' => 348, 'RON' => 946];

    public function name(): string
    {
        return GatewayConfig::VIVA;
    }

    protected function defaultCurrencies(): array
    {
        return ['EUR'];
    }

    private function host(string $live, string $demo): string
    {
        return $this->sandbox() ? $demo : $live;
    }

    /** @throws GatewayException */
    private function token(): string
    {
        $url = $this->host('https://accounts.vivapayments.com', 'https://demo-accounts.vivapayments.com') . '/connect/token';

        return Cache::remember('viva:token:' . md5($url . $this->config->public_key), 600, function () use ($url) {
            $response = Http::asForm()->timeout(30)->withBasicAuth((string) $this->config->public_key, (string) $this->config->access_token)->post($url, ['grant_type' => 'client_credentials']);
            $this->check($response, 'viva oauth');
            if (!$response->json('access_token')) {
                throw new GatewayException(__('The payment provider rejected the credentials.'));
            }

            return (string) $response->json('access_token');
        });
    }

    protected function api(): PendingRequest
    {
        return $this->http()->baseUrl($this->host('https://api.vivapayments.com', 'https://demo-api.vivapayments.com'))->withToken($this->token());
    }

    protected function create(Invoice $invoice, PayRequest $request): array
    {
        $cur = strtoupper($invoice->currency);
        $body = [
            'amount' => (int) $invoice->amount_cents,
            'customerTrns' => mb_substr($this->description($invoice), 0, 255),
            'customer' => ['email' => $request->email, 'fullName' => $request->name, 'requestLang' => $this->lang() === 'el' ? 'el-GR' : 'en-GB'],
            'merchantTrns' => (string) $invoice->number,
        ];
        if (isset(self::NUMERIC[$cur])) {
            $body['currencyCode'] = self::NUMERIC[$cur];
        }
        if ($source = $this->extra('source_code')) {
            $body['sourceCode'] = $source;
        }

        $response = $this->api()->post('/checkout/v2/orders', $body);
        $this->check($response, 'viva order');

        // order codes are 16 digits: keep them as strings
        if (!preg_match('/"orderCode"\s*:\s*"?(\d+)/i', $response->body(), $m)) {
            throw new GatewayException(__('Could not reach the payment provider. Try again in a moment.'));
        }

        return ['id' => $m[1], 'url' => $this->host('https://www.vivapayments.com', 'https://demo.vivapayments.com') . '/web/checkout?ref=' . $m[1]];
    }

    protected function fetch(string $id, string $type): ?array
    {
        $response = $this->api()->get('/checkout/v2/transactions/' . rawurlencode($id));
        if ($response->serverError() || $response->status() === 429) {
            return null;
        }
        if (!$response->successful() || !preg_match('/"orderCode"\s*:\s*"?(\d+)/i', $response->body(), $m)) {
            return [];
        }

        $code = $response->json('currencyCode'); // ISO 4217 numeric
        $currency = $code === null ? null : (array_search((int) $code, self::NUMERIC, true) ?: (string) $code);

        return [
            'currency' => $currency,
            'status' => $this->stateFrom($response->json('statusId'), ['F'], ['E', 'X']),
            'gateway_id' => $m[1],
            'invoice_number' => $response->json('merchantTrns'),
            'amount_cents' => $response->json('amount') !== null ? (int) round(((float) $response->json('amount')) * 100) : null,
        ];
    }

    public function testConnection(): array
    {
        try {
            Cache::forget('viva:token:' . md5($this->host('https://accounts.vivapayments.com', 'https://demo-accounts.vivapayments.com') . '/connect/token' . $this->config->public_key));
            $this->token();

            return ['ok' => true, 'account' => 'Viva.com', 'error' => null];
        } catch (\Throwable $e) {
            return ['ok' => false, 'account' => null, 'error' => $e->getMessage()];
        }
    }

    public function verifyWebhook(Request $request): bool
    {
        return true;   // Viva posts to the registered URL as is; reconcile() re-reads the transaction with our credentials
    }

    /** Viva validates the URL with a GET. */
    public function webhookChallenge(): array
    {
        return ['Key' => (string) $this->config->webhook_secret];
    }

    public function webhookEvents(Request $request): array
    {
        $id = (string) $request->input('EventData.TransactionId', '');

        return (int) $request->input('EventTypeId') === 1796 && preg_match('/^[A-Za-z0-9-]{8,64}$/', $id) ? [['type' => 'transaction', 'id' => $id]] : [];
    }
}
