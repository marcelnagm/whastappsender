<?php

namespace Tests\Feature;

use App\Models\User;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** The forms that used laravelcollective/html are plain Blade now: values, selection and old input must survive. */
class PlainFormViewsTest extends TestCase
{
    use CreatesTestSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
    }

    public function test_contact_form_keeps_values_selection_and_old_input(): void
    {
        $this->actingAs(User::create(['name' => 'Ana', 'email' => 'a@t.dev', 'username' => 'ana', 'password' => 'x']));
        $contact = new \App\Models\Contact(['name' => 'Bia "B"', 'status' => 'inativo', 'score' => 7]);
        $view = fn () => (string) $this->withViewErrors([])->view('contact.form', ['contact' => $contact]);

        $html = $view();
        $this->assertStringContainsString('name="name" value="Bia &quot;B&quot;"', $html);
        $this->assertMatchesRegularExpression('/value="inativo"\s+selected/', $html);
        $this->assertStringContainsString('name="score" value="7"', $html);

        session()->flashInput(['name' => 'Typed', 'status' => 'ativo']);
        app('request')->setLaravelSession(session()->driver());
        $html = $view();
        $this->assertStringContainsString('name="name" value="Typed"', $html);
        $this->assertMatchesRegularExpression('/value="ativo"\s+selected/', $html);
    }

    public function test_campaign_form_renders(): void
    {
        $html = (string) $this->withViewErrors([])->view('campaign.form', ['campaign' => new \App\Models\Campaign(['name' => 'March'])]);

        $this->assertStringContainsString('name="name" value="March"', $html);
    }

    public function test_no_view_depends_on_the_form_facade(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views'), \FilesystemIterator::SKIP_DOTS)) as $file) {
            $this->assertDoesNotMatchRegularExpression('/\bForm::\w+\(/', file_get_contents($file->getPathname()), $file->getPathname());
        }
    }
}
