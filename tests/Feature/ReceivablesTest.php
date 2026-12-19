<?php

namespace Tests\Feature;

use App\Models\CatalogSetting;
use App\Models\Charge;
use App\Models\CommerceSetting;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Order;
use App\Models\Product;
use App\Models\ReceivableAccount;
use App\Models\User;
use App\Services\Receivables\Receivables;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

class ReceivablesTest extends TestCase
{
    use CreatesTestSchema;

    private User $owner;
    private Contact $contact;
    private string $paymentStatus = 'PENDING';
    private float $paymentValue = 50.0;
    private int $balanceStatus = 200;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        $this->owner = User::create(['name' => 'Acme', 'email' => 'o@t.dev', 'username' => 'o', 'password' => 'x'])->fresh();
        $this->owner->forceFill(['role' => 'admin'])->save();
        $this->contact = Contact::create(['user_id' => $this->owner->id, 'name' => 'Maria', 'contact' => '5595999990001', 'status' => 'ativo']);
        Http::fake(function ($req) {
            $u = $req->url();
            $m = $req->method();
            return match (true) {
                str_contains($u, '/finance/balance') => Http::response(['balance' => 0], $this->balanceStatus),
                str_contains($u, '/webhooks') => Http::response(['id' => 'wh1']),
                str_contains($u, '/customers') => Http::response(['id' => 'cus_1']),
                $m === 'POST' && str_ends_with($u, '/payments') => Http::response(['id' => 'pay_1', 'invoiceUrl' => 'https://asaas.test/i/1', 'bankSlipUrl' => 'https://asaas.test/b/1']),
                str_contains($u, '/pixQrCode') => Http::response(['encodedImage' => 'QUJD', 'payload' => '000201PIXCODE']),
                str_contains($u, '/identificationField') => Http::response(['identificationField' => '23793.38128 60000.000003']),
                $m === 'GET' && str_contains($u, '/payments/pay_1') => Http::response(['id' => 'pay_1', 'status' => $this->paymentStatus, 'value' => $this->paymentValue]),
                $m === 'DELETE' => Http::response(['deleted' => true]),
                default => Http::response([], 404),
            };
        });
    }

    private function connect(): ReceivableAccount
    {
        return app(Receivables::class)->connect($this->owner->id, str_repeat('k', 30), true);
    }

    public function test_connect_validates_key_hides_it_and_registers_webhook(): void
    {
        Sanctum::actingAs($this->owner);
        $r = $this->postJson('/api/v1/payments/account', ['api_key' => str_repeat('k', 30), 'sandbox' => true])->assertOk();
        $this->assertSame(40, strlen($r->json('data.webhook_token')));
        $this->assertStringContainsString('/api/webhooks/receivables/' . $this->owner->id, $r->json('data.webhook_url'));
        Http::assertSent(fn ($q) => str_contains($q->url(), 'api-sandbox.asaas.com') && str_contains($q->url(), '/webhooks') && $q['authToken'] === $r->json('data.webhook_token'));
        $this->assertStringNotContainsString(str_repeat('k', 30), json_encode($this->getJson('/api/v1/payments/account')->json()));
        $this->assertNotSame(str_repeat('k', 30), ReceivableAccount::first()->getRawOriginal('api_key')); // encrypted at rest
        $this->deleteJson('/api/v1/payments/account')->assertOk();
        $this->assertSame(0, ReceivableAccount::count());
    }

    public function test_refused_key_is_not_saved(): void
    {
        $this->balanceStatus = 401;
        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/payments/account', ['api_key' => str_repeat('x', 30)])->assertStatus(422);
        $this->assertSame(0, ReceivableAccount::count());
    }

    public function test_pix_and_boleto_charges_keep_code_and_line(): void
    {
        $this->connect();
        Sanctum::actingAs($this->owner);
        $p = $this->postJson('/api/v1/payments/charges', ['contact_id' => $this->contact->id, 'amount' => 50, 'method' => 'pix', 'description' => 'Plan'])->assertStatus(201);
        $this->assertSame('000201PIXCODE', $p->json('data.pix_payload'));
        $this->assertSame('pending', $p->json('data.status'));
        Charge::query()->delete();
        $b = $this->postJson('/api/v1/payments/charges', ['contact_id' => $this->contact->id, 'amount' => 50, 'method' => 'boleto', 'document' => '123.456.789-09'])->assertStatus(201);
        $this->assertSame('23793.38128 60000.000003', $b->json('data.boleto_line'));
        Http::assertSent(fn ($q) => str_contains($q->url(), '/customers') && ($q['cpfCnpj'] ?? null) === '12345678909');
        $this->postJson('/api/v1/payments/charges', ['contact_id' => $this->contact->id, 'amount' => 1])->assertStatus(422); // below the minimum
        $this->postJson('/api/v1/payments/charges', ['contact_id' => 999, 'amount' => 50])->assertStatus(404);
    }

    public function test_webhook_requires_token_rereads_the_payment_and_closes_the_order(): void
    {
        $acc = $this->connect();
        $s = CatalogSetting::for($this->owner->id);
        $s->fill(['enabled' => true])->save();
        $prod = Product::create(['user_id' => $this->owner->id, 'name' => 'Widget', 'price' => 50, 'active' => true]);
        $this->post("/s/{$s->slug}", ['name' => 'Maria', 'phone' => '5595999990001', 'items' => [$prod->id => 1]])->assertRedirect();
        $order = Order::first();

        // the customer generates the Pix on the thank-you page
        $this->post("/s/{$s->slug}/thanks/{$order->token}/pay", ['method' => 'pix'])->assertRedirect();
        $charge = Charge::first();
        $this->assertSame($order->id, $charge->order_id);
        $this->get("/s/{$s->slug}/thanks/{$order->token}")->assertOk()->assertSee('000201PIXCODE')->assertSee('QUJD');
        $this->post("/s/{$s->slug}/thanks/{$order->token}/pay", ['method' => 'pix'])->assertRedirect();
        $this->assertSame(1, Charge::count()); // no second open charge

        $url = '/api/webhooks/receivables/' . $this->owner->id;
        $ev = ['event' => 'PAYMENT_RECEIVED', 'payment' => ['id' => 'pay_1']];
        $this->postJson($url, $ev)->assertStatus(401);
        $this->postJson($url, $ev, ['asaas-access-token' => 'wrong'])->assertStatus(401);

        $this->paymentStatus = 'PENDING'; // a forged "received" for a payment that is not paid does nothing
        $this->postJson($url, $ev, ['asaas-access-token' => $acc->webhook_token])->assertOk();
        $this->assertSame('pending', $charge->fresh()->status);

        $this->paymentStatus = 'RECEIVED';
        $this->paymentValue = 10.0; // paid less than asked
        $this->postJson($url, $ev, ['asaas-access-token' => $acc->webhook_token])->assertOk();
        $this->assertSame('pending', $charge->fresh()->status);

        $this->paymentValue = 50.0;
        $this->postJson($url, $ev, ['asaas-access-token' => $acc->webhook_token])->assertOk();
        $this->assertSame('paid', $charge->fresh()->status);
        $this->assertSame('paid', $order->fresh()->status);
        $this->assertSame('won', Deal::find($order->deal_id)->status);
        $this->postJson($url, $ev, ['asaas-access-token' => $acc->webhook_token])->assertOk(); // repeated notification is harmless
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('notifications')->where('notifiable_id', $this->owner->id)->where('data', 'like', '%Payment received%')->count());
    }

    public function test_cancel_and_overdue_and_reminders_follow_the_dunning_offsets(): void
    {
        $this->connect();
        $c = app(Receivables::class)->charge($this->owner->id, $this->contact, 50, ['method' => 'pix', 'due_days' => 2]);
        CommerceSetting::for($this->owner->id)->fill(['dunning_enabled' => true, 'dunning_days' => '-2,0'])->save();
        // no conversation with the customer: nothing is sent and nothing is marked as reminded
        $this->assertSame(0, app(Receivables::class)->remind($c->due_date->copy()->subDays(2)));
        $this->assertEmpty($c->fresh()->reminders);

        Sanctum::actingAs($this->owner);
        $this->postJson("/api/v1/payments/charges/{$c->id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->postJson("/api/v1/payments/charges/{$c->id}/cancel")->assertOk();
        $c->update(['status' => 'paid']);
        $this->postJson("/api/v1/payments/charges/{$c->id}/cancel")->assertStatus(422);
    }

    public function test_screens_mcp_tools_and_events(): void
    {
        $this->connect();
        $this->actingAs($this->owner)->get('/sales-ops/payments')->assertOk()->assertSee('Asaas');
        $this->actingAs($this->owner)->post('/sales-ops/do/charge.create', ['contact_id' => $this->contact->id, 'amount' => 50, 'method' => 'pix', 'send' => 0])->assertSessionHas('success');
        $this->assertSame(1, Charge::count());
        $names = collect(\App\Services\Api\ToolRegistry::definitions(true))->pluck('function.name');
        foreach (['get_payment_account', 'connect_payment_account', 'disconnect_payment_account', 'create_charge', 'list_charges', 'get_charge', 'send_charge', 'cancel_charge'] as $t) {
            $this->assertTrue($names->contains($t), $t);
        }
        $this->assertContains('payment.received', \App\Services\Webhooks\OutboundWebhooks::EVENTS);
    }
}
