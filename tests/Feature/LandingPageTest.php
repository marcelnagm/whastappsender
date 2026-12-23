<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\ContactForm;
use App\Models\ContactFormSubmission;
use App\Models\Deal;
use App\Models\LandingPage;
use App\Models\User;
use App\Services\Landing\LandingPages;
use App\Services\Pipeline\SalesPipeline;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** Landing pages: creation, public page, visit counting, source statistics, REST/MCP and the tab. */
class LandingPageTest extends TestCase
{
    use CreatesTestSchema;

    private User $owner;
    private ContactForm $form;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        Redis::spy();
        Queue::fake();
        Cache::flush();
        $this->owner = User::create(['name' => 'Loja X', 'email' => 'lp@t.dev', 'username' => 'lp', 'password' => 'x', 'role' => 'admin'])->fresh();
        $this->form = ContactForm::create(['user_id' => $this->owner->id, 'name' => 'Lead', 'title' => 'T', 'fields' => [['key' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true]], 'active' => true]);
        Sanctum::actingAs($this->owner);
    }

    private function make(array $o = []): array
    {
        return $this->postJson('/api/v1/landing-pages', $o + ['name' => 'Black Friday', 'headline' => 'Up to 50% off', 'contact_form_id' => $this->form->id])->assertCreated()->json('data');
    }

    public function test_create_slug_and_validation(): void
    {
        $a = $this->make();
        $this->assertSame('black-friday', $a['slug']);
        $this->assertSame('black-friday-2', $this->make()['slug']);
        $this->postJson('/api/v1/landing-pages', ['name' => 'X1', 'slug' => 'Bad Slug', 'headline' => 'H1', 'contact_form_id' => $this->form->id])->assertStatus(422);
        $this->postJson('/api/v1/landing-pages', ['name' => 'X1', 'slug' => 'black-friday', 'headline' => 'H1', 'contact_form_id' => $this->form->id])->assertStatus(422);
        $this->postJson('/api/v1/landing-pages', ['name' => 'X1', 'headline' => 'H1', 'contact_form_id' => $this->form->id, 'image_url' => 'http://x.test/a.png'])->assertStatus(422);
        $this->postJson('/api/v1/landing-pages', ['name' => 'X1', 'headline' => 'H1', 'contact_form_id' => $this->form->id, 'accent_color' => 'red;}'])->assertStatus(422);
        $other = User::create(['name' => 'O', 'email' => 'o@t.dev', 'username' => 'o', 'password' => 'x', 'role' => 'admin'])->fresh();
        $of = ContactForm::create(['user_id' => $other->id, 'name' => 'F', 'title' => 'T', 'fields' => [], 'active' => true]);
        $this->postJson('/api/v1/landing-pages', ['name' => 'X1', 'headline' => 'H1', 'contact_form_id' => $of->id])->assertStatus(422);
    }

    public function test_public_page_renders_escaped_and_counts_visits_not_bots(): void
    {
        $p = $this->make(['headline' => '<script>alert(1)</script> Hello', 'body' => "Intro line\n- Benefit one\n- Benefit two", 'accent_color' => '#123456']);
        $r = $this->get('/lp/' . $p['slug'] . '?utm_source=google&utm_campaign=bf', ['User-Agent' => 'Mozilla/5.0 (X11) Chrome/120'])->assertOk();
        $r->assertSee('&lt;script&gt;alert(1)&lt;/script&gt; Hello', false)->assertDontSee('<script>alert(1)', false);
        $r->assertSee('<li>Benefit one</li>', false)->assertSee('#123456', false)->assertSee('data-sama-form="' . $this->form->public_key . '"', false);
        $this->get('/lp/' . $p['slug'], ['User-Agent' => 'Googlebot/2.1'])->assertOk();
        $this->assertSame(1, DB::table('landing_visits')->count());
        $v = DB::table('landing_visits')->first();
        $this->assertSame('google', $v->utm_source);
        $this->assertSame(32, strlen($v->visitor));
        $this->assertSame(1, LandingPage::first()->views_count);
        $this->putJson('/api/v1/landing-pages/' . $p['id'], ['active' => false])->assertOk();
        $this->get('/lp/' . $p['slug'])->assertNotFound();
        $this->get('/lp/nope-nope')->assertNotFound();
    }

    public function test_page_hidden_when_its_form_is_inactive(): void
    {
        $p = $this->make();
        $this->form->update(['active' => false]);
        $this->get('/lp/' . $p['slug'])->assertNotFound();
    }

    public function test_stats_by_source_with_leads_and_won_deals(): void
    {
        $p = $this->make();
        $svc = app(LandingPages::class);
        $ua = ['User-Agent' => 'Mozilla/5.0 Chrome'];
        for ($i = 0; $i < 4; $i++) {
            $this->get('/lp/' . $p['slug'] . '?utm_source=google', $ua + ['REMOTE_ADDR' => "10.0.0.$i"]);
        }
        $this->get('/lp/' . $p['slug'], $ua);
        $c = Contact::create(['user_id' => $this->owner->id, 'contact' => '5511999990001', 'name' => 'Lead', 'status' => 'ativo']);
        ContactFormSubmission::create(['contact_form_id' => $this->form->id, 'user_id' => $this->owner->id, 'contact_id' => $c->id, 'data' => [], 'status' => 'done', 'utm' => ['utm_source' => 'google', 'page' => '/lp/' . $p['slug']]]);
        ContactFormSubmission::create(['contact_form_id' => $this->form->id, 'user_id' => $this->owner->id, 'data' => [], 'status' => 'done', 'utm' => ['page' => '/lp/' . $p['slug']]]);
        ContactFormSubmission::create(['contact_form_id' => $this->form->id, 'user_id' => $this->owner->id, 'data' => [], 'status' => 'done', 'utm' => ['utm_source' => 'google', 'page' => '/other']]); // other page: ignored
        $deal = app(SalesPipeline::class)->open(app(SalesPipeline::class)->defaultFor($this->owner), ['title' => 'D', 'value' => 700, 'contact_id' => $c->id]);
        $deal->forceFill(['status' => 'won', 'closed_at' => now()])->save();
        $s = $this->getJson('/api/v1/landing-pages/' . $p['id'] . '/stats')->assertOk()->json('data');
        $this->assertSame(5, $s['visits']);
        $this->assertSame(2, $s['leads']);
        $this->assertEquals(40.0, $s['conversion_pct']);
        $this->assertSame(1, $s['won_deals']);
        $this->assertEquals(700, $s['won_value']);
        $g = collect($s['by_source'])->firstWhere('source', 'google');
        $this->assertSame(4, $g['visits']);
        $this->assertSame(1, $g['leads']);
        $this->assertEquals(700, $g['won_value']);
        $this->assertSame(1, collect($s['by_source'])->firstWhere('source', 'direct')['leads']);
    }

    public function test_cross_account_mcp_permissions_and_tab(): void
    {
        $p = $this->make();
        $other = User::create(['name' => 'O', 'email' => 'o2@t.dev', 'username' => 'o2', 'password' => 'x', 'role' => 'admin'])->fresh();
        $of = ContactForm::create(['user_id' => $other->id, 'name' => 'F', 'title' => 'T', 'fields' => [], 'active' => true]);
        $op = LandingPage::create(['user_id' => $other->id, 'slug' => 'theirs', 'name' => 'T', 'headline' => 'H', 'contact_form_id' => $of->id]);
        $this->getJson("/api/v1/landing-pages/{$op->id}")->assertStatus(404);
        $this->deleteJson("/api/v1/landing-pages/{$op->id}")->assertStatus(404);
        $this->postJson('/api/v1/tools/call', ['name' => 'list_landing_pages', 'arguments' => []])->assertSuccessful();
        $this->postJson('/api/v1/tools/call', ['name' => 'update_landing_page', 'arguments' => ['page_id' => $p['id'], 'headline' => 'New headline']])->assertSuccessful();
        $this->postJson('/api/v1/tools/call', ['name' => 'get_landing_stats', 'arguments' => ['page_id' => $p['id']]])->assertSuccessful();
        $this->assertSame('New headline', LandingPage::find($p['id'])->headline);
        $this->actingAs($this->owner)->get('/sales-ops/landing')->assertOk()->assertSee('Black Friday');
        $this->actingAs($this->owner)->post(route('salesops.act', 'landing.create'), ['name' => 'Web page', 'headline' => 'Hi there', 'contact_form_id' => $this->form->id])->assertRedirect();
        $this->assertSame(2, LandingPage::where('user_id', $this->owner->id)->count());
        $agent = User::create(['name' => 'Ag', 'email' => 'ag@t.dev', 'username' => 'ag', 'password' => 'x', 'role' => 'user'])->fresh();
        $agent->forceFill(['parent_user_id' => $this->owner->id, 'team_role' => 'analyst', 'active' => true])->save();
        Sanctum::actingAs($agent->fresh());
        $this->postJson('/api/v1/landing-pages', ['name' => 'Nope', 'headline' => 'Hi', 'contact_form_id' => $this->form->id])->assertStatus(403);
    }
}
