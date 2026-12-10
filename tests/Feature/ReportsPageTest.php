<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\User;
use App\Services\Analytics\ReportCatalog;
use App\Services\Pipeline\SalesPipeline;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** The Reports page: every card is closed and empty of data on load, and each one answers a normalised payload when asked. */
class ReportsPageTest extends TestCase
{
    use CreatesTestSchema;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        Redis::spy();
        Queue::fake();
        Cache::flush();
        $this->owner = User::create(['name' => 'Dono', 'email' => 'd@t.dev', 'username' => 'd', 'password' => 'x', 'role' => 'admin'])->fresh();
    }

    private function member(string $role): User
    {
        $u = User::create(['name' => $role, 'email' => $role . '@t.dev', 'username' => $role, 'password' => 'x'])->fresh();
        $u->forceFill(['parent_user_id' => $this->owner->id, 'team_role' => $role, 'active' => true])->save();

        return $u;
    }

    public function test_page_lists_every_card_hidden_and_without_figures(): void
    {
        $c = Contact::create(['user_id' => $this->owner->id, 'name' => 'SegredoCliente', 'contact' => '5595999990000']);
        $f = app(SalesPipeline::class);
        $d = $f->open($f->defaultFor($this->owner), ['title' => 'D', 'value' => 98765, 'contact_id' => $c->id]);
        $d->forceFill(['status' => 'won', 'closed_at' => now()])->save();

        $html = $this->actingAs($this->owner)->get('/reports')->assertOk()->getContent();
        foreach (array_keys(ReportCatalog::visibleTo($this->owner)) as $key) {
            $this->assertStringContainsString('data-key="' . $key . '"', $html);
        }
        $this->assertSame(count(ReportCatalog::visibleTo($this->owner)), substr_count($html, 'rep-toggle" aria-expanded="false"'));
        $this->assertSame(count(ReportCatalog::visibleTo($this->owner)), substr_count($html, 'card-body pt-0 d-none rep-body'), 'every card body is collapsed until it is opened');
        $this->assertStringNotContainsString('SegredoCliente', $html);
        $this->assertStringNotContainsString('98765', $html);
        $this->assertStringContainsString('••••', $html);
    }

    public function test_every_card_returns_a_normalised_payload(): void
    {
        $c = Contact::create(['user_id' => $this->owner->id, 'name' => 'Ana', 'contact' => '5595999990001']);
        $f = app(SalesPipeline::class);
        $d = $f->open($f->defaultFor($this->owner), ['title' => 'D', 'value' => 500, 'contact_id' => $c->id, 'source' => 'Site']);
        $d->forceFill(['status' => 'won', 'closed_at' => now()])->save();

        foreach (array_keys(ReportCatalog::visibleTo($this->owner)) as $key) {
            $j = $this->actingAs($this->owner)->getJson('/reports/data/' . $key . '?days=30')->assertOk()->json();
            $this->assertArrayHasKey('headline', $j, $key);
            $this->assertArrayHasKey('columns', $j, $key);
            $this->assertIsArray($j['rows'], $key);
            if ($j['chart']) {
                $this->assertContains($j['chart']['type'], ['bar', 'line', 'doughnut'], $key);
                $this->assertNotEmpty($j['chart']['datasets'], $key);
            }
            foreach ($j['rows'] as $row) {
                $this->assertCount(count($j['columns']), $row, $key);
            }
        }
        $this->actingAs($this->owner)->getJson('/reports/data/ltv')->assertJsonPath('rows.0.0', 'Ana')->assertJsonPath('rows.0.1', 500);
    }

    public function test_unknown_card_is_404_and_roles_are_enforced(): void
    {
        $this->actingAs($this->owner)->getJson('/reports/data/nope')->assertNotFound();
        $this->actingAs($this->member('agent'))->get('/reports')->assertForbidden();
        $this->actingAs($this->member('agent'))->getJson('/reports/data/ltv')->assertForbidden();
        $this->actingAs($this->member('analyst'))->get('/reports')->assertOk();
        $this->actingAs($this->member('analyst'))->getJson('/reports/data/ltv')->assertOk();
    }

    public function test_period_buttons_pass_the_window_on(): void
    {
        $this->actingAs($this->owner)->get('/reports?days=30')->assertOk()->assertSee('const days = 30', false);
        $this->actingAs($this->owner)->get('/reports?days=999')->assertOk()->assertSee('const days = 90', false);
    }
}
