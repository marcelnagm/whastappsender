<?php

namespace Tests\Feature;

use App\Models\Commission;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Contract;
use App\Models\Deal;
use App\Models\Partner;
use App\Models\Task;
use App\Models\User;
use App\Services\Accounts\AccountTree;
use App\Services\Accounts\Contracts;
use App\Services\Partners\Commissions;
use App\Services\Partners\Partners;
use App\Services\Pipeline\DealItems;
use App\Services\Pipeline\SalesPipeline;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

class AccountsContractsPartnersTest extends TestCase
{
    use CreatesTestSchema;

    private User $owner;
    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        $this->owner = User::create(['name' => 'Acme', 'email' => 'o@t.dev', 'username' => 'o', 'password' => 'x'])->fresh();
        $this->owner->forceFill(['role' => 'admin'])->save();
        $this->agent = User::create(['name' => 'Ana', 'email' => 'a@t.dev', 'username' => 'a', 'password' => 'x']);
        $this->agent->forceFill(['parent_user_id' => $this->owner->id, 'team_role' => 'agent', 'active' => true])->save();
        $this->agent = $this->agent->fresh();
    }

    private function deal(float $value = 1000, array $extra = []): Deal
    {
        $f = app(SalesPipeline::class);
        $c = Contact::create(['user_id' => $this->owner->id, 'name' => 'Cliente', 'contact' => '5511900000000']);
        $d = $f->open($f->defaultFor($this->owner), ['title' => 'Venda', 'contact_id' => $c->id] + $extra);
        app(DealItems::class)->add($d, ['name' => 'Plano', 'unit_price' => $value, 'quantity' => 1]);

        return $d->fresh();
    }

    private function win(Deal $d): void
    {
        $won = \App\Models\PipelineStage::where('pipeline_id', $d->pipeline_id)->where('kind', 'won')->first();
        app(SalesPipeline::class)->move($d, $won);
    }

    // ---- account tree

    public function test_parent_child_rollup_and_loop_protection(): void
    {
        $hq = Company::create(['user_id' => $this->owner->id, 'name' => 'Matriz']);
        $fil = Company::create(['user_id' => $this->owner->id, 'name' => 'Filial']);
        $t = app(AccountTree::class);
        $t->setParent($fil, $hq->id);
        Deal::unguard();
        $d = $this->deal(500);
        $d->company_id = $fil->id;
        $d->save();
        Deal::reguard();

        $tree = $t->tree($hq);
        $this->assertSame('Filial', $tree['children'][0]['name']);
        $this->assertSame(500.0, $tree['group_open_value']);
        $this->assertSame(0.0, $tree['open_value']);

        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $t->setParent($hq, $fil->id);
    }

    public function test_buying_role_validated_and_rest(): void
    {
        Sanctum::actingAs($this->owner);
        $c = Contact::create(['user_id' => $this->owner->id, 'name' => 'Rui', 'contact' => '5511911112222']);
        $this->putJson("/api/v1/salesops/contacts/{$c->id}/buying-role", ['role' => 'decision_maker'])->assertOk()->assertJsonPath('data.buying_role', 'decision_maker');
        $this->putJson("/api/v1/salesops/contacts/{$c->id}/buying-role", ['role' => 'boss'])->assertStatus(422);
        $co = Company::create(['user_id' => $this->owner->id, 'name' => 'Z']);
        $this->getJson("/api/v1/salesops/companies/{$co->id}/tree")->assertOk()->assertJsonPath('data.name', 'Z');
    }

    // ---- contracts

    public function test_contract_flow_sign_hash_and_tamper_detection(): void
    {
        Sanctum::actingAs($this->owner);
        $deal = $this->deal(1200);
        $made = $this->postJson('/api/v1/salesops/contracts', ['deal_id' => $deal->id, 'term_months' => 12, 'adjustment_pct' => 5, 'auto_renew' => true])->assertCreated()->json('data');
        $this->assertSame(1, $made['number']);
        $this->get('/c/' . $made['token'])->assertNotFound(); // draft is not public

        $this->postJson("/api/v1/salesops/contracts/{$made['id']}/send")->assertOk()->assertJsonPath('data.status', 'sent');
        $this->get('/c/' . $made['token'])->assertOk()->assertSee('CONTRACT No. 1');
        $this->post('/c/' . $made['token'] . '/sign', ['name' => 'Joao Silva'])->assertSessionHasErrors('agree');
        $this->post('/c/' . $made['token'] . '/sign', ['name' => 'Joao Silva', 'agree' => 1])->assertRedirect();

        $c = Contract::find($made['id']);
        $this->assertSame('signed', $c->status);
        $this->assertSame(64, strlen($c->signed_hash));
        $this->assertTrue(app(Contracts::class)->intact($c));
        $this->post('/c/' . $made['token'] . '/sign', ['name' => 'Outro Nome', 'agree' => 1])->assertStatus(422);

        $c->update(['body' => $c->body . ' (changed)']);
        $this->assertFalse(app(Contracts::class)->intact($c->fresh()));
    }

    public function test_renewals_warn_renew_with_adjustment_and_expire(): void
    {
        $s = app(Contracts::class);
        $deal = $this->deal(1000);
        $mk = function (array $o) use ($s, $deal) {
            $c = $s->createFromDeal($this->owner, $deal, $o);
            $c->update(['status' => 'signed'] + $o);

            return $c;
        };
        $soon = $mk(['ends_on' => today()->addDays(10), 'notice_days' => 30]);
        $auto = $mk(['ends_on' => today()->subDay(), 'auto_renew' => true, 'adjustment_pct' => 10, 'term_months' => 12]);
        $gone = $mk(['ends_on' => today()->subDay(), 'auto_renew' => false]);

        $r = $s->renewals();
        $this->assertSame(['notified' => 1, 'renewed' => 1, 'expired' => 1], $r);
        $this->assertNotNull($soon->fresh()->notified_at);
        $this->assertSame(1100.0, (float) $auto->fresh()->total);
        $this->assertSame(1, $auto->fresh()->renewals);
        $this->assertSame('expired', $gone->fresh()->status);
        $this->assertSame(['notified' => 0, 'renewed' => 0, 'expired' => 0], $s->renewals());
    }

    // ---- custom objects and field permissions

    public function test_custom_object_validation_records_and_hidden_fields(): void
    {
        Sanctum::actingAs($this->owner);
        $this->putJson('/api/v1/salesops/objects', ['key' => 'imovel', 'name' => 'Imovel', 'fields' => [
            ['key' => 'endereco', 'label' => 'Endereco', 'type' => 'text', 'required' => true],
            ['key' => 'valor', 'label' => 'Valor', 'type' => 'number'],
            ['key' => 'tipo', 'label' => 'Tipo', 'type' => 'select', 'options' => ['casa', 'apto']],
        ]])->assertCreated();
        $this->putJson('/api/v1/salesops/objects', ['key' => 'Bad Key', 'name' => 'x', 'fields' => [['key' => 'a']]])->assertStatus(422);

        $c = Contact::create(['user_id' => $this->owner->id, 'name' => 'Rui', 'contact' => '5511911112222']);
        $this->postJson('/api/v1/salesops/objects/imovel/records', ['data' => ['valor' => 10]])->assertStatus(422); // required
        $this->postJson('/api/v1/salesops/objects/imovel/records', ['data' => ['endereco' => 'Rua A', 'tipo' => 'casa', 'valor' => 'abc']])->assertStatus(422);
        $rec = $this->postJson('/api/v1/salesops/objects/imovel/records', ['data' => ['endereco' => 'Rua A', 'tipo' => 'casa', 'valor' => 350000], 'contact_id' => $c->id])->assertCreated()->json('data');
        $this->putJson("/api/v1/salesops/records/{$rec['id']}", ['data' => ['valor' => 400000]])->assertOk()->assertJsonPath('data.data.valor', 400000)->assertJsonPath('data.data.endereco', 'Rua A');

        $this->putJson('/api/v1/salesops/field-permissions', ['entity' => 'custom:imovel', 'field' => 'valor', 'hidden_for' => ['agent']])->assertOk();
        $this->putJson('/api/v1/salesops/field-permissions', ['entity' => 'custom:imovel', 'field' => 'nope', 'hidden_for' => ['agent']])->assertStatus(422);
        $this->getJson('/api/v1/salesops/objects/imovel/records')->assertOk()->assertJsonPath('data.records.0.data.valor', 400000);

        Sanctum::actingAs($this->agent);
        $this->getJson('/api/v1/salesops/objects/imovel/records')->assertOk()->assertJsonMissingPath('data.records.0.data.valor')->assertJsonPath('data.records.0.data.endereco', 'Rua A');
    }

    // ---- calendar

    public function test_calendar_feed_url_rotation_and_ics_content(): void
    {
        Sanctum::actingAs($this->owner);
        Task::create(['user_id' => $this->owner->id, 'title' => 'Ligar, hoje; urgente', 'due_at' => now()->addDay(), 'assigned_to' => $this->owner->id]);
        Task::create(['user_id' => $this->owner->id, 'title' => 'Concluida', 'due_at' => now()->addDay(), 'done_at' => now()]);

        $url = $this->getJson('/api/v1/salesops/calendar')->assertOk()->json('data.url');
        $this->assertSame($url, $this->getJson('/api/v1/salesops/calendar')->json('data.url'));
        $path = parse_url($url, PHP_URL_PATH);
        $res = $this->get($path)->assertOk();
        $this->assertStringContainsString('text/calendar', $res->headers->get('Content-Type'));
        $ics = $res->getContent();
        $this->assertStringContainsString('BEGIN:VCALENDAR', $ics);
        $this->assertStringContainsString('SUMMARY:Ligar\\, hoje\; urgente', $ics);
        $this->assertStringNotContainsString('Concluida', $ics);

        $new = $this->getJson('/api/v1/salesops/calendar?rotate=1')->json('data.url');
        $this->assertNotSame($url, $new);
        $this->get($path)->assertNotFound();
        $this->get('/ical/' . str_repeat('a', 40) . '.ics')->assertNotFound();
    }

    // ---- partners and commissions

    public function test_partner_registration_conflicts_approval_and_commissions(): void
    {
        $s = app(Partners::class);
        $p1 = $s->create($this->owner->id, ['name' => 'Rev A', 'commission_pct' => 10]);
        $p2 = $s->create($this->owner->id, ['name' => 'Rev B', 'commission_pct' => 5]);

        // public endpoint
        $this->postJson('/api/public/partner/registrations', ['name' => 'Lead', 'phone' => '5592988887777'])->assertStatus(401);
        $r = $this->postJson('/api/public/partner/registrations', ['name' => 'Lead', 'phone' => '+55 92 98888-7777', 'company' => 'ACME'], ['X-Partner-Key' => $p1->api_key])->assertCreated()->json('data');
        $this->assertSame('pending', $r['status']);

        Sanctum::actingAs($this->owner);
        $this->postJson("/api/v1/salesops/partner-registrations/{$r['id']}/approve")->assertOk()->assertJsonPath('data.status', 'approved');
        $deal = Deal::where('source', 'partner')->first();
        $this->assertSame($p1->id, (int) $deal->partner_id);

        // the same number from another partner is under review and never approved silently; existing contact also conflicts
        $dup = $this->postJson('/api/public/partner/registrations', ['name' => 'Lead', 'phone' => '5592988887777'], ['X-Partner-Key' => $p2->api_key])->assertCreated()->json('data');
        $this->assertSame('under_review', $dup['status']);
        $this->assertSame('conflict', \App\Models\PartnerRegistration::find($dup['id'])->status);

        // commissions when won: partner 10% + seller 3%
        $this->putJson('/api/v1/salesops/commission-settings', ['seller_pct' => 3])->assertOk();
        app(DealItems::class)->add($deal, ['name' => 'Plano', 'unit_price' => 2000, 'quantity' => 1]);
        $deal->update(['assigned_to' => $this->agent->id, 'value' => 2000]);
        $this->win($deal->fresh());

        $rows = Commission::where('deal_id', $deal->id)->get();
        $this->assertCount(2, $rows);
        $this->assertSame(200.0, (float) $rows->firstWhere('partner_id', $p1->id)->amount);
        $this->assertSame(60.0, (float) $rows->firstWhere('seller_id', $this->agent->id)->amount);
        $this->assertSame(0, app(Commissions::class)->generate($deal->fresh())); // idempotent

        $list = $this->getJson('/api/v1/salesops/commissions')->assertOk()->json('data');
        $this->assertEquals(260.0, $list['summary']['pending']);
        $this->postJson("/api/v1/salesops/commissions/{$rows[0]->id}/pay")->assertOk()->assertJsonPath('data.status', 'paid');
        $this->postJson("/api/v1/salesops/commissions/{$rows[0]->id}/pay")->assertStatus(422);
    }

    public function test_reopening_a_deal_cancels_pending_commissions(): void
    {
        $p = app(Partners::class)->create($this->owner->id, ['name' => 'R', 'commission_pct' => 10]);
        $deal = $this->deal(1000);
        $deal->partner_id = $p->id;
        $deal->save();
        $this->win($deal->fresh());
        $this->assertSame(1, Commission::where('deal_id', $deal->id)->where('status', 'pending')->count());

        $open = \App\Models\PipelineStage::where('pipeline_id', $deal->pipeline_id)->where('kind', 'open')->orderBy('position')->first();
        app(SalesPipeline::class)->move($deal->fresh(), $open);
        $this->assertSame(1, Commission::where('deal_id', $deal->id)->where('status', 'cancelled')->count());
    }

    public function test_agent_permissions_and_tools_registered(): void
    {
        Sanctum::actingAs($this->agent);
        $this->getJson('/api/v1/salesops/calendar')->assertOk();
        $this->getJson('/api/v1/salesops/contracts')->assertForbidden();
        $this->postJson('/api/v1/salesops/partners', ['name' => 'x'])->assertForbidden();
        $this->getJson('/api/v1/salesops/commissions')->assertForbidden();

        $names = json_encode(\App\Services\Api\ToolRegistry::definitions());
        foreach (['create_contract', 'define_custom_object', 'create_partner', 'approve_partner_registration', 'get_calendar_feed', 'get_account_tree'] as $tool) {
            $this->assertStringContainsString($tool, $names);
        }
    }
}
