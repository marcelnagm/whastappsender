<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The installer is a shell script. Besides being valid bash and documenting the demo options, the options must really do what
 * they say: the argument parser and demo_setup() are cut out of install.sh and run with stand-ins for `artisan` and `set_env`.
 */
class InstallScriptTest extends TestCase
{
    private string $script;

    protected function setUp(): void
    {
        parent::setUp();
        $this->script = base_path('install.sh');
    }

    private function bash(string $code, array $args = []): array
    {
        $file = tempnam(sys_get_temp_dir(), 'inst');
        file_put_contents($file, $code);
        $cmd = 'bash ' . escapeshellarg($file) . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1';
        exec($cmd, $out, $rc);
        unlink($file);

        return [$rc, implode("\n", $out)];
    }

    /** The variable defaults and the `while case` loop that reads the flags. */
    private function parserSource(): string
    {
        $src = file_get_contents($this->script);
        $this->assertSame(1, preg_match('/^DOMAIN="";.*?^done$/ms', $src, $m), 'argument parser not found in install.sh');

        return $m[0];
    }

    private function demoSetupSource(): string
    {
        $src = file_get_contents($this->script);
        $this->assertSame(1, preg_match('/^demo_setup\(\) \{.*?^\}$/ms', $src, $m), 'demo_setup() not found in install.sh');

        return $m[0];
    }

    private function parse(array $flags): array
    {
        $code = "MODE=local\nusage() { :; }\n" . $this->parserSource() . "\necho \"DEMO=\$DEMO RESET=\$DEMO_RESET PW=\$DEMO_PASSWORD AUTO=\$DEMO_AUTO_RESET\"\n";
        [$rc, $out] = $this->bash($code, $flags);
        $this->assertSame(0, $rc, $out);
        parse_str(str_replace(' ', '&', trim($out)), $vars);

        return $vars;
    }

    /** Runs demo_setup() and returns what it asked artisan / set_env to do. */
    private function runDemoSetup(array $vars, int $artisanExit = 0): string
    {
        $code = "set +e\nDEMO=0; DEMO_RESET=0; DEMO_PASSWORD=''; DEMO_AUTO_RESET=0; SKIP_MIGRATE=0; MODE=local\n"
            . "c_ok() { echo \"OK: \$*\"; }\nc_warn() { echo \"WARN: \$*\"; }\n"
            . "set_env() { echo \"SET \$1=\$2\"; }\n"
            . "artisan() { echo \"ARTISAN \$*\"; return {$artisanExit}; }\n"
            . implode("\n", array_map(fn ($k, $v) => "{$k}=" . escapeshellarg((string) $v), array_keys($vars), $vars)) . "\n"
            . $this->demoSetupSource() . "\ndemo_setup\necho \"EXIT \$?\"\n";
        [$rc, $out] = $this->bash($code);
        $this->assertSame(0, $rc, $out);

        return $out;
    }

    public function test_script_is_valid_bash_and_documents_the_demo_options(): void
    {
        exec('bash -n ' . escapeshellarg($this->script) . ' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));

        exec('bash ' . escapeshellarg($this->script) . ' --help 2>&1', $help, $code);
        $this->assertSame(0, $code);
        $text = implode("\n", $help);
        foreach (['--demo', '--demo-reset', '--demo-password', '--demo-auto-reset'] as $flag) {
            $this->assertStringContainsString($flag, $text);
        }
    }

    public function test_demo_flags_are_read(): void
    {
        $this->assertSame(['DEMO' => '0', 'RESET' => '0', 'PW' => '', 'AUTO' => '0'], $this->parse([]));
        $this->assertSame('1', $this->parse(['--demo'])['DEMO']);
        $this->assertSame('0', $this->parse(['--demo'])['RESET'], '--demo alone never erases anything');
        $r = $this->parse(['--demo-reset']);
        $this->assertSame(['1', '1'], [$r['DEMO'], $r['RESET']], '--demo-reset implies --demo');
        $this->assertSame('s3cret', $this->parse(['--demo', '--demo-password', 's3cret'])['PW']);
        $a = $this->parse(['--demo-auto-reset']);
        $this->assertSame(['1', '1'], [$a['DEMO'], $a['AUTO']], '--demo-auto-reset implies --demo');
    }

    public function test_without_demo_nothing_is_touched(): void
    {
        $out = $this->runDemoSetup(['DEMO' => 0]);
        $this->assertStringNotContainsString('ARTISAN', $out);
        $this->assertStringNotContainsString('SET ', $out);
    }

    public function test_demo_loads_sample_data_without_erasing_by_default(): void
    {
        $out = $this->runDemoSetup(['DEMO' => 1]);
        $this->assertStringContainsString('SET DEMO_MODE=true', $out);
        $this->assertStringContainsString('ARTISAN demo:seed', $out);
        $this->assertStringNotContainsString('--fresh', $out, 'an existing database is not wiped unless --demo-reset');
    }

    public function test_demo_reset_erases_first_and_options_reach_the_env_file(): void
    {
        $out = $this->runDemoSetup(['DEMO' => 1, 'DEMO_RESET' => 1, 'DEMO_PASSWORD' => 'pw1', 'DEMO_AUTO_RESET' => 1]);
        $this->assertStringContainsString('ARTISAN demo:seed --fresh', $out);
        $this->assertStringContainsString('SET DEMO_PASSWORD=pw1', $out);
        $this->assertStringContainsString('SET DEMO_AUTO_RESET=true', $out);
    }

    public function test_demo_is_skipped_when_migrations_are_skipped_and_a_failed_seed_does_not_abort_the_install(): void
    {
        $skipped = $this->runDemoSetup(['DEMO' => 1, 'SKIP_MIGRATE' => 1]);
        $this->assertStringNotContainsString('ARTISAN demo:seed', $skipped);
        $this->assertStringNotContainsString('SET DEMO_MODE', $skipped);

        $failed = $this->runDemoSetup(['DEMO' => 1], artisanExit: 1);
        $this->assertStringContainsString('WARN: Demo data NOT loaded', $failed);
        $this->assertStringContainsString('EXIT 0', $failed, 'the installer carries on after a refused seed');
    }
}
