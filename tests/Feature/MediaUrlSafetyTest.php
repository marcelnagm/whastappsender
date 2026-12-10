<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\User;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

class MediaUrlSafetyTest extends TestCase
{
    use CreatesTestSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
    }

    private function user(): User
    {
        return User::create(['name' => 'A', 'email' => 'a@t.dev', 'username' => 'a', 'password' => 'x'])->fresh();
    }

    public function test_web_form_refuses_script_urls_as_media(): void
    {
        $u = $this->user();
        $c = Campaign::create(['name' => 'C', 'user_id' => $u->id]);

        // ftp:// and file:// pass Laravel's own `url` rule, so only the http(s) rule keeps them out
        foreach (['javascript:alert(1)', 'data:text/html;base64,AAAA', 'ftp://example.com/a.png', 'file:///etc/passwd'] as $bad) {
            $this->actingAs($u)->post(route('campaign-items.store'), ['name' => 'n', 'text' => 't', 'campaign_id' => $c->id, 'image_url' => $bad])
                ->assertSessionHasErrors('image_url');
        }
        $this->assertDatabaseCount('campaign_item', 0);
    }

    public function test_https_media_url_is_accepted(): void
    {
        $u = $this->user();
        $c = Campaign::create(['name' => 'C', 'user_id' => $u->id]);
        $this->actingAs($u)->post(route('campaign-items.store'), ['name' => 'n', 'text' => 't', 'campaign_id' => $c->id, 'image_url' => 'https://example.com/a.png'])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('campaign_item', ['image' => 'https://example.com/a.png']);
    }
}
