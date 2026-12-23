<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Carbon 3 (Laravel 11+) returns signed floats from diffIn*() and builds timestamps in UTC. Both calls must say what they
 * want, so the code behaves the same on Carbon 2 and 3.
 */
class CarbonForwardCompatibilityTest extends TestCase
{
    public function test_every_date_difference_states_if_it_is_absolute(): void
    {
        $bad = [];
        foreach ($this->sources() as $path => $code) {
            preg_match_all('/iffIn[A-Za-z]+(\((?:[^()]|(?1))*\))/', $code, $calls);
            foreach ($calls[1] as $args) {
                if (!preg_match('/,\s*(true|false)\)$/', $args)) {
                    $bad[] = "$path $args";
                }
            }
        }

        $this->assertSame([], $bad);
    }

    public function test_timestamps_state_their_timezone(): void
    {
        foreach ($this->sources() as $path => $code) {
            foreach (explode("\n", $code) as $line) {
                if (str_contains($line, '::createFromTimestamp')) {
                    $this->assertStringContainsString("config('app.timezone')", $line, $path);
                }
            }
        }
    }

    /** @return iterable<string,string> */
    private function sources(): iterable
    {
        foreach ([app_path(), resource_path('views')] as $dir) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
                yield $file->getPathname() => file_get_contents($file->getPathname());
            }
        }
    }
}
