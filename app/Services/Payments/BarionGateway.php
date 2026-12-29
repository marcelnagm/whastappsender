<?php

namespace App\Services\Payments;

use App\Models\Invoice;
use App\Models\PaymentGateway as GatewayConfig;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;

/** Barion (Hungary, https://docs.barion.com): Smart Gateway. POSKey = secret; "payee" = the e-mail of the Barion account that is paid. */
class BarionGateway extends LocalGateway
{
    public function name(): string
    {
        return GatewayConfig::BARION;
    }

    protected function defaultCurrencies(): array
    {
        return ['HUF', 'EUR', 'CZK'];
    }

    protected function api(): PendingRequest
    {
        return $this->http()->baseUrl($this->sandbox() ? 'https://api.test.barion.com' : 'https://api.barion.com');
    }

    protected function create(Invoice $invoice, PayRequest $request): array
    {
        $cur = strtoupper($invoice->currency);
        $oid = $this->ref($invoice);
        // HUF has no decimals: round up, else the payment would be lower than the invoice and never applied
        $total = $cur === 'HUF' ? (int) ceil($invoice->amount_cents / 100) : $this->major((int) $invoice->amount_cents, $cur);
        $name = mb_substr($this->description($invoice), 0, 200);
        $body = [
            'POSKey' => (string) $this->config->access_token,
            'PaymentType' => 'Immediate',
            'GuestCheckOut' => true,
            'FundingSources' => ['All'],
            'PaymentRequestId' => $oid,
            'OrderNumber' => (string) $invoice->number,
            'PayerHint' => $request->email,
            'Locale' => ['hu' => 'hu-HU', 'cs' => 'cs-CZ', 'de' => 'de-DE'][$this->lang()] ?? 'en-US',
            'Currency' => $cur,
            'RedirectUrl' => $this->back($invoice),
            'Transactions' => [[
                'POSTransactionId' => $oid,
                'Payee' => $this->extra('payee_email'),
                'Total' => $total,
                'Items' => [['Name' => $name, 'Description' => $name, 'Quantity' => 1, 'Unit' => 'pc', 'UnitPrice' => $total, 'ItemTotal' => $total]],
            ]],
        ];
        if ($hook = $this->notificationUrl(true)) {
            $body['CallbackUrl'] = $hook;
        }

        $response = $this->api()->post('/v2/Payment/Start', $body);
        $this->check($response, 'barion start');

        if (!$response->json('GatewayUrl') || $response->json('Errors')) {
            $this->warn('start refused', ['errors' => $response->json('Errors')]);

            throw new GatewayException(__('Could not reach the payment provider. Try again in a moment.'));
        }

        return ['id' => (string) $response->json('PaymentId'), 'url' => (string) $response->json('GatewayUrl')];
    }

    private function state(string $paymentId): \Illuminate\Http\Client\Response
    {
        return $this->api()->get('/v2/Payment/GetPaymentState', ['POSKey' => (string) $this->config->access_token, 'PaymentId' => $paymentId]);
    }

    protected function fetch(string $id, string $type): ?array
    {
        $response = $this->state($id);
        if ($response->serverError() || $response->status() === 429) {
            return null;
        }
        if (!$response->successful()) {
            return [];
        }
        $cur = (string) $response->json('Currency');

        return [
            'status' => $this->stateFrom($response->json('Status'), ['Succeeded'], ['Canceled', 'Failed', 'Expired']),
            'invoice_number' => $response->json('OrderNumber'),
            'amount_cents' => $this->fromMajor($response->json('Total'), $cur),
            'currency' => $cur,
        ];
    }

    public function testConnection(): array
    {
        try {
            $response = $this->state('00000000000000000000000000000000');
            $codes = array_column((array) $response->json('Errors', []), 'ErrorCode');

            return in_array($response->status(), [401, 403], true) || in_array('AuthenticationFailed', $codes, true)
                ? ['ok' => false, 'account' => null, 'error' => 'AuthenticationFailed']
                : ['ok' => true, 'account' => 'Barion ' . $this->extra('payee_email'), 'error' => null];
        } catch (\Throwable $e) {
            return ['ok' => false, 'account' => null, 'error' => $e->getMessage()];
        }
    }

    public function webhookEvents(Request $request): array
    {
        $id = (string) ($request->input('paymentId') ?? $request->input('PaymentId') ?? '');

        return preg_match('/^[A-Za-z0-9-]{8,64}$/', $id) ? [['type' => 'callback', 'id' => $id]] : [];
    }
}
