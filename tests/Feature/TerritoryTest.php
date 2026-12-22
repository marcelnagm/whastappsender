<?php

namespace Tests\Feature;

use App\Models\AssignmentRule;
use App\Models\Contact;
use App\Models\ContactField;
use App\Models\ContactSegment;
use App\Models\Deal;
use App\Models\User;
use App\Services\Pipeline\SalesPipeline;
use App\Services\SalesOps\LeadAssigner;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** Territories on assignment rules: regions, segment, deal value range, routing of new deals, coverage and apply. */
class TerritoryTest extends TestCase
{
    use CreatesTestSchema;

    private User $owner;
    private User $ana;
    private User $beto;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        Redis::spy();
        Queue::fake();
        Cache::flush();
        $this->owner = User::create(['name' => 'Dono', 'email' => 't@t.dev', 'username' => 't', 'password' => 'x', 'role' => 'admin'])->fresh();
        foreach (['ana', 'beto'] as $n) {
            $u = User::create(['name' => ucfirst($n), 'email' => "$n@t.dev", 'username' => "$n@t.dev", 'password' => 'x', 'role' => 'user'])->fresh();
            $u->forceFill(['parent_user_id' => $this->owner->id, 'team_role' => 'agent', 'active' => true])->save();
            $this->$n = $u->fresh();
        }
        ContactField::create(['user_id' => $this->owner->id, 'key' => 'state', 'label' => 'State', 'type' => 'text', 'position' => 1]);
        Sanctum::actingAs($this->owner);
    }

    private function contact(string $state, string $n): Contact
    {
        return Contact::create(['user_id' => $this->owner->id, 'contact' => '55119999' . $n, 'name' => "C$n", 'status' => 'ativo', 'custom' => ['state' => $state]]);
    }

    private function deal(Contact $c, float $value = 100): Deal
    {
        return app(SalesPipeline::class)->open(app(SalesPipeline::class)->defaultFor($this->owner), ['title' => 'D', 'value' => $value, 'contact_id' => $c->id]);
    }

    public function test_region_rule_routes_new_deals_ignoring_case_and_accents(): void
    {
        $this->postJson('/api/v1/salesops/assignment-rules', ['name' => 'Sul', 'agents' => [$this->ana->id], 'match_regions' => ['são paulo', 'RJ']])->assertCreated();
        $this->postJson('/api/v1/salesops/assignment-rules', ['name' => 'Resto', 'priority' => 200, 'agents' => [$this->beto->id]])->assertCreated();
        $this->assertSame($this->ana->id, $this->deal($this->contact('São Paulo', '00001'))->assigned_to);
        $this->assertSame($this->ana->id, $this->deal($this->contact('rj', '00002'))->assigned_to);
        $this->assertSame($this->beto->id, $this->deal($this->contact('MG', '00003'))->assigned_to);
        $this->assertSame($this->beto->id, $this->deal($this->contact('', '00004'))->assigned_to); // no region data: falls to the catch-all
    }

    public function test_value_range_applies_to_deals_only(): void
    {
        AssignmentRule::create(['user_id' => $this->owner->id, 'name' => 'Grandes', 'priority' => 1, 'agents' => [$this->ana->id], 'strategy' => 'round_robin', 'match_min_value' => 5000]);
        $c = $this->contact('SP', '00005');
        $this->assertNull($this->deal($c, 100)->assigned_to);
        $this->assertSame($this->ana->id, $this->deal($c, 9000)->assigned_to);
        $a = app(LeadAssigner::class);
        $this->assertFalse($a->matches(AssignmentRule::first(), 'whatsapp', $c->contact, null, $c)); // conversations have no value
    }

    public function test_segment_and_custom_region_field(): void
    {
        ContactField::create(['user_id' => $this->owner->id, 'key' => 'city', 'label' => 'City', 'type' => 'text', 'position' => 2]);
        $seg = ContactSegment::create(['user_id' => $this->owner->id, 'name' => 'VIP', 'filters' => [['field' => 'custom:city', 'op' => 'eq', 'value' => 'Manaus']]]);
        $this->postJson('/api/v1/salesops/assignment-rules', ['name' => 'VIP', 'agents' => [$this->ana->id], 'match_segment_id' => $seg->id, 'region_field' => 'city', 'match_regions' => ['Manaus', 'Belém']])->assertCreated();
        $in = Contact::create(['user_id' => $this->owner->id, 'contact' => '5592999900001', 'name' => 'In', 'status' => 'ativo', 'custom' => ['city' => 'Manaus']]);
        $out = Contact::create(['user_id' => $this->owner->id, 'contact' => '5591999900002', 'name' => 'Out', 'status' => 'ativo', 'custom' => ['city' => 'Belém']]);
        $this->assertSame($this->ana->id, $this->deal($in)->assigned_to);
        $this->assertNull($this->deal($out)->assigned_to); // region matches, segment does not
    }

    public function test_validation(): void
    {
        $base = ['name' => 'X', 'agents' => [$this->ana->id]];
        $this->postJson('/api/v1/salesops/assignment-rules', $base + ['region_field' => 'nope'])->assertStatus(422);
        $this->postJson('/api/v1/salesops/assignment-rules', $base + ['match_segment_id' => 999])->assertStatus(422);
        $this->postJson('/api/v1/salesops/assignment-rules', $base + ['match_min_value' => 10, 'match_max_value' => 5])->assertStatus(422);
        $other = User::create(['name' => 'O', 'email' => 'o@t.dev', 'username' => 'o', 'password' => 'x', 'role' => 'admin'])->fresh();
        $seg = ContactSegment::create(['user_id' => $other->id, 'name' => 'Z', 'filters' => []]);
        $this->postJson('/api/v1/salesops/assignment-rules', $base + ['match_segment_id' => $seg->id])->assertStatus(422);
    }

    public function test_explicit_owner_is_kept_and_apply_assigns_existing_deals(): void
    {
        $c = $this->contact('SP', '00006');
        $mine = app(SalesPipeline::class)->open(app(SalesPipeline::class)->defaultFor($this->owner), ['title' => 'M', 'value' => 1, 'contact_id' => $c->id, 'assigned_to' => $this->beto->id]);
        $this->assertSame($this->beto->id, $mine->assigned_to);
        $orphan = $this->deal($c); // no rule yet
        $this->assertNull($orphan->assigned_to);
        $this->postJson('/api/v1/salesops/assignment-rules', ['name' => 'SP', 'agents' => [$this->ana->id], 'match_regions' => ['SP']])->assertCreated();
        $this->postJson('/api/v1/salesops/assignment-rules/apply')->assertOk()->assertJsonPath('data.assigned', 1);
        $this->assertSame($this->ana->id, $orphan->fresh()->assigned_to);
        $this->assertSame($this->beto->id, $mine->fresh()->assigned_to);
    }

    public function test_coverage_mcp_permissions_and_tab(): void
    {
        $this->postJson('/api/v1/salesops/assignment-rules', ['name' => 'SP', 'agents' => [$this->ana->id], 'match_regions' => ['SP']])->assertCreated();
        $this->contact('SP', '00007');
        $this->contact('SP', '00008');
        $this->contact('BA', '00009');
        $c = Contact::where('name', 'C00007')->first();
        Deal::create(['user_id' => $this->owner->id, 'pipeline_id' => 1, 'stage_id' => 1, 'title' => 'raw', 'value' => 250, 'status' => 'open', 'contact_id' => $c->id, 'position' => 1]);
        $r = $this->getJson('/api/v1/salesops/assignment-rules/coverage')->assertOk()->json('data');
        $this->assertSame(2, $r['territories'][0]['contacts']);
        $this->assertSame(1, $r['contacts_uncovered']);
        $this->assertSame(3, $r['contacts_total']);
        $this->assertEquals(250, $r['territories'][0]['open_value']);
        $this->postJson('/api/v1/tools/call', ['name' => 'get_territory_coverage', 'arguments' => []])->assertSuccessful();
        $this->postJson('/api/v1/tools/call', ['name' => 'apply_assignment_rules', 'arguments' => []])->assertSuccessful();
        $this->actingAs($this->owner)->get('/sales-ops/leads')->assertOk()->assertSee('Territory coverage');
        Sanctum::actingAs($this->ana);
        $this->getJson('/api/v1/salesops/assignment-rules/coverage')->assertStatus(403);
    }
}
