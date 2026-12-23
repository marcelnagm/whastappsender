<?php

namespace App\Services\Payments;

use App\Models\Invoice;
use App\Models\PaymentGateway as GatewayConfig;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;

/** Tap Payments (Gulf / Arabic markets, https://developers.tap.company): mada, KNET, Benefit, cards, Apple Pay on the hosted page. */
class TapGateway extends LocalGateway
{
    public function name(): string
    {
        return GatewayConfig::TAP;
    }

    protected function defaultCurrencies(): array
    {
        return ['SAR', 'AED', 'KWD', 'BHD', 'QAR', 'OMR', 'USD'];
    }

    protected function api(): PendingRequest
    {
        return $this->http()->baseUrl('https://api.tap.company/v2')->withToken((string) $this->config->access_token);
    }

    protected function create(Invoice $invoice, PayRequest $request): array
    {
        [$first, $last] = $request->nameParts();
        $cur = strtoupper($invoice->currency);
        $body = [
            'amount' => (float) $this->majorString((int) $invoice->amount_cents, $cur),
            'currency' => $cur,
            'threeDSecure' => true,
            'save_card' => false,
            'description' => mb_substr($this->description($invoice), 0, 200),
            'reference' => ['transaction' => 'inv_' . $invoice->number, 'order' => (string) $invoice->number],
            'customer' => ['first_name' => $first, 'last_name' => $last, 'email' => $request->email],
            'source' => ['id' => 'src_all'],
            'redirect' => ['url' => $this->back($invoice)],
        ];
        if ($hook = $this->notificationUrl(true)) {
            $body['post'] = ['url' => $hook];
        }

        $response = $this->api()->post('/charges', $body);
        $this->check($response, 'tap charge');

        if (!$response->json('transaction.url')) {
            throw new GatewayException(__('Could not reach the payment provider. Try again in a moment.'));
        }

        return ['id' => (string) $response->json('id'), 'url' => (string) $response->json('transaction.url')];
    }

    protected function fetch(string $id, string $type): ?array
    {
        $response = $this->api()->get('/charges/' . rawurlencode($id));
        if ($response->serverError() || $response->status() === 429) {
            return null;
        }
        if (!$response->successful()) {
            return [];
        }

        return [
            'status' => $this->stateFrom($response->json('status'), ['CAPTURED'], ['FAILED', 'DECLINED', 'CANCELLED', 'ABANDONED', 'VOID', 'TIMEDOUT', 'RESTRICTED']),
            'invoice_number' => $response->json('reference.order'),
            'amount_cents' => $this->fromMajor($response->json('amount'), (string) $response->json('currency')),
            'currency' => $response->json('currency'),
        ];
    }

    public function testConnection(): array
    {
        try {
            $response = $this->api()->post('/charges/list', ['limit' => 1]);

            return $response->successful()
                ? ['ok' => true, 'account' => 'Tap Payments', 'error' => null]
                : ['ok' => false, 'account' => null, 'error' => 'HTTP ' . $response->status()];
        } catch (\Throwable $e) {
            return ['ok' => false, 'account' => null, 'error' => $e->getMessage()];
        }
    }

    public function webhookEvents(Request $request): array
    {
        $id = (string) $request->input('id', '');

        return str_starts_with($id, 'chg_') ? [['type' => 'charge', 'id' => $id]] : [];
    }
}
