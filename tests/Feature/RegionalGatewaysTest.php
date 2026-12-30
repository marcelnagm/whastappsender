<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\PaymentGateway;
use App\Models\Plan;
use App\Models\User;
use App\Services\Billing\SubscriptionService;
use App\Services\Payments\GatewayManager;
use App\Services\Payments\LocalGateway;
use App\Services\Payments\PayRequest;
use App\Services\Payments\PaymentResult;
use App\Services\Payments\PaymentService;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** The regional gateways (one or more per language of the system). Every provider call is faked. */
class RegionalGatewaysTest extends TestCase
{
    use CreatesTestSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        Notification::fake();
        Cache::flush();
        config(['billing.enabled' => true, 'app.url' => 'https://painel.test', 'queue.default' => 'sync']);
        $this->withoutMiddleware([\App\Http\Middleware\VerifyCsrfToken::class, \Illuminate\Routing\Middleware\ThrottleRequests::class]);
    }

    private function enable(string $provider, array $over = [], array $settings = []): void
    {
        $key = null;
        if ($provider === 'antom') {
            openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]), $key);
        }
        $g = PaymentGateway::for($provider);
        $g->forceFill(array_merge(['enabled' => true, 'access_token' => $key ?: 'k-' . $provider, 'public_key' => '12345', 'webhook_secret' => 'whs'], $over));
        $g->settings = array_merge(PaymentGateway::DEFAULTS, ['payee_email' => 'shop@t.dev'], $settings);
        $g->save();
    }

    private function invoice(string $currency, int $cents = 150000): array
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

    private function pay(User $user, Invoice $invoice, string $provider): PaymentResult
    {
        return app(PaymentService::class)->pay($user, $invoice, new PayRequest('card', false, 'ana@t.dev', 'Ana Silva', ''), $provider);
    }

    public function test_every_language_of_the_system_has_a_gateway(): void
    {
        $covered = collect(config('payments.providers'))->flatMap(fn ($p) => $p['langs'] ?? [])->unique();

        $this->assertSame([], array_values(array_diff(array_keys(config('languages.supported')), $covered->all())));
        foreach (PaymentGateway::PROVIDERS as $provider) {
            $this->assertNotEmpty(config("payments.providers.$provider.langs"), $provider);
            $this->assertSame($provider, app(GatewayManager::class)->driver($provider)->name());
        }
    }

    public function test_incomplete_credentials_keep_a_gateway_off(): void
    {
        $this->enable('paytr', ['webhook_secret' => null]);   // merchant salt required
        $this->enable('barion', [], ['payee_email' => '']);
        $this->enable('razorpay', ['public_key' => null]);
        $this->enable('mollie', ['public_key' => null]);      // needs only the key

        $this->assertSame(['mollie'], array_keys(app(GatewayManager::class)->ready()));
        $this->assertSame(['card'], app(GatewayManager::class)->driver('mollie')->methods(), 'no Pix');
    }

    /** provider => [currency, fake responses of the charge, expected id, piece of the redirect url] */
    public static function charges(): array
    {
        return [
            'razorpay' => ['razorpay', 'INR', ['api.razorpay.com/v1/payment_links' => ['id' => 'plink_1', 'short_url' => 'https://rzp.io/i/x']], 'plink_1', 'rzp.io'],
            'mollie' => ['mollie', 'EUR', ['api.mollie.com/v2/payments' => ['id' => 'tr_abc', '_links' => ['checkout' => ['href' => 'https://pay.mollie.com/x']]]], 'tr_abc', 'mollie.com'],
            'yookassa' => ['yookassa', 'RUB', ['api.yookassa.ru/v3/payments' => ['id' => 'yk1', 'confirmation' => ['confirmation_url' => 'https://yoomoney.ru/x']]], 'yk1', 'yoomoney'],
            'tap' => ['tap', 'SAR', ['api.tap.company/v2/charges' => ['id' => 'chg_1', 'transaction' => ['url' => 'https://tap.test/x']]], 'chg_1', 'tap.test'],
            'paytabs' => ['paytabs', 'AED', ['secure.paytabs.com/payment/request' => ['tran_ref' => 'TST1', 'redirect_url' => 'https://secure.paytabs.com/p/1']], 'TST1', 'paytabs'],
            'xendit' => ['xendit', 'IDR', ['api.xendit.co/v2/invoices' => ['id' => 'xi1', 'invoice_url' => 'https://checkout.xendit.co/x']], 'xi1', 'xendit'],
            'payu' => ['payu', 'PLN', ['*oauth/authorize' => ['access_token' => 't'], '*api/v2_1/orders' => ['orderId' => 'PU1', 'redirectUri' => 'https://secure.payu.com/pay/1']], 'PU1', 'payu.com'],
            'komoju' => ['komoju', 'JPY', ['komoju.com/api/v1/sessions' => ['id' => 'ks1', 'session_url' => 'https://komoju.com/sessions/ks1']], 'ks1', 'komoju'],
            'paytr' => ['paytr', 'TRY', ['www.paytr.com/odeme/api/get-token' => ['status' => 'success', 'token' => 'tok9']], null, 'guvenli/tok9'],
            'vnpay' => ['vnpay', 'VND', [], null, 'vnp_SecureHash='],
            'sslcommerz' => ['sslcommerz', 'BDT', ['*gwprocess/v4/api.php' => ['status' => 'SUCCESS', 'GatewayPageURL' => 'https://pay.sslcommerz.com/x']], null, 'sslcommerz'],
            'barion' => ['barion', 'HUF', ['api.barion.com/v2/Payment/Start' => ['PaymentId' => 'abcdef1234567890', 'GatewayUrl' => 'https://secure.barion.com/Pay?id=1', 'Errors' => []]], 'abcdef1234567890', 'barion.com'],
            'viva' => ['viva', 'EUR', ['*connect/token' => ['access_token' => 't'], '*checkout/v2/orders' => ['orderCode' => '1234567890123456']], '1234567890123456', 'web/checkout?ref=1234567890123456'],
            'liqpay' => ['liqpay', 'UAH', [], null, 'liqpay.ua/api/3/checkout?data='],
            'antom' => ['antom', 'CNY', ['open-sea-global.alipay.com/ams/api/v1/payments/pay' => ['result' => ['resultStatus' => 'U'], 'normalUrl' => 'https://global.alipay.com/x']], null, 'alipay.com'],
            'safepay' => ['safepay', 'PKR', ['api.getsafepay.com/order/v1/init' => ['data' => ['token' => 'track_1']]], 'track_1', 'beacon=track_1'],
        ];
    }

    /** @dataProvider charges */
    public function test_charge_sends_the_customer_to_the_hosted_page(string $provider, string $currency, array $responses, ?string $id, string $url): void
    {
        $this->enable($provider);
        [$user, $invoice] = $this->invoice($currency);
        $this->fake(array_map(fn ($body) => Http::response($body), $responses));

        $result = $this->pay($user, $invoice, $provider);

        $this->assertSame(PaymentResult::PENDING, $result->status, $result->message);
        $this->assertStringContainsString($url, $result->redirectUrl);
        $invoice->refresh();
        $this->assertNotEmpty($invoice->gateway_invoice_id);
        if ($id) {
            $this->assertSame($id, $invoice->gateway_invoice_id);
        }
        $this->assertTrue(app(GatewayManager::class)->driver($provider)->supportsCurrency($currency));
        $this->assertFalse(app(GatewayManager::class)->driver($provider)->supportsCurrency('XXX'));
    }

    public function test_refused_credentials_give_a_safe_message(): void
    {
        $this->enable('razorpay');
        [$user, $invoice] = $this->invoice('INR');
        $this->fake(['api.razorpay.com/*' => Http::response(['error' => ['description' => 'bad key']], 401)]);

        $result = $this->pay($user, $invoice, 'razorpay');

        $this->assertSame(PaymentResult::ERROR, $result->status);
        $this->assertStringNotContainsString('k-razorpay', $result->message);
    }

    public function test_signed_razorpay_webhook_settles_after_rereading_the_link(): void
    {
        $this->enable('razorpay');
        [, $invoice] = $this->invoice('INR');
        $this->fake(['api.razorpay.com/v1/payment_links/plink_1' => Http::response(['status' => 'paid', 'amount_paid' => 150000, 'currency' => 'INR', 'reference_id' => $invoice->number])]);
        $body = json_encode(['event' => 'payment_link.paid', 'payload' => ['payment_link' => ['entity' => ['id' => 'plink_1']]]]);
        $server = fn (string $signature) => ['CONTENT_TYPE' => 'application/json', 'HTTP_X_RAZORPAY_SIGNATURE' => $signature];

        $this->call('POST', '/api/webhooks/razorpay', [], [], [], $server('forged'), $body)->assertStatus(401);
        $this->assertNotSame(Invoice::PAID, $invoice->fresh()->status);

        $this->call('POST', '/api/webhooks/razorpay', [], [], [], $server(hash_hmac('sha256', $body, 'whs')), $body)->assertOk();
        $this->assertSame(Invoice::PAID, $invoice->fresh()->status);
    }

    public function test_underpayment_or_other_currency_is_not_applied(): void
    {
        $this->enable('mollie', ['webhook_secret' => null]);
        [, $invoice] = $this->invoice('EUR');
        $this->fake(['api.mollie.com/v2/payments/tr_low' => Http::response(['status' => 'paid', 'amount' => ['value' => '1.00', 'currency' => 'EUR'], 'metadata' => ['invoice' => $invoice->number]])]);

        $this->post('/api/webhooks/mollie', ['id' => 'tr_low'])->assertOk();

        $this->assertNotSame(Invoice::PAID, $invoice->fresh()->status);
    }

    public function test_paytr_hash_is_required_and_answered_with_ok(): void
    {
        $this->enable('paytr');
        [$user, $invoice] = $this->invoice('TRY');
        $this->fake(['www.paytr.com/odeme/api/get-token' => Http::response(['status' => 'success', 'token' => 't'])]);
        $this->pay($user, $invoice, 'paytr');
        $oid = $invoice->fresh()->gateway_invoice_id;
        $data = ['merchant_oid' => $oid, 'status' => 'success', 'total_amount' => '150000'];

        $this->post('/api/webhooks/paytr', $data + ['hash' => 'nope'])->assertStatus(401);
        $hash = base64_encode(hash_hmac('sha256', $oid . 'whs' . 'success150000', 'k-paytr', true));
        $this->assertSame('OK', $this->post('/api/webhooks/paytr', $data + ['hash' => $hash])->assertOk()->getContent());

        $this->assertSame(Invoice::PAID, $invoice->fresh()->status);
    }

    public function test_vnpay_ipn_arrives_as_a_signed_get(): void
    {
        $this->enable('vnpay');
        [$user, $invoice] = $this->invoice('VND');
        $this->pay($user, $invoice, 'vnpay');
        $params = ['vnp_Amount' => '150000', 'vnp_ResponseCode' => '00', 'vnp_TransactionStatus' => '00', 'vnp_TxnRef' => $invoice->fresh()->gateway_invoice_id];
        ksort($params);
        $params['vnp_SecureHash'] = hash_hmac('sha512', http_build_query($params), 'k-vnpay');

        $this->get('/api/webhooks/vnpay?' . http_build_query($params))->assertOk()->assertJson(['RspCode' => '00']);

        $this->assertSame(Invoice::PAID, $invoice->fresh()->status);
    }

    public function test_liqpay_callback_signature(): void
    {
        $this->enable('liqpay');
        [$user, $invoice] = $this->invoice('UAH');
        $this->pay($user, $invoice, 'liqpay');
        $oid = $invoice->fresh()->gateway_invoice_id;
        $this->fake(['www.liqpay.ua/api/request' => Http::response(['status' => 'success', 'amount' => 1500, 'currency' => 'UAH'])]);
        $data = base64_encode(json_encode(['order_id' => $oid]));

        $this->post('/api/webhooks/liqpay', ['data' => $data, 'signature' => 'x'])->assertStatus(401);
        $this->post('/api/webhooks/liqpay', ['data' => $data, 'signature' => base64_encode(hash('sha3-256', 'k-liqpay' . $data . 'k-liqpay', true))])->assertOk();

        $this->assertSame(Invoice::PAID, $invoice->fresh()->status);
    }

    public function test_viva_url_validation_and_unsupported_get(): void
    {
        $this->enable('viva');
        $this->get('/api/webhooks/viva')->assertOk()->assertExactJson(['Key' => 'whs']);
        $this->enable('tap');
        $this->get('/api/webhooks/tap')->assertStatus(405);
    }

    public function test_return_hop_and_invoice_page_without_cpf(): void
    {
        $this->enable('mollie');
        [$user, $invoice] = $this->invoice('EUR');

        $this->post("/billing/return/{$invoice->id}")->assertStatus(303)->assertRedirect(route('billing.invoice', $invoice));
        $this->actingAs($user)->get(route('billing.invoice', $invoice))->assertOk()->assertSee('id="mCard"', false)->assertDontSee('name="document"', false);

        $this->fake(['api.mollie.com/v2/payments' => Http::response(['id' => 'tr_z', '_links' => ['checkout' => ['href' => 'https://pay.mollie.com/z']]])]);
        $this->actingAs($user)->post(route('billing.pay', $invoice), ['method' => 'card', 'gateway' => 'mollie'])->assertRedirect('https://pay.mollie.com/z');
    }

    public function test_admin_saves_extra_fields_and_sees_the_tab(): void
    {
        $admin = User::create(['name' => 'Root', 'email' => 'r@t.dev', 'username' => 'root', 'password' => 'x']);
        $admin->forceFill(['role' => 'admin'])->save();

        $this->actingAs($admin->fresh())->post(route('admin.gateway.update'), [
            'provider' => 'barion', 'enabled' => 1, 'access_token' => 'pos', 'payee_email' => 'a@b.hu', 'currencies' => 'huf, eur', 'card_enabled' => 1, 'pix_expiration_minutes' => 1440,
        ])->assertRedirect();

        $this->assertSame(['HUF', 'EUR'], app(GatewayManager::class)->driver('barion')->currencies());
        $this->actingAs($admin->fresh())->get(route('admin.gateway.edit', ['provider' => 'barion']))->assertOk()->assertSee('name="payee_email"', false);
        foreach (PaymentGateway::PROVIDERS as $provider) {
            $this->actingAs($admin->fresh())->get(route('admin.gateway.edit', ['provider' => $provider]))->assertOk();
        }
    }

    public function test_admins_list_gateways_without_credentials(): void
    {
        $this->enable('razorpay');
        $admin = User::create(['name' => 'Root', 'email' => 'r@t.dev', 'username' => 'root', 'password' => 'x']);
        $admin->forceFill(['role' => 'admin'])->save();
        \Laravel\Sanctum\Sanctum::actingAs($admin->fresh(), ['*']);

        $response = $this->getJson('/api/v1/admin/payment-gateways')->assertOk();

        $this->assertStringNotContainsString('k-razorpay', $response->getContent());
        $row = collect($response->json('data'))->firstWhere('provider', 'razorpay');
        $this->assertTrue($row['ready']);
        $this->assertSame(['INR'], $row['currencies']);
    }

    public function test_liqpay_uses_api_version_7(): void
    {
        $this->enable('liqpay');
        [$user, $invoice] = $this->invoice('UAH');

        parse_str((string) parse_url($this->pay($user, $invoice, 'liqpay')->redirectUrl, PHP_URL_QUERY), $query);

        $this->assertSame(7, json_decode(base64_decode($query['data']), true)['version']);
        $this->assertSame(base64_encode(hash('sha3-256', 'k-liqpay' . $query['data'] . 'k-liqpay', true)), $query['signature']);
    }

    public function test_komoju_and_antom_amounts_use_the_smallest_currency_unit(): void
    {
        $this->enable('komoju', [], ['currencies' => 'JPY,USD']);
        $this->enable('antom', [], ['currencies' => 'JPY']);
        [$user, $invoice] = $this->invoice('USD', 1234);
        $this->fake([
            'komoju.com/api/v1/sessions' => Http::response(['id' => 'ks1', 'session_url' => 'https://komoju.com/sessions/ks1']),
            'komoju.com/api/v1/payments/p1' => Http::response(['status' => 'captured', 'session' => 'ks1', 'amount' => 1234, 'currency' => 'USD']),
            '*payments/pay' => Http::response(['normalUrl' => 'https://global.alipay.com/x']),
            '*payments/inquiryPayment' => Http::response(['result' => ['resultStatus' => 'S'], 'paymentStatus' => 'SUCCESS', 'paymentAmount' => ['value' => '1500', 'currency' => 'JPY']]),
        ]);
        $manager = app(GatewayManager::class);

        $this->pay($user, $invoice, 'komoju');
        Http::assertSent(fn ($r) => str_contains($r->url(), '/sessions') && $r['amount'] === 1234);
        $this->assertSame(1234, $manager->driver('komoju')->reconcile('payment.captured', 'p1')[0]['amount_cents']);

        $invoice->forceFill(['currency' => 'JPY', 'amount_cents' => 150000])->save();
        $this->pay($user, $invoice->fresh(), 'antom');
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/payments/pay') && $r['paymentAmount']['value'] === '1500');
        $this->assertSame(150000, $manager->driver('antom')->reconcile('PAYMENT_RESULT', 'x')[0]['amount_cents']);
    }

    public function test_sslcommerz_session_sends_the_mandatory_postcode(): void
    {
        $this->enable('sslcommerz');
        [$user, $invoice] = $this->invoice('BDT');
        $this->fake(['*gwprocess/v4/api.php' => Http::response(['status' => 'SUCCESS', 'GatewayPageURL' => 'https://pay.sslcommerz.com/x'])]);

        $this->pay($user, $invoice, 'sslcommerz');

        Http::assertSent(fn ($r) => $r['cus_postcode'] === 'N/A');
    }

    public function test_paytabs_approved_refund_is_not_a_payment(): void
    {
        $this->enable('paytabs');
        [, $invoice] = $this->invoice('AED');
        $this->fake(['secure.paytabs.com/payment/query' => Http::response([
            'tran_type' => 'Refund', 'cart_id' => $invoice->number, 'cart_amount' => '1500.00', 'cart_currency' => 'AED', 'payment_result' => ['response_status' => 'A'],
        ])]);

        $this->post('/api/webhooks/paytabs?secret=whs', ['tran_ref' => 'TST1'])->assertOk();

        $this->assertNotSame(Invoice::PAID, $invoice->fresh()->status);
    }

    public function test_paytr_payment_in_another_currency_is_not_applied(): void
    {
        $this->enable('paytr');
        [, $invoice] = $this->invoice('USD');
        $invoice->forceFill(['gateway_invoice_id' => 'oid1'])->save();
        $hash = base64_encode(hash_hmac('sha256', 'oid1whssuccess150000', 'k-paytr', true));

        $this->post('/api/webhooks/paytr', ['merchant_oid' => 'oid1', 'status' => 'success', 'total_amount' => '150000', 'currency' => 'TL', 'hash' => $hash])->assertOk();

        $this->assertNotSame(Invoice::PAID, $invoice->fresh()->status);
    }

    public function test_safepay_signature_covers_the_body_and_the_amount_is_checked(): void
    {
        $this->enable('safepay');
        [, $invoice] = $this->invoice('PKR');
        $invoice->forceFill(['gateway_invoice_id' => 'track_1'])->save();
        $body = fn (int $amount) => json_encode(['type' => 'payment.succeeded', 'data' => ['tracker' => 'track_1', 'state' => 'TRACKER_ENDED', 'amount' => $amount, 'currency' => 'PKR']]);
        $send = fn (string $content, string $signature) => $this->call('POST', '/api/webhooks/safepay', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_SFPY_SIGNATURE' => $signature], $content);
        $sign = fn (string $content) => hash_hmac('sha512', $content, 'whs');

        // the old tracker-only signature and a tampered body are refused
        $send($body(150000), hash_hmac('sha512', 'track_1', 'whs'))->assertStatus(401);
        $send($body(150000), $sign($body(100)))->assertStatus(401);
        $send($body(100), $sign($body(100)))->assertOk();
        $this->assertNotSame(Invoice::PAID, $invoice->fresh()->status);

        $send($body(150000), $sign($body(150000)))->assertOk();
        $this->assertSame(Invoice::PAID, $invoice->fresh()->status);
    }

    public function test_paytabs_cancelled_transaction_is_failed(): void
    {
        $this->enable('paytabs');
        $this->fake(['secure.paytabs.com/payment/query' => Http::response(['tran_type' => 'Sale', 'payment_result' => ['response_status' => 'C']])]);

        $this->assertSame('failed', app(GatewayManager::class)->driver('paytabs')->reconcile('transaction', 'TST1')[0]['status']);
    }
}
