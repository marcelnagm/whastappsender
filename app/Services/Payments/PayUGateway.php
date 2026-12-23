<?php

namespace App\Services\Payments;

use App\Models\Invoice;
use App\Models\PaymentGateway as GatewayConfig;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * PayU (Poland, Czech Republic, Hungary, Romania; https://developers.payu.com/europe/): OAuth client_credentials, then an order
 * whose redirectUri is the hosted page (BLIK, bank transfers, cards, Google/Apple Pay). POS ID / OAuth client id = public key,
 * OAuth client secret = secret, "second key" = webhook secret (the notification is signed with it).
 */
class PayUGateway extends LocalGateway
{
    public function name(): string
    {
        return GatewayConfig::PAYU;
    }

    protected function defaultCurrencies(): array
    {
        return ['PLN', 'CZK', 'HUF', 'RON'];
    }

    private function base(): string
    {
        return $this->sandbox() ? 'https://secure.snd.payu.com' : 'https://secure.payu.com';
    }

    /** @throws GatewayException */
    private function token(): string
    {
        $key = 'payu:token:' . md5((string) $this->config->public_key . $this->base());

        return Cache::remember($key, 600, function () {
            $response = Http::asForm()->timeout(30)->post($this->base() . '/pl/standard/user/oauth/authorize', [
                'grant_type' => 'client_credentials',
                'client_id' => (string) $this->config->public_key,
                'client_secret' => (string) $this->config->access_token,
            ]);
            $this->check($response, 'payu oauth');
            if (!$response->json('access_token')) {
                throw new GatewayException(__('The payment provider rejected the credentials.'));
            }

            return (string) $response->json('access_token');
        });
    }

    protected function api(): PendingRequest
    {
        return $this->http()->baseUrl($this->base() . '/api/v2_1')->withToken($this->token())->withOptions(['allow_redirects' => false]);
    }

    protected function create(Invoice $invoice, PayRequest $request): array
    {
        $cur = strtoupper($invoice->currency);
        $lang = in_array($this->lang(), ['pl', 'cs', 'hu', 'ro'], true) ? $this->lang() : 'en';
        $body = [
            'merchantPosId' => (string) $this->config->public_key,
            'customerIp' => $this->ip(),
            'extOrderId' => $this->ref($invoice),
            'description' => mb_substr($this->description($invoice), 0, 255),
            'currencyCode' => $cur,
            'totalAmount' => (string) (int) $invoice->amount_cents,   // PayU uses the minor unit (grosz, haléř, fillér, ban)
            'continueUrl' => $this->back($invoice),
            'buyer' => ['email' => $request->email, 'language' => $lang],
            'products' => [['name' => mb_substr($this->description($invoice), 0, 120), 'unitPrice' => (string) (int) $invoice->amount_cents, 'quantity' => '1']],
        ];
        if ($hook = $this->notificationUrl(true)) {
            $body['notifyUrl'] = $hook;
        }

        $response = $this->api()->post('/orders', $body);
        // PayU answers 302 (SUCCESS) with the JSON body we need; redirects are not followed
        if ($response->status() !== 302 && !$response->successful()) {
            $this->check($response, 'payu order');
        }

        if (!$response->json('redirectUri') || !$response->json('orderId')) {
            throw new GatewayException(__('Could not reach the payment provider. Try again in a moment.'));
        }

        return ['id' => (string) $response->json('orderId'), 'url' => (string) $response->json('redirectUri')];
    }

    protected function fetch(string $id, string $type): ?array
    {
        $response = $this->api()->get('/orders/' . rawurlencode($id));
        if ($response->serverError() || $response->status() === 429) {
            return null;
        }
        if (!$response->successful() || !$response->json('orders.0')) {
            return [];
        }
        $o = (array) $response->json('orders.0');

        return [
            'status' => $this->stateFrom($o['status'] ?? null, ['COMPLETED'], ['CANCELED', 'REJECTED']),
            'amount_cents' => isset($o['totalAmount']) ? (int) $o['totalAmount'] : null,
            'currency' => $o['currencyCode'] ?? null,
        ];
    }

    public function testConnection(): array
    {
        try {
            Cache::forget('payu:token:' . md5((string) $this->config->public_key . $this->base()));
            $this->token();

            return ['ok' => true, 'account' => 'PayU POS ' . $this->config->public_key, 'error' => null];
        } catch (\Throwable $e) {
            return ['ok' => false, 'account' => null, 'error' => $e->getMessage()];
        }
    }

    /** OpenPayU-Signature: signature=…;algorithm=MD5|SHA-256 over body + second key. */
    public function verifyWebhook(Request $request): bool
    {
        $second = (string) $this->config->webhook_secret;
        if ($second === '') {
            return true;   // reconcile() re-reads the order with our credentials
        }
        parse_str(str_replace(';', '&', (string) $request->header('OpenPayU-Signature')), $parts);
        $algo = strtolower(str_replace('-', '', (string) ($parts['algorithm'] ?? 'md5')));
        if (!in_array($algo, ['md5', 'sha256', 'sha1'], true)) {
            return false;
        }

        return hash_equals(hash($algo, $request->getContent() . $second), (string) ($parts['signature'] ?? ''));
    }

    public function webhookEvents(Request $request): array
    {
        $id = (string) $request->input('order.orderId', '');

        return $id !== '' && $request->input('order.status') === 'COMPLETED' ? [['type' => 'order', 'id' => $id]] : [];
    }
}
