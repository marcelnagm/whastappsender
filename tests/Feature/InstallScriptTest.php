<?php

namespace Tests\Feature;

use Tests\TestCase;

/** The installer is a shell script: it must stay valid bash and keep offering the demo-data options. */
class InstallScriptTest extends TestCase
{
    public function test_script_is_valid_bash_and_documents_the_demo_options(): void
    {
        $path = base_path('install.sh');
        exec('bash -n ' . escapeshellarg($path) . ' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));

        exec('bash ' . escapeshellarg($path) . ' --help 2>&1', $help, $code);
        $this->assertSame(0, $code);
        $text = implode("\n", $help);
        foreach (['--demo', '--demo-reset', '--demo-password', '--demo-auto-reset'] as $flag) {
            $this->assertStringContainsString($flag, $text);
        }
        $this->assertStringContainsString('demo:seed', file_get_contents($path));
    }
}
