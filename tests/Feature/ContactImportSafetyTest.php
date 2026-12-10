<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** A failed or invalid import must never cost the account its contacts. */
class ContactImportSafetyTest extends TestCase
{
    use CreatesTestSchema;

    private User $u;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        Redis::spy();
        Queue::fake();
        Cache::flush();
        $this->u = User::create(['name' => 'U', 'email' => 'u@t.dev', 'username' => 'u', 'password' => 'x'])->fresh();
        Contact::create(['user_id' => $this->u->id, 'name' => 'Existente', 'contact' => '5595999990200']);
    }

    public function test_web_import_without_a_valid_file_keeps_the_contacts_even_when_replacing(): void
    {
        $this->actingAs($this->u)->post('/contact/import', ['renover' => 1])->assertSessionHasErrors('importer');
        $this->actingAs($this->u)->post('/contact/import', ['renover' => 1, 'importer' => UploadedFile::fake()->create('virus.exe', 10)])->assertSessionHasErrors('importer');
        $this->assertSame(1, Contact::where('user_id', $this->u->id)->count());
    }

    public function test_api_import_with_a_bad_file_keeps_the_contacts_even_when_replacing(): void
    {
        Sanctum::actingAs($this->u);
        $this->postJson('/api/v1/contacts/import', ['replace' => true])->assertStatus(422);
        $this->postJson('/api/v1/contacts/import', ['replace' => true, 'file' => UploadedFile::fake()->create('x.png', 10)])->assertStatus(422);
        $this->assertSame(1, Contact::where('user_id', $this->u->id)->count());
    }

    public function test_web_import_that_blows_up_midway_gives_the_contacts_back(): void
    {
        \Maatwebsite\Excel\Facades\Excel::shouldReceive('import')->once()->andThrow(new \RuntimeException('corrupt spreadsheet'));

        try {
            $this->actingAs($this->u)->withoutExceptionHandling()->post('/contact/import', ['renover' => 1, 'importer' => UploadedFile::fake()->create('c.csv', 10, 'text/csv')]);
            $this->fail('the import error should have surfaced');
        } catch (\RuntimeException $e) {
            $this->assertSame('corrupt spreadsheet', $e->getMessage());
        }

        $this->assertSame(1, Contact::where('user_id', $this->u->id)->count(), 'the wipe was rolled back together with the failed import');
    }

    public function test_api_import_that_blows_up_midway_gives_the_contacts_back(): void
    {
        Sanctum::actingAs($this->u);
        \Maatwebsite\Excel\Facades\Excel::shouldReceive('import')->once()->andThrow(new \RuntimeException('corrupt spreadsheet'));

        try {
            $this->withoutExceptionHandling()->postJson('/api/v1/contacts/import', ['replace' => true, 'file' => UploadedFile::fake()->create('c.csv', 10, 'text/csv')]);
            $this->fail('the import error should have surfaced');
        } catch (\RuntimeException $e) {
            $this->assertSame('corrupt spreadsheet', $e->getMessage());
        }

        $this->assertSame(1, Contact::where('user_id', $this->u->id)->count());
    }
}
