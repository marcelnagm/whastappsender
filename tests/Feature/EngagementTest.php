<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Deal;
use App\Models\Task;
use App\Models\User;
use App\Services\Pipeline\SalesPipeline;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

class EngagementTest extends TestCase
{
    use CreatesTestSchema;

    private User $owner;
    private Contact $ana;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        Redis::spy();
        Queue::fake();
        Cache::flush();
        Storage::fake('local');
        $this->owner = User::create(['name' => 'Dono', 'email' => 'd@t.dev', 'username' => 'd', 'password' => 'x', 'role' => 'admin'])->fresh();
        $this->ana = Contact::create(['user_id' => $this->owner->id, 'name' => 'Ana', 'contact' => '5595999990000']);
        Sanctum::actingAs($this->owner);
    }

    private function tool(string $name, array $args = [])
    {
        return $this->postJson('/api/v1/tools/call', ['name' => $name, 'arguments' => $args])->assertSuccessful();
    }

    public function test_visits_and_projects_started_by_a_won_deal(): void
    {
        $id = $this->tool('plan_visit', ['contact' => (string) $this->ana->id, 'planned_at' => now()->toDateTimeString()])->json();
        $visit = \App\Models\FieldVisit::first()->id;
        $this->postJson("/api/v1/visits/{$visit}/check-out")->assertStatus(422);
        $this->postJson("/api/v1/visits/{$visit}/check-in", ['lat' => 2.8, 'lng' => -60.6])->assertOk();
        $this->postJson("/api/v1/visits/{$visit}/check-out", ['notes' => 'ok'])->assertOk();

        $this->tool('save_project_template', ['name' => 'Implantação', 'steps' => ['Kickoff | 1', 'Treino | 7'], 'auto_on_won' => true]);
        $sales = app(SalesPipeline::class);
        $pipeline = $sales->defaultFor($this->owner);
        $deal = $sales->open($pipeline, ['title' => 'D', 'contact_id' => $this->ana->id, 'value' => 1]);
        $won = $pipeline->stages()->where('kind', 'won')->first();
        $sales->move($deal, $won);
        $sales->move($deal->fresh(), $pipeline->stages()->where('kind', 'open')->first());
        $sales->move($deal->fresh(), $won);
        $this->assertSame(2, Task::whereNotNull('project_id')->count());
    }

    public function test_public_event_survey_and_document(): void
    {
        $url = $this->postJson('/api/v1/events', ['name' => 'Live', 'starts_at' => now()->addDay()->toDateTimeString(), 'capacity' => 1])->assertCreated()->json('data.url');
        $this->post($url, ['name' => 'A', 'email' => 'a@t.dev'])->assertSessionHas('done');
        $this->post($url, ['name' => 'B', 'email' => 'b@t.dev'])->assertStatus(422);
        $this->get($url)->assertOk();

        $sv = $this->postJson('/api/v1/surveys', ['title' => 'S', 'questions' => ['Nota? | rating', 'Qual? | A; B']])->assertCreated()->json('data.url');
        $this->post($sv, ['a' => ['9', 'A']])->assertStatus(422);
        $this->post($sv, ['a' => ['4', 'A']])->assertSessionHas('done');
        $this->get($sv)->assertOk();
        $this->getJson('/api/v1/surveys')->assertJsonPath('data.surveys.0.results.0.average', 4);

        $doc = $this->post('/api/v1/shared-documents', ['file' => UploadedFile::fake()->create('p.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
        $link = $this->postJson("/api/v1/shared-documents/{$doc}/links", ['contact' => (string) $this->ana->id])->assertCreated()->json('data.url');
        $this->get($link)->assertOk();
        $this->get($link)->assertOk();
        $this->getJson('/api/v1/shared-documents')->assertJsonPath('data.documents.0.links.0.views', 2);
        $this->assertSame(1, Task::count());

        $this->actingAs($this->owner);
        foreach (['/visits', '/projects', '/events', '/surveys', '/documents'] as $u) {
            $this->get($u)->assertOk();
        }
    }
}
