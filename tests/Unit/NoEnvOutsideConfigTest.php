<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * After `php artisan config:cache` (the VPS installer runs it) env() returns null anywhere but in config/*.php, so the Evolution address,
 * its key and the platform AI keys silently turned into defaults. Application code must read config() only.
 */
class NoEnvOutsideConfigTest extends TestCase
{
    public function test_application_code_never_calls_env(): void
    {
        $root = dirname(__DIR__, 2);
        $found = [];
        foreach (['app', 'routes', 'resources/views', 'bootstrap'] as $dir) {
            if (!is_dir("$root/$dir")) {
                continue;
            }
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$root/$dir", \FilesystemIterator::SKIP_DOTS)) as $file) {
                if (!preg_match('/\.php$/', $file->getFilename())) {
                    continue;
                }
                foreach (file($file->getPathname()) as $n => $line) {
                    if (preg_match('/(?<![\w>:$])env\(/', $line) && !preg_match('#^\s*(//|\*|/\*)#', $line)) {
                        $found[] = str_replace($root . '/', '', $file->getPathname()) . ':' . ($n + 1);
                    }
                }
            }
        }
        $this->assertSame([], $found, "Read these through config() (add the key to a config file):\n" . implode("\n", $found));
    }
}
