<?php

namespace App\Services\Payments;

use App\Models\Invoice;
use App\Models\PaymentGateway as GatewayConfig;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/** SSLCOMMERZ (Bangladesh, https://developer.sslcommerz.com): bKash, Nagad, Rocket, cards and banks. Store ID = public key, store password = secret. */
class SslCommerzGateway extends LocalGateway
{
    public function name(): string
    {
        return GatewayConfig::SSLCOMMERZ;
    }

    protected function defaultCurrencies(): array
    {
        return ['BDT'];
    }

    private function base(): string
    {
        return $this->sandbox() ? 'https://sandbox.sslcommerz.com' : 'https://securepay.sslcommerz.com';
    }

    private function auth(): array
    {
        return ['store_id' => (string) $this->config->public_key, 'store_passwd' => (string) $this->config->access_token];
    }

    protected function create(Invoice $invoice, PayRequest $request): array
    {
        $oid = $this->ref($invoice);
        $back = $this->back($invoice);
        $body = $this->auth() + [
            'total_amount' => $this->majorString((int) $invoice->amount_cents, $invoice->currency),
            'currency' => strtoupper($invoice->currency),
            'tran_id' => $oid,
            'success_url' => $back,
            'fail_url' => $back,
            'cancel_url' => $back,
            'cus_name' => $request->name,
            'cus_email' => $request->email,
            'cus_add1' => 'N/A',
            'cus_city' => 'N/A',
            'cus_postcode' => 'N/A',
            'cus_country' => 'Bangladesh',
            'cus_phone' => 'N/A',
            'shipping_method' => 'NO',
            'product_name' => mb_substr($this->description($invoice), 0, 100),
            'product_category' => 'Subscription',
            'product_profile' => 'non-physical-goods',
            'value_a' => (string) $invoice->number,
        ];
        if ($hook = $this->notificationUrl(true)) {
            $body['ipn_url'] = $hook;
        }

        $response = Http::asForm()->timeout(30)->post($this->base() . '/gwprocess/v4/api.php', $body);
        $this->check($response, 'sslcommerz session');

        if ($response->json('status') !== 'SUCCESS' || !$response->json('GatewayPageURL')) {
            $this->warn('session refused', ['reason' => $response->json('failedreason')]);

            throw new GatewayException(__('Could not reach the payment provider. Try again in a moment.'));
        }

        return ['id' => $oid, 'url' => (string) $response->json('GatewayPageURL')];
    }

    private function lookup(string $tranId): \Illuminate\Http\Client\Response
    {
        return Http::timeout(30)->get($this->base() . '/validator/api/merchantTransIDvalidationAPI.php', ['tran_id' => $tranId, 'format' => 'json'] + $this->auth());
    }

    protected function fetch(string $id, string $type): ?array
    {
        $response = $this->lookup($id);
        if ($response->serverError() || $response->status() === 429) {
            return null;
        }
        $rows = (array) $response->json('element', []);
        if (!$response->successful() || !$rows) {
            return [];
        }
        $row = collect($rows)->first(fn ($r) => in_array($r['status'] ?? '', ['VALID', 'VALIDATED'], true)) ?? $rows[0];
        $cur = (string) ($row['currency_type'] ?? $row['currency'] ?? '');
        // currency_amount is in the currency of the charge; amount is converted to BDT
        $amount = $row['currency_amount'] ?? $row['amount'] ?? null;

        return [
            'status' => $this->stateFrom($row['status'] ?? null, ['VALID', 'VALIDATED'], ['FAILED', 'CANCELLED', 'EXPIRED']),
            'invoice_number' => $row['value_a'] ?? null,
            'amount_cents' => $amount !== null ? $this->fromMajor($amount, $cur) : null,
            'currency' => $cur ?: null,
        ];
    }

    public function testConnection(): array
    {
        try {
            $response = $this->lookup('connection-test');

            return $response->successful() && $response->json('APIConnect') === 'DONE'
                ? ['ok' => true, 'account' => 'SSLCOMMERZ ' . $this->config->public_key, 'error' => null]
                : ['ok' => false, 'account' => null, 'error' => (string) ($response->json('APIConnect') ?: 'HTTP ' . $response->status())];
        } catch (\Throwable $e) {
            return ['ok' => false, 'account' => null, 'error' => $e->getMessage()];
        }
    }

    public function webhookEvents(Request $request): array
    {
        $id = (string) $request->input('tran_id', '');

        return $id !== '' ? [['type' => 'ipn', 'id' => $id]] : [];
    }
}
