<?php

namespace Tests\Feature;

use Tests\TestCase;

class LanguagesTest extends TestCase
{
    private function codes(): array
    {
        return array_keys(config('languages.supported'));
    }

    public function test_at_least_eighteen_languages_are_supported(): void
    {
        $this->assertGreaterThanOrEqual(18, count($this->codes()));
    }

    public function test_every_language_has_json_and_group_files(): void
    {
        foreach ($this->codes() as $code) {
            $this->assertFileExists(base_path("lang/{$code}.json"), $code);
            $this->assertNotNull(json_decode(file_get_contents(base_path("lang/{$code}.json")), true), "$code json");
            foreach (['auth', 'pagination', 'passwords', 'validation'] as $g) {
                if (in_array($code, ['en'], true)) continue;
                $this->assertFileExists(base_path("lang/{$code}/{$g}.php"), "$code/$g");
            }
        }
    }

    public function test_translations_preserve_placeholders(): void
    {
        $ref = json_decode(file_get_contents(base_path('lang/pt_BR.json')), true);
        foreach ($this->codes() as $code) {
            if (in_array($code, ['en', 'pt_BR'], true)) continue;
            $tr = json_decode(file_get_contents(base_path("lang/{$code}.json")), true);
            foreach ($tr as $k => $v) {
                if (!isset($ref[$k]) || str_contains($k, '|')) continue;
                preg_match_all('/:[A-Za-z_]+/', $k, $a);
                foreach ($a[0] as $ph) {
                    $this->assertStringContainsString($ph, $v, "$code: $k");
                }
            }
        }
    }

    public function test_arabic_and_urdu_are_rtl(): void
    {
        $this->assertTrue(config('languages.supported.ar.rtl'));
        $this->assertTrue(config('languages.supported.ur.rtl'));
        $this->assertEmpty(config('languages.supported.fr.rtl'));
    }

    public function test_locale_switch_translates(): void
    {
        app()->setLocale('de');
        $this->assertSame('Einstellungen', __('Settings'));
        app()->setLocale('ja');
        $this->assertSame('設定', __('Settings'));
        app()->setLocale('en');
    }
}
