<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Team\TeamRoles;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** The menu: it only offers what the role can open, never links to a missing page, and the quick search lists the same entries. */
class MenuTest extends TestCase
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

    protected function member(string $role): User
    {
        $u = User::create(['name' => $role, 'email' => $role . '@t.dev', 'username' => $role, 'password' => 'x'])->fresh();
        $u->forceFill(['parent_user_id' => $this->owner->id, 'team_role' => $role, 'active' => true])->save();

        return $u;
    }

    /** @return string[] internal paths linked from the menu (nav + quick search) */
    private function menuPaths(string $html): array
    {
        $html = preg_replace('#<a [^>]*data-bs-toggle="dropdown"[^>]*>#', '<a>', $html);
        preg_match('#<nav class="navbar.*?</nav>#s', $html, $nav);
        preg_match('#<div class="modal fade" id="menuSearch".*?</script>#s', $html, $pal);
        preg_match_all('#href="([^"]+)"#', ($nav[0] ?? '') . ($pal[0] ?? ''), $m);
        $paths = [];
        foreach (array_unique($m[1]) as $href) {
            $p = parse_url(html_entity_decode($href));
            if (($p['host'] ?? 'localhost') !== 'localhost' || !isset($p['path']) && $href === '#') {
                $paths[] = $href === '#' ? '#' : null;
                continue;
            }
            $paths[] = $p['path'] ?? '/';
        }

        return array_values(array_filter($paths));
    }

    public function test_every_menu_link_is_a_real_page_the_role_can_open(): void
    {
        foreach ([null, 'admin', 'agent', 'analyst', 'creator', 'sender', 'approver'] as $role) {
            $user = $role ? $this->member($role . 'x') : $this->owner;
            if ($role) {
                $user->forceFill(['team_role' => $role, 'email' => $role . '@m.dev', 'username' => 'u' . $role])->save();
            }
            $html = $this->actingAs($user)->get('/')->assertOk()->getContent();
            foreach ($this->menuPaths($html) as $path) {
                $this->assertNotSame('#', $path, "dead '#' link in the menu for " . ($role ?? 'owner'));
                if (in_array($path, ['/logout'], true)) {
                    continue;
                }
                $route = app('router')->getRoutes()->match(Request::create($path, 'GET'));
                $name = (string) $route->getName();
                if ($role === null || $name === '' || \Illuminate\Support\Str::is(array_merge(TeamRoles::OWNER_ONLY_WEB, ['logout.*']), $name)) {
                    continue;
                }
                $this->assertTrue(TeamRoles::satisfies($role, TeamRoles::requiredForRouteName($name)), "menu offers {$path} ({$name}) to {$role}, who cannot open it");
            }
        }
    }

    public function test_menu_offers_the_sales_and_customer_pages_and_a_quick_search(): void
    {
        $html = $this->actingAs($this->owner)->get('/')->assertOk()->getContent();
        foreach (['/proposals', '/pipeline/products', '/pipeline/priorities', '/pipeline/renewals', '/pipeline/stale', '/pipeline/conversion', '/pipeline/win-loss', '/pipeline/sources', '/contact/birthdays', '/contact/duplicates', '/reports'] as $p) {
            $this->assertStringContainsString($p . '"', $html, $p);
        }
        $this->assertStringContainsString('id="menuSearchInput"', $html);
        $this->assertStringContainsString('aria-label="Main menu"', $html);
        $this->assertStringNotContainsString('Global Instances', $html);
        $this->assertSame(1, substr_count($html, 'aria-current="page"'));
    }

    public function test_an_agent_does_not_see_what_is_closed_to_them_and_sees_their_role(): void
    {
        $html = $this->actingAs($this->member('agent'))->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('/pipeline', $html);
        $this->assertStringNotContainsString('href="http://localhost/reports"', $html);
        $this->assertStringNotContainsString('/billing', $html);
        $this->assertStringNotContainsString('/admin/', $html);
        $this->assertStringContainsString(TeamRoles::labels()['agent'], $html);
    }

    public function test_demo_banner_no_longer_hides_the_sticky_menu(): void
    {
        config(['demo.enabled' => true]);
        $html = $this->actingAs($this->owner)->get('/')->getContent();
        $this->assertStringContainsString('aria-label="Demo mode"', $html);
        $this->assertStringNotContainsString('position: sticky; top: 0; z-index: 2000', $html);
    }
}
