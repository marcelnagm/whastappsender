<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Instance;
use App\Models\User;
use App\Services\Contacts\ContactCleaner;
use Illuminate\Support\Facades\Redis;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

class ContactCleanRouteTest extends TestCase
{
    use CreatesTestSchema;

    private User $owner;
    private User $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        Redis::spy();
        $this->owner = User::create(['name' => 'Dono', 'email' => 'd@t.dev', 'username' => 'd', 'password' => 'x'])->fresh();
        $this->other = User::create(['name' => 'O', 'email' => 'o@t.dev', 'username' => 'o', 'password' => 'x'])->fresh();
    }

    private function contact(User $u, string $n): Contact
    {
        return Contact::create(['user_id' => $u->id, 'name' => $n, 'contact' => '55959' . random_int(10000000, 99999999)]);
    }

    public function test_get_is_no_longer_allowed(): void
    {
        $this->contact($this->owner, 'A');
        $this->actingAs($this->owner)->get('/contact/clean')->assertStatus(405);
        $this->assertSame(1, Contact::where('user_id', $this->owner->id)->count());
    }

    public function test_post_needs_the_delete_word(): void
    {
        $this->contact($this->owner, 'A');
        $this->actingAs($this->owner)->post('/contact/clean')->assertSessionHasErrors('confirm');
        $this->actingAs($this->owner)->post('/contact/clean', ['confirm' => 'yes'])->assertSessionHasErrors('confirm');
        $this->assertSame(1, Contact::where('user_id', $this->owner->id)->count());
    }

    public function test_post_with_confirmation_clears_only_own_contacts(): void
    {
        $this->contact($this->owner, 'A');
        $this->contact($this->owner, 'B');
        $this->contact($this->other, 'F');
        $this->actingAs($this->owner)->post('/contact/clean', ['confirm' => 'DELETE'])->assertRedirect(route('contacts.index'));
        $this->assertSame(0, Contact::where('user_id', $this->owner->id)->count());
        $this->assertSame(1, Contact::where('user_id', $this->other->id)->count());
    }

    public function test_api_requires_confirm_true(): void
    {
        $this->contact($this->owner, 'A');
        $this->actingAs($this->owner, 'sanctum');
        $this->deleteJson('/api/v1/contacts')->assertStatus(422);
        $this->assertSame(1, Contact::where('user_id', $this->owner->id)->count());
        $this->deleteJson('/api/v1/contacts', ['confirm' => true])->assertOk();
        $this->assertSame(0, Contact::where('user_id', $this->owner->id)->count());
    }

    public function test_cleaner_reports_counts(): void
    {
        $this->contact($this->owner, 'A');
        $this->contact($this->owner, 'B');
        $r = app(ContactCleaner::class)->clear($this->owner->id);
        $this->assertSame(['deleted' => 2, 'kept' => 0], $r);
    }

    public function test_instance_show_page_is_owner_only(): void
    {
        $i = Instance::create(['user_id' => $this->owner->id, 'instance_name' => 'inst1', 'status' => 'close']);
        $this->actingAs($this->owner)->get('/instances/' . $i->id)->assertOk()->assertSee('inst1');
        $this->actingAs($this->other)->get('/instances/' . $i->id)->assertForbidden();
    }
}
