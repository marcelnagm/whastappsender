<?php

namespace App\Http\Middleware;

use App\Models\AuditLog;
use App\Services\Team\TeamContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Records who changed something sensitive (deletions, team, integrations, settings, exports): never the content, only
 * who, what, where and when. It runs after the response so it can not slow down or break the request.
 */
class AuditTrail
{
    /** Route-name prefixes whose non-GET calls are logged (any DELETE is logged too). */
    public const PREFIXES = ['team.', 'webhooks-out.', 'bookings.', 'hours.', 'sla.', 'csat.', 'contacts.bulk', 'contacts.import', 'companies.', 'sequences.', 'kb.', 'automations.', 'audience.', 'proposals.', 'pipeline.products', 'approvals.', 'billing.', 'profile.', 'api-tokens.', 'tokens.', 'salesops.', 'contacts.privacy.erase', 'catalog.', 'receivables.', 'calendar.', 'erp.'];
    /** Route-name prefixes that are logged even on GET (data leaving the system). */
    public const ALWAYS = ['export.', 'contacts.privacy.export'];

    /** REST paths (after api/v1/) whose changes are logged, besides any DELETE; GET is logged only for the data-subject copy. */
    public const API_PATHS = '#^(webhooks|payments/account|catalog|salesops/(erp|calendar|contracts|partners|discount)|erp|push|team|tokens|copilot/privacy|contacts/\d+/(consent|erase)|contacts/(import|bulk-delete|bulk-status)|calendar)#';

    /** MCP tools (one route for all of them) that are logged by name. */
    public const MCP_TOOLS = '#^(delete_|remove_|erase_|export_contact_data|connect_|disconnect_|record_contact_consent|create_webhook|update_webhook|redeliver_webhook|update_privacy_settings|update_catalog_settings|bulk_|clear_|invite_|update_team)#';

    public function handle(Request $request, Closure $next)
    {
        return $next($request);
    }

    public function terminate(Request $request, $response): void
    {
        try {
            $route = $request->route();
            $user = $request->user();
            $name = $route?->getName();
            $api = $route && $request->is('api/v1/*');
            $tool = null;
            if ($api && !$name) {
                $path = substr($request->path(), strlen('api/v1/'));
                $tool = $path === 'tools/call' ? (string) ($request->attributes->get('mcp_tool') ?: $request->input('name')) : null;
                $name = $tool !== null ? 'mcp:' . $tool : 'api:' . strtolower($request->method()) . ':' . $path;
            }
            if (!$route || !$user || !$name || $response->getStatusCode() >= 400) {
                return;
            }
            $mutating = !in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true);
            if ($api && !$route->getName()) {
                $path = substr($request->path(), strlen('api/v1/'));
                $hit = $tool !== null ? (bool) preg_match(self::MCP_TOOLS, $tool)
                    : (($mutating && ($request->isMethod('DELETE') || preg_match(self::API_PATHS, $path))) || (bool) preg_match('#^contacts/\d+/data$#', $path));
                if (!$hit) {
                    return;
                }
            } else {
                $hit = $mutating && ($request->isMethod('DELETE') || $this->starts($name, self::PREFIXES));
                if (!$hit && !$this->starts($name, self::ALWAYS)) {
                    return;
                }
            }
            $actor = app(TeamContext::class)->member() ?? $user;
            $subject = collect($route->parameters())->first(fn ($v) => is_scalar($v));
            if ($subject === null && $tool !== null) {
                $subject = collect((array) ($request->input('arguments') ?: $request->except(['name'])))->first(fn ($v) => is_scalar($v) && !is_bool($v));
            }
            AuditLog::create([
                'user_id' => $user->id, 'actor_id' => $actor->id, 'actor_name' => mb_substr((string) $actor->name, 0, 120), 'action' => mb_substr($name, 0, 80),
                'method' => $request->method(), 'path' => mb_substr('/' . ltrim($request->path(), '/'), 0, 200), 'subject' => $subject !== null ? mb_substr((string) $subject, 0, 40) : null,
                'ip' => $request->ip(), 'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Audit trail failed: ' . $e->getMessage());
        }
    }

    private function starts(string $name, array $prefixes): bool
    {
        foreach ($prefixes as $p) {
            if (str_starts_with($name, $p)) {
                return true;
            }
        }

        return false;
    }
}
