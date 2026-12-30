<?php

namespace App\Services\Payments;

use App\Models\Invoice;
use App\Models\PaymentGateway as GatewayConfig;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/** LiqPay (Ukraine, PrivatBank; https://www.liqpay.ua/documentation): cards, Privat24, Apple/Google Pay. Public key + private key (= secret). */
class LiqPayGateway extends LocalGateway
{
    public function name(): string
    {
        return GatewayConfig::LIQPAY;
    }

    protected function defaultCurrencies(): array
    {
        return ['UAH', 'USD', 'EUR'];
    }

    private function sign(string $data): string
    {
        $key = (string) $this->config->access_token;

        return base64_encode(hash('sha3-256', $key . $data . $key, true));
    }

    /** @return array{data:string,signature:string} */
    private function pack(array $params): array
    {
        $data = base64_encode((string) json_encode($params + ['version' => 7, 'public_key' => (string) $this->config->public_key]));

        return ['data' => $data, 'signature' => $this->sign($data)];
    }

    protected function create(Invoice $invoice, PayRequest $request): array
    {
        $oid = $this->ref($invoice);
        $params = [
            'action' => 'pay',
            'amount' => (float) $this->majorString((int) $invoice->amount_cents, $invoice->currency),
            'currency' => strtoupper($invoice->currency),
            'description' => mb_substr($this->description($invoice), 0, 250),
            'order_id' => $oid,
            'result_url' => $this->back($invoice),
            'language' => $this->lang() === 'uk' ? 'uk' : 'en',
        ];
        if ($hook = $this->notificationUrl(true)) {
            $params['server_url'] = $hook;
        }

        return ['id' => $oid, 'url' => 'https://www.liqpay.ua/api/3/checkout?' . http_build_query($this->pack($params))];
    }

    private function status(string $orderId): \Illuminate\Http\Client\Response
    {
        return Http::asForm()->timeout(30)->post('https://www.liqpay.ua/api/request', $this->pack(['action' => 'status', 'order_id' => $orderId]));
    }

    protected function fetch(string $id, string $type): ?array
    {
        $response = $this->status($id);
        if ($response->serverError() || $response->status() === 429) {
            return null;
        }
        if (!$response->successful() || !$response->json('status')) {
            return [];
        }
        $cur = (string) $response->json('currency');

        return [
            // "sandbox" is a successful test payment: only honoured in test mode
            'status' => $this->stateFrom($response->json('status'), $this->sandbox() ? ['success', 'sandbox'] : ['success'], ['failure', 'error', 'reversed']),
            'amount_cents' => $response->json('amount') !== null ? $this->fromMajor($response->json('amount'), $cur) : null,
            'currency' => $cur ?: null,
        ];
    }

    public function testConnection(): array
    {
        try {
            $response = $this->status('connection-test');

            return $response->successful() && !in_array($response->json('err_code'), ['invalid_signature', 'public_key_not_found'], true)
                ? ['ok' => true, 'account' => 'LiqPay ' . $this->config->public_key, 'error' => null]
                : ['ok' => false, 'account' => null, 'error' => (string) ($response->json('err_description') ?: 'HTTP ' . $response->status())];
        } catch (\Throwable $e) {
            return ['ok' => false, 'account' => null, 'error' => $e->getMessage()];
        }
    }

    public function verifyWebhook(Request $request): bool
    {
        return (string) $this->config->access_token !== '' && hash_equals($this->sign((string) $request->input('data')), (string) $request->input('signature'));
    }

    public function webhookEvents(Request $request): array
    {
        $data = (array) json_decode((string) base64_decode((string) $request->input('data'), true), true);
        $id = (string) ($data['order_id'] ?? '');

        return $id !== '' ? [['type' => 'callback', 'id' => $id]] : [];
    }
}
