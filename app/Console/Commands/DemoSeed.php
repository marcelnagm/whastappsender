<?php

namespace App\Console\Commands;

use App\Demo\DemoData;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class DemoSeed extends Command
{
    protected $signature = 'demo:seed {--fresh : drop every table and migrate again first}';
    protected $description = 'Fill the system with made-up data for the presentation mode (needs DEMO_MODE=true)';

    public function handle(): int
    {
        if (!config('demo.enabled')) {
            $this->error('Presentation mode is off. Set DEMO_MODE=true on a demo installation first: this command writes made-up data and must never run on real data.');

            return self::FAILURE;
        }
        if ($this->option('fresh')) {
            $this->call('migrate:fresh', ['--force' => true]);
        } elseif (DB::table('users')->exists()) {
            $this->error('The database already has users. Use --fresh to start over (it erases everything).');

            return self::FAILURE;
        }
        $r = DB::transaction(fn () => (new DemoData())->run());
        $this->info("Demo ready: {$r['contacts']} contacts, {$r['chats']} conversations, {$r['deals']} deals.");
        $this->line('Owner: ' . $r['owner'] . ' / ' . $r['password']);
        foreach ($r['members'] as $m) {
            $this->line(sprintf('  %-10s %s', $m['role'], $m['email']));
        }

        return self::SUCCESS;
    }
}
