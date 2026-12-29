<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\PaymentGateway;
use App\Models\Plan;
use App\Models\User;
use App\Services\Billing\SubscriptionService;
use App\Services\Payments\GatewayManager;
use App\Services\Payments\MercadoPagoWebhookHandler;
use App\Services\Payments\PayRequest;
use App\Services\Payments\PaymentService;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** Request/response details checked against the providers' documentation. Every provider call is faked. */
class PaymentGatewayDocsAuditTest extends TestCase
{
    use CreatesTestSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        Notification::fake();
        Cache::flush();
        config(['billing.enabled' => true, 'app.url' => 'https://painel.test', 'queue.default' => 'sync']);
    }

    private function enable(string $provider): void
    {
        $g = PaymentGateway::for($provider);
        $g->forceFill(['enabled' => true, 'access_token' => 'sk_test_k', 'public_key' => 'pk', 'webhook_secret' => 'whs']);
        $g->settings = array_merge(PaymentGateway::DEFAULTS, ['payee_email' => 'shop@t.dev']);
        $g->save();
    }

    private function invoice(string $currency = 'BRL', int $cents = 150040): array
    {
        $user = User::create(['name' => 'Ana Silva', 'email' => 'ana@t.dev', 'username' => 'ana', 'password' => 'x']);
        $sub = app(SubscriptionService::class)->subscribe($user, Plan::where('slug', 'pro')->first(), 'monthly');
        $invoice = $sub->fresh()->openInvoice();
        $invoice->forceFill(['currency' => $currency, 'amount_cents' => $cents])->save();

        return [$user, $invoice->fresh()];
    }

    private function fake(array $map): void
    {
        Http::swap(new Factory);
        Http::fake($map + ['*' => Http::response('unexpected', 500)]);
    }

    private function pay(User $user, Invoice $invoice, string $provider): void
    {
        app(PaymentService::class)->pay($user, $invoice, new PayRequest('card', false, 'ana@t.dev', 'Ana Silva', '52998224725'), $provider);
    }

    private function reconcile(string $provider, string $type, string $id): array
    {
        return app(GatewayManager::class)->driver($provider)->reconcile($type, $id);
    }

    public function test_abacatepay_billing_amount_is_read_when_products_have_no_price(): void
    {
        $this->enable('abacatepay');
        $this->fake(['api.abacatepay.com/v1/billing/list' => Http::response(['data' => [
            ['id' => 'bill_1', 'status' => 'PAID', 'amount' => 100, 'products' => [['externalId' => 'INV-1', 'quantity' => 1]]],
        ]])]);

        $this->assertSame(100, $this->reconcile('abacatepay', 'billing.paid', 'bill_1')[0]['amount_cents']);
    }

    public function test_pagbank_checkout_does_not_lock_an_incomplete_customer(): void
    {
        $this->enable('pagbank');
        [$user, $invoice] = $this->invoice();
        $this->fake(['api.pagseguro.com/checkouts' => Http::response(['id' => 'CHEC_1', 'links' => [['rel' => 'PAY', 'href' => 'https://pag.test/p']]])]);

        $this->pay($user, $invoice, 'pagbank');

        Http::assertSent(fn ($q) => !isset($q['customer_modifiable']));
    }

    public function test_stripe_yen_is_sent_and_read_in_whole_units(): void
    {
        $this->enable('stripe');
        [$user, $invoice] = $this->invoice('JPY');
        $this->fake([
            'api.stripe.com/v1/checkout/sessions/cs_1' => Http::response(['id' => 'cs_1', 'payment_status' => 'paid', 'amount_total' => 1501, 'currency' => 'jpy']),
            'api.stripe.com/v1/checkout/sessions' => Http::response(['id' => 'cs_1', 'url' => 'https://checkout.stripe.test/1']),
        ]);

        $this->pay($user, $invoice, 'stripe');

        Http::assertSent(fn ($q) => (int) $q['line_items'][0]['price_data']['unit_amount'] === 1501);
        $this->assertSame(150100, $this->reconcile('stripe', 'checkout.session.completed', 'cs_1')[0]['amount_cents']);
    }

    public function test_stripe_dispute_ids_start_with_du(): void
    {
        $this->enable('stripe');
        $request = Request::create('/', 'POST', ['type' => 'charge.dispute.created', 'data' => ['object' => ['id' => 'du_1']]]);

        $this->assertSame('du_1', app(GatewayManager::class)->driver('stripe')->webhookEvents($request)[0]['id']);
    }

    public function test_paypal_sends_no_decimals_for_yen(): void
    {
        $this->enable('paypal');
        [$user, $invoice] = $this->invoice('JPY');
        $this->fake([
            '*oauth2/token' => Http::response(['access_token' => 't']),
            '*v2/checkout/orders' => Http::response(['id' => 'O1', 'links' => [['rel' => 'payer-action', 'href' => 'https://paypal.test/a']]]),
        ]);

        $this->pay($user, $invoice, 'paypal');

        Http::assertSent(fn ($q) => str_contains($q->url(), '/v2/checkout/orders') && $q['purchase_units'][0]['amount']['value'] === '1501');
    }

    /** provider, currency, response of the charge, sent field, expected value */
    public static function regionalAmounts(): array
    {
        $mollie = ['id' => 'tr_1', '_links' => ['checkout' => ['href' => 'https://m.test']]];

        return [
            'mollie huf has decimals' => ['mollie', 'HUF', $mollie, 'amount.value', '1500.40'],
            'mollie yen rounds up' => ['mollie', 'JPY', $mollie, 'amount.value', '1501'],
            'barion huf rounds up' => ['barion', 'HUF', ['PaymentId' => 'abcdef1234567890', 'GatewayUrl' => 'https://b.test', 'Errors' => []], 'Transactions.0.Total', 1501],
        ];
    }

    /** @dataProvider regionalAmounts */
    public function test_regional_amounts(string $provider, string $currency, array $response, string $field, mixed $expected): void
    {
        $this->enable($provider);
        [$user, $invoice] = $this->invoice($currency);
        $this->fake(['api.mollie.com/*' => Http::response($response), 'api.barion.com/*' => Http::response($response)]);

        $this->pay($user, $invoice, $provider);

        Http::assertSent(fn ($q) => data_get($q->data(), $field) === $expected);
    }

    public function test_razorpay_retry_gets_a_new_reference_and_keeps_the_invoice_number(): void
    {
        $this->enable('razorpay');
        [$user, $invoice] = $this->invoice('INR');
        $this->fake(['api.razorpay.com/v1/payment_links' => Http::response(['id' => 'plink_1', 'short_url' => 'https://rzp.io/i/x'])]);

        $this->pay($user, $invoice, 'razorpay');
        $this->pay($user, $invoice->fresh(), 'razorpay');

        $sent = Http::recorded()->map(fn ($pair) => $pair[0]->data());
        $this->assertNotSame($sent[0]['reference_id'], $sent[1]['reference_id']);
        $this->assertLessThanOrEqual(40, strlen($sent[1]['reference_id']));
        $this->assertSame($invoice->number, $sent[1]['notes']['invoice']);
    }

    public function test_viva_reports_the_currency_of_the_transaction(): void
    {
        $this->enable('viva');
        $this->fake([
            '*connect/token' => Http::response(['access_token' => 't']),
            '*checkout/v2/transactions/*' => Http::response(['orderCode' => 1234567890123456, 'statusId' => 'F', 'amount' => 15, 'currencyCode' => 348, 'merchantTrns' => 'INV-1']),
        ]);

        $this->assertSame('HUF', $this->reconcile('viva', 'transaction', 'abcdefgh-1')[0]['currency']);
    }

    public function test_mercadopago_signature_uses_the_data_id_of_the_query_string(): void
    {
        $this->enable('mercadopago');
        $signature = hash_hmac('sha256', 'id:abc123;request-id:r1;ts:1;', 'whs');
        $request = Request::create('/api/webhooks/mercadopago?data.id=ABC123&type=payment', 'POST', [], [], [], [
            'HTTP_X_SIGNATURE' => "ts=1,v1={$signature}", 'HTTP_X_REQUEST_ID' => 'r1',
        ]);

        $this->assertTrue(app(GatewayManager::class)->mercadopago()->verifySignature($request));
    }

    public function test_mercadopago_payment_in_another_currency_is_not_applied(): void
    {
        $this->enable('mercadopago');
        [, $invoice] = $this->invoice();
        $this->fake(['api.mercadopago.com/v1/payments/9' => Http::response(['id' => 9, 'status' => 'approved', 'currency_id' => 'ARS', 'transaction_amount' => 1500.40, 'external_reference' => $invoice->number])]);

        [, $note] = app(MercadoPagoWebhookHandler::class)->handle('payment', '9');

        $this->assertStringContainsString('currency', $note);
        $this->assertNotSame(Invoice::PAID, $invoice->fresh()->status);
    }
}
