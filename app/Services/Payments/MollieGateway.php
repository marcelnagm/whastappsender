<?php

namespace App\Services\Payments;

use App\Models\Invoice;
use App\Models\PaymentGateway as GatewayConfig;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;

/**
 * Mollie (https://docs.mollie.com/reference/create-payment): Netherlands, Germany, France, Italy and the rest of Europe.
 * The hosted page lists the methods of the customer's country (iDEAL, Bancontact, SEPA, cards, Klarna, Satispay, PayPal...).
 * The notification is only the payment id (form field "id"); the status is always re-read with the API key.
 */
class MollieGateway extends LocalGateway
{
    public function name(): string
    {
        return GatewayConfig::MOLLIE;
    }

    protected function defaultCurrencies(): array
    {
        return ['EUR', 'USD', 'GBP', 'PLN', 'CZK', 'HUF', 'RON', 'JPY'];
    }

    protected function api(): PendingRequest
    {
        return $this->http()->baseUrl('https://api.mollie.com/v2')->withToken((string) $this->config->access_token);
    }

    protected function create(Invoice $invoice, PayRequest $request): array
    {
        $body = [
            'amount' => ['currency' => strtoupper($invoice->currency), 'value' => $this->value((int) $invoice->amount_cents, $invoice->currency)],
            'description' => mb_substr($this->description($invoice), 0, 255),
            'redirectUrl' => $this->back($invoice),
            'metadata' => ['invoice' => (string) $invoice->number],
            'locale' => $this->mollieLocale(),
        ];
        if ($hook = $this->notificationUrl(true)) {
            $body['webhookUrl'] = $hook;
        }

        $response = $this->api()->post('/payments', $body);
        $this->check($response, 'mollie payment');

        if (!$response->json('_links.checkout.href')) {
            throw new GatewayException(__('Could not reach the payment provider. Try again in a moment.'));
        }

        return ['id' => (string) $response->json('id'), 'url' => (string) $response->json('_links.checkout.href')];
    }

    /** Mollie: only JPY and ISK have no decimals (HUF has two), unlike the list shared by the other drivers. */
    private function value(int $cents, string $currency): string
    {
        return in_array(strtoupper($currency), ['JPY', 'ISK'], true) ? (string) (int) ceil($cents / 100) : number_format($cents / 100, 2, '.', '');
    }

    private function mollieLocale(): string
    {
        return ['nl' => 'nl_NL', 'de' => 'de_DE', 'fr' => 'fr_FR', 'it' => 'it_IT', 'es' => 'es_ES', 'pl' => 'pl_PL', 'pt' => 'pt_PT'][$this->lang()] ?? 'en_GB';
    }

    protected function fetch(string $id, string $type): ?array
    {
        $response = $this->api()->get('/payments/' . rawurlencode($id));
        if ($response->serverError() || $response->status() === 429) {
            return null;
        }
        if (!$response->successful()) {
            return [];
        }

        return [
            'status' => $this->stateFrom($response->json('status'), ['paid'], ['failed', 'canceled', 'expired']),
            'invoice_number' => $response->json('metadata.invoice'),
            'amount_cents' => $this->fromMajor($response->json('amount.value'), (string) $response->json('amount.currency')),
            'currency' => $response->json('amount.currency'),
        ];
    }

    public function testConnection(): array
    {
        try {
            $response = $this->api()->get('/methods');

            return $response->successful()
                ? ['ok' => true, 'account' => 'Mollie', 'error' => null]
                : ['ok' => false, 'account' => null, 'error' => $response->json('detail') ?: 'HTTP ' . $response->status()];
        } catch (\Throwable $e) {
            return ['ok' => false, 'account' => null, 'error' => $e->getMessage()];
        }
    }

    public function webhookEvents(Request $request): array
    {
        $id = (string) $request->input('id', '');

        return preg_match('/^tr_[A-Za-z0-9]+$/', $id) ? [['type' => 'payment', 'id' => $id]] : [];
    }
}
