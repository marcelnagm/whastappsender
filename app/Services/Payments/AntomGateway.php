<?php

namespace App\Services\Payments;

use App\Models\Invoice;
use App\Models\PaymentGateway as GatewayConfig;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * Antom (Ant International) — Alipay for buyers in China (https://docs.antom.com). Client ID = public key, secret = your RSA
 * private key (PEM or the base64 body); requests are signed RSA-SHA256. Optional: Antom's public key, to verify notifications.
 */
class AntomGateway extends LocalGateway
{
    public function name(): string
    {
        return GatewayConfig::ANTOM;
    }

    protected function defaultCurrencies(): array
    {
        return ['CNY', 'USD', 'EUR', 'HKD'];
    }

    public static function pem(string $key, string $type): string
    {
        $key = trim($key);

        return str_contains($key, '-----BEGIN') ? $key : "-----BEGIN {$type}-----\n" . chunk_split(preg_replace('/\s+/', '', $key), 64, "\n") . "-----END {$type}-----\n";
    }

    /** Internal cents per smallest unit of the currency (https://docs.antom.com/ac/ref/cc). */
    private function unit(string $currency): int
    {
        return in_array(strtoupper($currency), ['JPY', 'KRW', 'VND', 'CLP'], true) ? 100 : 1;
    }

    private function path(string $action): string
    {
        return '/ams' . ($this->sandbox() ? '/sandbox' : '') . '/api/v1/payments/' . $action;
    }

    /** @throws GatewayException */
    private function call(string $action, array $body): Response
    {
        $path = $this->path($action);
        $json = (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $time = (string) (int) round(microtime(true) * 1000);
        $client = (string) $this->config->public_key;
        $key = openssl_pkey_get_private(self::pem((string) $this->config->access_token, 'PRIVATE KEY'));
        if (!$key || !openssl_sign("POST {$path}\n{$client}.{$time}.{$json}", $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new GatewayException(__('The private key is not valid.'));
        }
        $host = preg_replace('#^https?://#', '', rtrim($this->extra('api_host', 'open-sea-global.alipay.com'), '/'));

        return Http::timeout(30)->acceptJson()->withHeaders([
            'Client-Id' => $client,
            'Request-Time' => $time,
            'Signature' => 'algorithm=RSA256,keyVersion=1,signature=' . rawurlencode(base64_encode($signature)),
        ])->withBody($json, 'application/json; charset=UTF-8')->post('https://' . $host . $path);
    }

    protected function create(Invoice $invoice, PayRequest $request): array
    {
        $cur = strtoupper($invoice->currency);
        $oid = $this->ref($invoice);
        $amount = ['currency' => $cur, 'value' => (string) intdiv((int) $invoice->amount_cents, $this->unit($cur))];
        $body = [
            'productCode' => 'CASHIER_PAYMENT',
            'paymentRequestId' => $oid,
            'order' => ['referenceOrderId' => (string) $invoice->number, 'orderDescription' => mb_substr($this->description($invoice), 0, 256), 'orderAmount' => $amount],
            'paymentAmount' => $amount,
            'paymentMethod' => ['paymentMethodType' => 'ALIPAY_CN'],
            'paymentRedirectUrl' => $this->back($invoice),
            'settlementStrategy' => ['settlementCurrency' => $this->extra('settlement_currency', 'USD')],
            'env' => ['terminalType' => 'WEB'],
        ];
        if ($hook = $this->notificationUrl(true)) {
            $body['paymentNotifyUrl'] = $hook;
        }

        $response = $this->call('pay', $body);
        $this->check($response, 'antom pay');

        if (!$response->json('normalUrl')) {
            $this->warn('pay refused', ['result' => $response->json('result')]);

            throw new GatewayException((string) ($response->json('result.resultMessage') ?: __('Could not reach the payment provider. Try again in a moment.')));
        }

        return ['id' => $oid, 'url' => (string) $response->json('normalUrl')];
    }

    protected function fetch(string $id, string $type): ?array
    {
        $response = $this->call('inquiryPayment', ['paymentRequestId' => $id]);
        if ($response->serverError() || $response->status() === 429) {
            return null;
        }
        if (!$response->successful() || $response->json('result.resultStatus') !== 'S') {
            return [];
        }

        return [
            'status' => $this->stateFrom($response->json('paymentStatus'), ['SUCCESS'], ['FAIL', 'CANCELLED']),
            'amount_cents' => $response->json('paymentAmount.value') !== null ? (int) $response->json('paymentAmount.value') * $this->unit((string) $response->json('paymentAmount.currency')) : null,
            'currency' => $response->json('paymentAmount.currency'),
        ];
    }

    public function testConnection(): array
    {
        try {
            $response = $this->call('inquiryPayment', ['paymentRequestId' => 'connectiontest']);
            $code = (string) $response->json('result.resultCode');

            return $response->successful() && !in_array($code, ['INVALID_CLIENT', 'INVALID_SIGNATURE', 'CLIENT_INVALID', 'ACCESS_DENIED'], true)
                ? ['ok' => true, 'account' => 'Antom ' . $this->config->public_key, 'error' => null]
                : ['ok' => false, 'account' => null, 'error' => $code ?: 'HTTP ' . $response->status()];
        } catch (\Throwable $e) {
            return ['ok' => false, 'account' => null, 'error' => $e->getMessage()];
        }
    }

    public function verifyWebhook(Request $request): bool
    {
        $public = $this->extra('antom_public_key');
        if ($public === '') {
            return $this->secretFromQuery($request);   // reconcile() re-reads the payment anyway
        }
        preg_match('/signature=([^,]+)/', (string) $request->header('Signature'), $m);
        $key = openssl_pkey_get_public(self::pem($public, 'PUBLIC KEY'));
        // the signed path is the one of our notification URL
        $content = 'POST ' . $request->getPathInfo() . "\n" . $request->header('Client-Id') . '.' . $request->header('Request-Time') . '.' . $request->getContent();

        return $key && isset($m[1]) && openssl_verify($content, (string) base64_decode(rawurldecode($m[1])), $key, OPENSSL_ALGO_SHA256) === 1;
    }

    public function webhookEvents(Request $request): array
    {
        $id = (string) $request->input('paymentRequestId', '');

        return $request->input('notifyType') === 'PAYMENT_RESULT' && $id !== '' ? [['type' => 'PAYMENT_RESULT', 'id' => $id]] : [];
    }

    public function webhookAck()
    {
        return response()->json(['result' => ['resultCode' => 'SUCCESS', 'resultStatus' => 'S', 'resultMessage' => 'success']]);
    }
}
