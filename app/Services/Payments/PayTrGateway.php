<?php

namespace App\Services\Payments;

use App\Models\Invoice;
use App\Models\PaymentGateway as GatewayConfig;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * PayTR (Turkey, https://dev.paytr.com): iFrame API token, then the hosted page. Merchant ID = public key, merchant key =
 * secret, merchant salt = webhook secret (required). The notification is HMAC-signed and must be answered with "OK".
 */
class PayTrGateway extends LocalGateway
{
    public function name(): string
    {
        return GatewayConfig::PAYTR;
    }

    protected function defaultCurrencies(): array
    {
        return ['TRY', 'USD', 'EUR'];
    }

    private function sign(string $data): string
    {
        return base64_encode(hash_hmac('sha256', $data, (string) $this->config->access_token, true));
    }

    protected function create(Invoice $invoice, PayRequest $request): array
    {
        $cur = strtoupper($invoice->currency) === 'TRY' ? 'TL' : strtoupper($invoice->currency);
        $oid = $this->ref($invoice);
        $basket = base64_encode((string) json_encode([[mb_substr($this->description($invoice), 0, 100), $this->majorString((int) $invoice->amount_cents, 'TRY'), 1]]));
        $fields = [
            'merchant_id' => (string) $this->config->public_key,
            'user_ip' => $this->ip(),
            'merchant_oid' => $oid,
            'email' => $request->email,
            'payment_amount' => (int) $invoice->amount_cents,
        ];
        $options = ['user_basket' => $basket, 'no_installment' => 0, 'max_installment' => 0, 'currency' => $cur, 'test_mode' => $this->sandbox() ? 1 : 0];
        $token = $this->sign(implode('', $fields) . $options['user_basket'] . $options['no_installment'] . $options['max_installment'] . $options['currency'] . $options['test_mode'] . $this->config->webhook_secret);
        $back = $this->back($invoice);

        $response = Http::asForm()->timeout(30)->post('https://www.paytr.com/odeme/api/get-token', $fields + $options + [
            'paytr_token' => $token,
            'user_name' => $request->name,
            'user_address' => 'N/A',
            'user_phone' => 'N/A',
            'merchant_ok_url' => $back,
            'merchant_fail_url' => $back,
            'timeout_limit' => 30,
            'debug_on' => 0,
            'lang' => $this->lang() === 'tr' ? 'tr' : 'en',
        ]);
        $this->check($response, 'paytr token');

        if ($response->json('status') !== 'success' || !$response->json('token')) {
            $this->warn('token refused', ['reason' => $response->json('reason')]);

            throw new GatewayException(__('Could not reach the payment provider. Try again in a moment.'));
        }

        return ['id' => $oid, 'url' => 'https://www.paytr.com/odeme/guvenli/' . rawurlencode((string) $response->json('token'))];
    }

    protected function fetch(string $id, string $type): ?array
    {
        return $this->remembered($id) ?? [];
    }

    public function testConnection(): array
    {
        return (string) $this->config->webhook_secret === ''
            ? ['ok' => false, 'account' => null, 'error' => __('Fill in the merchant salt in the webhook secret field.')]
            : ['ok' => true, 'account' => 'PayTR (' . __('credentials are checked on the first payment') . ')', 'error' => null];
    }

    public function verifyWebhook(Request $request): bool
    {
        $salt = (string) $this->config->webhook_secret;
        $expected = $this->sign($request->input('merchant_oid') . $salt . $request->input('status') . $request->input('total_amount'));

        return $salt !== '' && hash_equals($expected, (string) $request->input('hash'));
    }

    public function webhookEvents(Request $request): array
    {
        $id = (string) $request->input('merchant_oid', '');
        if ($id === '') {
            return [];
        }
        $paid = $request->input('status') === 'success';
        $currency = strtoupper((string) $request->input('currency'));
        $this->remember($id, [
            'status' => $paid ? 'paid' : 'failed',
            'amount_cents' => $paid ? (int) $request->input('total_amount') : null,
            'currency' => $currency === 'TL' ? 'TRY' : ($currency ?: null),
        ]);

        return [['type' => 'notification', 'id' => $id]];
    }

    public function webhookAck()
    {
        return response('OK', 200)->header('Content-Type', 'text/plain');
    }
}
