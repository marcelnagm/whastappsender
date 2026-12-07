<?php

namespace Tests\Feature;

use App\Services\Api\ToolRegistry;
use App\Services\Team\TeamRoles;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Permissions must be verifiable: every route and tool behind a login is either mapped to a permission in TeamRoles or
 * declared owner-only on purpose. A new route that is neither fails here instead of silently being closed (or opened) for members.
 */
class PermissionCoverageTest extends TestCase
{
    public function test_every_authenticated_route_is_mapped_or_declared_owner_only(): void
    {
        $unmapped = [];
        foreach (app('router')->getRoutes() as $route) {
            if (!array_filter($route->gatherMiddleware(), fn ($m) => is_string($m) && str_starts_with($m, 'auth'))) {
                continue;
            }
            $uri = $route->uri();
            $name = (string) $route->getName();
            $request = Request::create('/' . preg_replace('/\{[^}]+\}/', '1', $uri), $route->methods()[0]);
            $request->setRouteResolver(fn () => $route);
            if (TeamRoles::requiredFor($request) !== null) {
                continue;
            }
            $api = Str::startsWith($uri, 'api/') ? preg_replace('#^api/(v1/)?#', '', $uri) : null;
            $ownerOnly = $api !== null
                ? Str::is(array_merge(TeamRoles::OWNER_ONLY_API, ['user']), $api)
                : ($name !== '' && Str::is(TeamRoles::OWNER_ONLY_WEB, $name)) || $uri === 'test-email';
            if (!$ownerOnly) {
                $unmapped[] = $route->methods()[0] . ' ' . $uri . ' [' . $name . ']';
            }
        }
        $this->assertSame([], $unmapped, "Map these in TeamRoles (WEB/API) or add them to OWNER_ONLY_*:\n" . implode("\n", $unmapped));
    }

    public function test_every_tool_is_mapped_or_owner_only_and_nothing_stale_is_mapped(): void
    {
        $defined = array_map(fn ($d) => $d['function']['name'], ToolRegistry::definitions());
        $loose = array_filter($defined, fn ($t) => TeamRoles::requiredForTool($t) === null && !Str::is(TeamRoles::OWNER_ONLY_TOOLS, $t));
        $this->assertSame([], array_values($loose), 'Tools without a role mapping: ' . implode(', ', $loose));

        $ref = new \ReflectionClass(TeamRoles::class);
        $mapped = array_merge(...array_values($ref->getConstant('TOOLS')));
        $this->assertSame([], array_values(array_diff($mapped, $defined)), 'TeamRoles lists tools that no longer exist');
        $this->assertSame([], array_values(array_diff(array_keys(ToolRegistry::handlers()), $defined, array_filter(array_keys(ToolRegistry::handlers()), fn ($t) => Str::startsWith($t, 'admin_')))));
    }

    public function test_satisfies_matches_the_rules(): void
    {
        $this->assertTrue(TeamRoles::satisfies(null, null));
        $this->assertTrue(TeamRoles::satisfies('agent', 'any'));
        $this->assertTrue(TeamRoles::satisfies('agent', 'chat'));
        $this->assertFalse(TeamRoles::satisfies('agent', 'reports'));
        $this->assertTrue(TeamRoles::satisfies('sender', ['campaigns.approve', 'campaigns.send']));
        $this->assertFalse(TeamRoles::satisfies('agent', null));
        $this->assertSame(TeamRoles::matrix()['admin'], TeamRoles::permissionsFor(null));
    }
}
