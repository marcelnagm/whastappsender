<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Task;
use App\Models\User;
use App\Services\Pipeline\SalesPipeline;
use App\Services\SalesOps\LeadSla;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

class DealDeskTest extends TestCase
{
    use CreatesTestSchema;

    private User $owner;
    private $deal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        Redis::spy();
        Queue::fake();
        Cache::flush();
        $this->owner = User::create(['name' => 'Dono', 'email' => 'd@t.dev', 'username' => 'd', 'password' => 'x', 'role' => 'admin'])->fresh();
        Sanctum::actingAs($this->owner);
        $c = Contact::create(['user_id' => $this->owner->id, 'name' => 'Ana', 'contact' => '5595999990000']);
        $sales = app(SalesPipeline::class);
        $this->deal = $sales->open($sales->defaultFor($this->owner), ['title' => 'Venda', 'contact_id' => $c->id]);
    }

    public function test_lead_deadline_comments_and_quality(): void
    {
        $this->putJson('/api/v1/lead-sla', ['enabled' => true, 'hours' => 1])->assertOk();
        $this->travel(2)->hours();
        $before = Task::count();
        $this->assertSame(1, app(LeadSla::class)->alert());
        $this->assertSame(0, app(LeadSla::class)->alert());
        $this->assertSame($before + 1, Task::count());

        $bia = User::create(['name' => 'Bia Souza', 'email' => 'b@t.dev', 'username' => 'b', 'password' => 'x', 'role' => 'user']);
        $bia->forceFill(['parent_user_id' => $this->owner->id])->save();
        $this->postJson("/api/v1/deals/{$this->deal->id}/comments", ['body' => 'olha @bia, mail x@bia.dev'])->assertCreated()->assertJsonPath('data.mentioned', ['Bia Souza']);
        $this->getJson('/api/v1/data-quality')->assertOk()->assertJsonPath('data.totals.contacts', 1);
    }

    public function test_deal_room_poll_and_screens(): void
    {
        $url = $this->putJson("/api/v1/deals/{$this->deal->id}/room", ['message' => 'Oi', 'steps' => ['Proposta', 'Assinar | you']])->assertOk()->json('data.room.url');
        $this->get($url)->assertOk()->assertSee('Assinar');
        $this->post("$url/steps/0")->assertNotFound();
        $this->post("$url/steps/1")->assertRedirect();
        $this->assertTrue($this->getJson("/api/v1/deals/{$this->deal->id}/room")->json('data.room.steps.1.done'));

        $mp = $this->postJson('/api/v1/meeting-polls', ['title' => 'Demo', 'options' => ['2027-01-04 10:00', '2027-01-05 10:00']])->assertCreated()->json('data');
        $this->post($mp['url'], ['name' => 'Ana', 'choices' => [1]])->assertSessionHas('done');
        $this->post($mp['url'], ['name' => 'Ana', 'choices' => [0]])->assertStatus(422);
        $this->postJson("/api/v1/meeting-polls/{$mp['id']}/choose", ['option' => 1])->assertOk();
        $this->get($mp['url'])->assertOk();

        $this->actingAs($this->owner);
        foreach (['/lead-sla', "/deals/{$this->deal->id}/desk", '/meeting-polls', '/data-quality', '/pipeline'] as $u) {
            $this->get($u)->assertOk();
        }
    }
}
