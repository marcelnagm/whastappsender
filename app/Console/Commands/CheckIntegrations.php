<?php

namespace App\Console\Commands;

use App\Services\Diagnostics\IntegrationCheck;
use Illuminate\Console\Command;

class CheckIntegrations extends Command
{
    protected $signature = 'integrations:check {only? : a name (stripe) or a group (ai, channels, payments, services)} {--json}';

    protected $description = 'Send read-only requests to every external service and show the status of each one';

    public function handle(IntegrationCheck $check): int
    {
        $rows = $check->run($this->argument('only'));
        if ($this->option('json')) {
            $this->line(json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->table(['Group', 'Name', 'Status', 'HTTP', 'ms', 'URL'], array_map(
                fn ($r) => [$r['group'], $r['name'], $r['status'], $r['http'] ?? '-', $r['ms'] ?? '-', $r['url']], $rows));
        }
        $bad = array_filter($rows, fn ($r) => in_array($r['status'], ['unreachable', 'auth_failed', 'error'], true));

        return $rows === [] || $bad !== [] ? self::FAILURE : self::SUCCESS;
    }
}
