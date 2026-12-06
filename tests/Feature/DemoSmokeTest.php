<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Opens every screen and every readable API route of the presentation data as each demo login and fails on any server error.
 * It needs a database filled by `php artisan demo:seed --fresh` and is skipped otherwise:
 *   DEMO_SMOKE=1 DEMO_MODE=true DB_CONNECTION=mysql DB_DATABASE=... php vendor/bin/phpunit tests/Feature/DemoSmokeTest.php
 */
class DemoSmokeTest extends TestCase
{
    private const SKIP = '#^(contact/clean|logout|telescope|horizon|_ignition|sanctum|webhook|broadcasting|up$|api/v1/auth)#';

    protected function setUp(): void
    {
        parent::setUp();
        if (!getenv('DEMO_SMOKE')) {
            $this->markTestSkipped('Set DEMO_SMOKE=1 against a database filled by demo:seed.');
        }
    }

    /** @return array<int,string> */
    private function uris(bool $api): array
    {
        return collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => in_array('GET', $r->methods(), true) && !str_contains($r->uri(), '{') && (str_starts_with($r->uri(), 'api/') === $api)
            && !preg_match(self::SKIP, $r->uri()))->map(fn ($r) => '/' . ltrim($r->uri(), '/'))->unique()->values()->all();
    }

    public function test_every_screen_opens_for_every_demo_login(): void
    {
        $bad = [];
        $seen = 0;
        foreach (User::whereIn('email', ['demo@sama.demo', 'rafael@sama.demo', 'beatriz@sama.demo', 'camila@sama.demo', 'diego@sama.demo', 'fernanda@sama.demo', 'paulo@sama.demo'])->get() as $u) {
            $this->actingAs($u);
            foreach ($this->uris(false) as $uri) {
                $status = $this->get($uri)->getStatusCode();
                $seen++;
                if ($status >= 500) {
                    $bad[] = "{$u->email} GET {$uri} → {$status}";
                }
            }
        }
        $this->assertGreaterThan(50, $seen);
        $this->assertSame([], $bad, implode("\n", $bad));
    }

    public function test_every_readable_api_route_answers_for_the_owner_and_the_team(): void
    {
        $bad = [];
        foreach (User::whereIn('email', ['demo@sama.demo', 'fernanda@sama.demo', 'paulo@sama.demo'])->get() as $u) {
            Sanctum::actingAs($u);
            foreach ($this->uris(true) as $uri) {
                $status = $this->getJson($uri)->getStatusCode();
                if ($status >= 500) {
                    $bad[] = "{$u->email} GET {$uri} → {$status}";
                }
            }
        }
        $this->assertSame([], $bad, implode("\n", $bad));
    }

    public function test_screens_of_single_records_open_for_the_owner(): void
    {
        $this->actingAs(User::where('email', 'demo@sama.demo')->firstOrFail());
        $first = fn (string $t) => (int) \DB::table($t)->orderBy('id')->value('id');
        $camp = $first('campaign');
        $item = $first('campaign_item');
        $uris = ['/campaigns/' . $camp, '/campaigns/' . $camp . '/edit', '/campaigns/' . $camp . '/report', '/campaign-items/' . $item, '/campaign-items/' . $item . '/edit', '/campaign-items/' . $item . '/logs',
            '/companies/' . $first('companies'), '/contacts/' . $first('contacts'), '/contacts/' . $first('contacts') . '/edit', '/forms/' . $first('contact_forms') . '/edit', '/forms/' . $first('contact_forms') . '/submissions',
            '/proposals/' . $first('proposals'), '/billing/invoices/' . $first('invoices'), '/pipeline/deals/' . $first('deals') . '/items', '/pipeline/deals/' . $first('deals') . '/checklist',
            '/pipeline/deals/' . $first('deals') . '/followers', '/ai/agents/' . $first('ai_profiles') . '/edit', '/admin/users/' . $first('users') . '/edit', '/chat?chat=' . $first('chats'),
            '/p/' . \DB::table('proposals')->value('token'), '/b/aurora', '/f/demoorcamento.js', '/l/bf2026', '/contact/' . $first('contacts') . '/data', '/instances/' . $first('instances')];
        $bad = [];
        foreach ($uris as $uri) {
            $status = $this->get($uri)->getStatusCode();
            if ($status >= 500 || $status === 404) {
                $bad[] = "GET {$uri} → {$status}";
            }
        }
        $this->assertSame([], $bad, implode("\n", $bad));
    }

    public function test_the_owner_sees_the_demo_numbers(): void
    {
        Sanctum::actingAs(User::where('email', 'demo@sama.demo')->firstOrFail());
        $this->getJson('/api/v1/copilot/leads')->assertOk();
        $this->getJson('/api/v1/copilot/urgent')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/copilot/competitors')->assertOk()->assertJsonPath('data.total_mentions', 2);
        $this->getJson('/api/v1/copilot/objections')->assertOk()->assertJsonPath('data.total', 5);
        $this->getJson('/api/v1/copilot/forecast')->assertOk()->assertJsonPath('data.team.target', 30000);
    }
}
