<?php

namespace App\Services\Payments;

use App\Models\Invoice;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Base of the regional gateways (Razorpay, Mollie, YooKassa, Tap, PayTabs, Xendit, PayU, Komoju, PayTR, VNPay, SSLCommerz,
 * Barion, Viva, LiqPay, Antom/Alipay, Safepay). They all work the same way for the customer: a charge is created on the
 * provider, the browser is sent to the provider's hosted payment page (cards and every local method the provider offers
 * live there, so no card data touches this server) and the provider notifies us. A notification only says "look at X":
 * reconcile() re-reads X with our credentials — or, for providers that only sign the notification, uses the signed payload.
 * There is no Pix and no provider-side card recurrence: automatic renewal is not offered with these providers.
 */
abstract class LocalGateway extends HostedGateway
{
    /** Currencies the provider charges by default (an admin can replace them in the "currencies" setting). */
    abstract protected function defaultCurrencies(): array;

    /** Creates the charge. @return array{id:string,url:string} provider id (stored on the invoice) and hosted page */
    abstract protected function create(Invoice $invoice, PayRequest $request): array;

    /**
     * Current state of a resource. null = provider unreachable; [] = nothing to apply;
     * else status paid|pending|failed plus optional gateway_id, invoice_number, amount_cents, currency.
     */
    abstract protected function fetch(string $id, string $type): ?array;

    /** @return list<string> */
    public function currencies(): array
    {
        $custom = array_filter(array_map(fn ($c) => strtoupper(trim($c)), explode(',', (string) $this->config->setting('currencies'))));

        return $custom ? array_values($custom) : $this->defaultCurrencies();
    }

    public function supportsCurrency(string $currency): bool
    {
        return in_array(strtoupper($currency), $this->currencies(), true);
    }

    public function methods(): array
    {
        return $this->config->setting('card_enabled') ? ['card'] : [];
    }

    public function supportsRecurrence(): bool
    {
        return false;
    }

    public function charge(Invoice $invoice, PayRequest $request): PaymentResult
    {
        try {
            $charge = $this->create($invoice, $request);
        } catch (GatewayException $e) {
            return new PaymentResult(PaymentResult::ERROR, $e->getMessage());
        } catch (\Throwable $e) {
            $this->warn('charge failed: ' . $e->getMessage());

            return new PaymentResult(PaymentResult::ERROR, __('Could not reach the payment provider. Try again in a moment.'));
        }

        return new PaymentResult(PaymentResult::PENDING, __('Redirecting to the secure card payment page...'), $charge['id'], null, null, 'credit_card', $charge['url']);
    }

    public function reconcile(string $type, string $id): ?array
    {
        try {
            $row = $this->fetch($id, $type);
        } catch (\Throwable $e) {
            return null;
        }
        if ($row === null) {
            return null;
        }
        if (!$row) {
            return [];
        }

        return [[
            'status' => $row['status'],
            'gateway_id' => $row['gateway_id'] ?? $id,
            'invoice_number' => $row['invoice_number'] ?? null,
            'invoice_id' => null,
            'amount_cents' => $row['amount_cents'] ?? null,
            'payment_type' => 'credit_card',
            'currency' => $row['currency'] ?? null,
        ]];
    }

    /** Authenticates by the shared ?secret=… of the URL unless the provider signs its notifications (then it overrides this). */
    public function verifyWebhook(Request $request): bool
    {
        return $this->secretFromQuery($request);
    }

    // ---- helpers shared by the drivers --------------------------------------------------------------------------------

    protected function http(): PendingRequest
    {
        return Http::acceptJson()->asJson()->timeout(30);
    }

    /** @throws GatewayException */
    protected function check(Response $response, string $what): void
    {
        if ($response->successful()) {
            return;
        }
        $this->warn($what . ' failed', ['status' => $response->status(), 'body' => mb_substr($response->body(), 0, 300)]);

        throw new GatewayException(in_array($response->status(), [401, 403], true)
            ? __('The payment provider rejected the credentials.')
            : __('Could not reach the payment provider. Try again in a moment.'));
    }

    protected function sandbox(): bool
    {
        return (bool) $this->config->setting('sandbox');
    }

    protected function extra(string $key, string $default = ''): string
    {
        return trim((string) ($this->config->setting($key) ?? '')) ?: $default;
    }

    /** Where the provider sends the customer back: a public hop that turns the provider's POST/GET into the invoice page. */
    protected function back(Invoice $invoice): string
    {
        return route('billing.return', $invoice);
    }

    /** Currencies without cents are sent as whole numbers. */
    protected const ZERO_DECIMAL = ['JPY', 'VND', 'IDR', 'HUF', 'KRW', 'CLP'];

    /** Major units as a number: 12.34, or 1234 for currencies without cents. */
    protected function major(int $cents, string $currency): float|int
    {
        return in_array(strtoupper($currency), self::ZERO_DECIMAL, true) ? (int) round($cents / 100) : round($cents / 100, 2);
    }

    /** Same, as the decimal string some APIs require ("12.34"). */
    protected function majorString(int $cents, string $currency): string
    {
        return in_array(strtoupper($currency), self::ZERO_DECIMAL, true) ? (string) (int) round($cents / 100) : number_format($cents / 100, 2, '.', '');
    }

    protected function fromMajor(float|int|string|null $value, string $currency): int
    {
        return (int) round(((float) $value) * 100);
    }

    /** Reference unique per attempt, letters and digits only. */
    protected function ref(Invoice $invoice): string
    {
        return preg_replace('/[^A-Za-z0-9]/', '', (string) $invoice->number) . 'x' . bin2hex(random_bytes(4));
    }

    protected function ip(): string
    {
        return (string) (request()->ip() ?: '127.0.0.1');
    }

    protected function lang(): string
    {
        return strtolower(substr(app()->getLocale(), 0, 2));
    }

    /** Providers that only sign the notification: the verified payload is what reconcile() reads. */
    protected function remember(string $id, array $row): void
    {
        Cache::put('localgw:' . $this->name() . ':' . $id, $row, 7200);
    }

    protected function remembered(string $id): ?array
    {
        return Cache::get('localgw:' . $this->name() . ':' . $id);
    }

    protected function stateFrom(?string $status, array $paid, array $failed): string
    {
        $status = strtolower((string) $status);

        return in_array($status, array_map('strtolower', $paid), true) ? 'paid' : (in_array($status, array_map('strtolower', $failed), true) ? 'failed' : 'pending');
    }
}
