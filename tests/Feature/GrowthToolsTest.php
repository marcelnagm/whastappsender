<?php

namespace Tests\Feature;

use App\Models\AiProfile;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Instance;
use App\Models\User;
use App\Models\WebView;
use App\Models\WebVisitor;
use App\Services\AI\AiVisibility;
use App\Services\Social\SocialPublisher;
use App\Services\Web\WebTracking;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

class GrowthToolsTest extends TestCase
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
        Sanctum::actingAs($this->owner);
    }

    public function test_tracker_records_own_domain_and_identifies_only_signed_visitors(): void
    {
        $ana = Contact::create(['user_id' => $this->owner->id, 'name' => 'Ana', 'contact' => '1']);
        $this->putJson('/api/v1/web-tracking', ['enabled' => true])->assertStatus(422);
        $snippet = $this->putJson('/api/v1/web-tracking', ['enabled' => true, 'domain' => 'https://loja.dev/x'])->assertOk()->json('data.snippet');
        preg_match('~/t/(\w+)\.js~', $snippet, $m);
        $this->get("/t/{$m[1]}.js")->assertOk()->assertSee('sendBeacon');
        $send = fn (array $p) => $this->call('POST', "/t/{$m[1]}", [], [], [], ['CONTENT_TYPE' => 'text/plain'], json_encode($p))->assertNoContent();

        $send(['v' => str_repeat('a', 24), 'u' => 'https://evil.dev/']);
        $send(['v' => str_repeat('a', 24), 'u' => 'https://loja.dev/precos', 'sv' => $ana->id . '.' . str_repeat('0', 24)]);
        $this->assertNull(WebVisitor::first()->contact_id);
        $link = app(WebTracking::class)->decorate($this->owner->id, $ana->id, 'https://loja.dev/precos');
        $this->assertSame('https://other.dev', app(WebTracking::class)->decorate($this->owner->id, $ana->id, 'https://other.dev'));
        parse_str(parse_url($link, PHP_URL_QUERY), $q);
        $send(['v' => str_repeat('a', 24), 'u' => $link, 'sv' => $q['sv']]);

        $this->assertSame($ana->id, (int) WebVisitor::first()->contact_id);
        $this->assertSame(2, WebView::count());
        $this->assertStringNotContainsString('sv=', WebView::latest('id')->value('url'));
        $this->getJson('/api/v1/web-visitors')->assertJsonPath('data.visitors.0.contact', 'Ana')->assertJsonPath('data.visitors.0.visits', 1);
    }

    public function test_social_post_is_published_once(): void
    {
        $page = Instance::create(['user_id' => $this->owner->id, 'name' => 'P', 'instance_name' => 'p', 'status' => 'connected', 'channel' => 'facebook', 'facebook_token' => 'tk', 'facebook_page_id' => '77']);
        $this->postJson('/api/v1/social-posts', ['instance_id' => $page->id, 'text' => 'Olá'])->assertCreated();
        Http::fake(['*/77/feed' => Http::response(['id' => '77_1']), '*/77_1*' => Http::response(['likes' => ['summary' => ['total_count' => 3]]])]);

        $this->assertSame(1, app(SocialPublisher::class)->publishDue());
        $this->assertSame(0, app(SocialPublisher::class)->publishDue());
        app(SocialPublisher::class)->refreshMetrics();
        $this->getJson('/api/v1/social-posts')->assertJsonPath('data.posts.0.status', 'published')->assertJsonPath('data.posts.0.likes', 3);
    }

    public function test_company_is_completed_without_overwriting_or_reaching_private_hosts(): void
    {
        $co = Company::create(['user_id' => $this->owner->id, 'name' => 'Acme', 'domain' => '127.0.0.1', 'industry' => 'Minha']);
        Http::fake(['*' => Http::response(['razao_social' => 'ACME LTDA', 'cnae_fiscal_descricao' => 'Comércio', 'municipio' => 'BOA VISTA', 'uf' => 'RR'])]);

        $this->postJson('/api/v1/tools/call', ['name' => 'enrich_company', 'arguments' => ['company_id' => $co->id, 'cnpj' => '12.345.678/0001-95']])->assertSuccessful();
        $co->refresh();
        $this->assertSame('Minha', $co->industry);
        $this->assertSame('BOA VISTA - RR', $co->city);
        Http::assertSentCount(1);
    }

    public function test_ai_visibility_counts_brand_mentions(): void
    {
        AiProfile::create(['user_id' => $this->owner->id, 'name' => 'A', 'enabled' => true, 'provider' => 'groq', 'model' => 'm', 'temperature' => 0.5, 'max_tokens' => 400, 'api_key' => 'k']);
        $this->putJson('/api/v1/ai-visibility', ['brand' => 'SAMA', 'questions' => ['Qual CRM?'], 'competitors' => ['HubSpot', 'Pipe']])->assertOk();
        $this->postJson('/api/v1/ai-visibility/run')->assertOk();
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => 'Use SAMA ou HubSpot. Pipedrive também.']]]])]);

        $this->assertSame(1, app(AiVisibility::class)->runDue());
        $this->assertSame(0, app(AiVisibility::class)->runDue());
        $data = $this->getJson('/api/v1/ai-visibility')->json('data');
        $this->assertEquals(100, $data['mention_rate_30d']);
        $this->assertSame(['HubSpot' => 1, 'Pipe' => 0], $data['competitor_mentions_30d']);
    }

    public function test_screens_render(): void
    {
        $this->actingAs($this->owner);
        Instance::create(['user_id' => $this->owner->id, 'name' => 'P', 'instance_name' => 'p', 'status' => 'connected', 'channel' => 'facebook']);
        $co = Company::create(['user_id' => $this->owner->id, 'name' => 'Acme']);
        app(\App\Services\AI\AiVisibility::class)->update($this->owner, ['brand' => 'SAMA', 'questions' => ['Q?']]);
        foreach (['/visitors', '/social', '/ai-visibility', "/companies/{$co->id}"] as $url) {
            $this->get($url)->assertOk();
        }
    }
}
