<?php

namespace Tests\Feature;

use App\Jobs\SyncContactsChunkJob;
use App\Jobs\SyncContactsJob;
use App\Models\Contact;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

class ContactSyncScaleTest extends TestCase
{
    use CreatesTestSchema;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        Cache::flush();
        config(['services.whatsapp.url' => 'evo.test', 'services.whatsapp.port' => '8080', 'services.whatsapp.protocol' => 'http', 'services.whatsapp.apikey' => 'k',
            'sync.contacts_chunk' => 300, 'billing.enabled' => true]);
        $this->user = User::create(['name' => 'A', 'email' => 'a@t.dev', 'username' => 'a', 'password' => 'x'])->fresh();
    }

    private function evolution(int $n): void
    {
        $list = [];
        for ($i = 1; $i <= $n; $i++) {
            $list[] = ['remoteJid' => sprintf('55119%08d@s.whatsapp.net', $i), 'pushName' => "Person $i", 'profilePicUrl' => "https://x/$i.jpg"];
        }
        $list[] = ['remoteJid' => '120363@g.us', 'pushName' => 'A group'];          // groups are never contacts
        $list[] = ['remoteJid' => sprintf('55119%08d@s.whatsapp.net', 1), 'pushName' => 'Dup']; // the same id twice in the answer
        Http::swap(new \Illuminate\Http\Client\Factory()); // stubs accumulate, start clean
        Http::fake(['*' => Http::response($list)]);
    }

    /** Runs the coordinator and then every block it queued, like several workers would. */
    private function runSync(): array
    {
        Queue::fake();
        (new SyncContactsJob($this->user->id, 'sess'))->handle();
        $blocks = Queue::pushed(SyncContactsChunkJob::class);
        foreach ($blocks as $job) {
            $job->handle();
        }

        return [$blocks->count()];
    }

    public function test_a_big_address_book_is_split_into_short_parallel_jobs_and_all_of_it_is_saved(): void
    {
        $this->evolution(1000);
        [$blocks] = $this->runSync();

        $this->assertSame(4, $blocks, '1000 contacts in blocks of 300');
        $this->assertSame(1000, Contact::where('user_id', $this->user->id)->count());
        $this->assertSame(1, Contact::where('lid', '55119' . '00000001@s.whatsapp.net')->count(), 'the repeated id is saved once');
        $this->assertSame('Person 1', Contact::where('lid', '55119' . '00000001@s.whatsapp.net')->value('name'), 'the first one in the list wins, the repeat is dropped');
        $this->assertDatabaseMissing('contacts', ['lid' => '120363@g.us']);
    }

    public function test_more_than_ten_thousand_contacts_all_get_in(): void
    {
        $this->evolution(10500);
        [$blocks] = $this->runSync();

        $this->assertSame(35, $blocks);
        $this->assertSame(10500, Contact::where('user_id', $this->user->id)->count());
        $this->assertSame(10500, $this->user->notifications()->latest()->first()->data['count']);
    }

    public function test_the_plan_contact_limit_does_not_stop_the_synchronisation(): void
    {
        $this->evolution(500); // more than the smallest plan allows (100)
        $this->runSync();

        $this->assertSame(500, Contact::where('user_id', $this->user->id)->count());
    }

    public function test_running_it_again_skips_what_is_saved_and_adds_only_the_missing(): void
    {
        $this->evolution(400);
        $this->runSync();
        $this->assertSame(400, Contact::count());

        $this->user->notifications()->delete();
        $this->evolution(450); // 50 new ones appeared
        $this->runSync();
        $this->assertSame(450, Contact::count());

        $note = $this->user->notifications()->latest()->first();
        $this->assertSame(50, $note->data['count'], 'only the new ones were written');
        $this->assertSame(400, $note->data['skipped']);
        $this->assertStringContainsString('400', $note->data['message']);
    }

    public function test_a_contact_typed_by_hand_gets_the_whatsapp_id_instead_of_a_duplicate(): void
    {
        Contact::create(['user_id' => $this->user->id, 'name' => 'Manual', 'contact' => '5511900000001']);
        $this->evolution(3);
        $this->runSync();

        $this->assertSame(3, Contact::count());
        $this->assertSame('55119' . '00000001@s.whatsapp.net', Contact::where('contact', '5511900000001')->value('lid'));
    }

    public function test_a_block_that_gives_up_still_closes_the_run_and_reports_it(): void
    {
        $this->evolution(700); // 3 blocks
        Queue::fake();
        (new SyncContactsJob($this->user->id, 'sess'))->handle();
        $blocks = Queue::pushed(SyncContactsChunkJob::class)->values();

        $blocks[0]->handle();
        $blocks[1]->failed(new \RuntimeException('boom'));
        $this->assertCount(0, $this->user->notifications, 'not finished yet');
        $blocks[2]->handle();

        $note = $this->user->notifications()->latest()->first();
        $this->assertSame(300 + 100, $note->data['count']);
        $this->assertSame(300, $note->data['failed']);
    }

    public function test_jobs_cannot_outlive_the_queue_retry_window(): void
    {
        $this->assertLessThan((int) config('queue.connections.database.retry_after'), (new SyncContactsJob(1, 's'))->timeout);
        $this->assertLessThan((int) config('queue.connections.database.retry_after'), (new SyncContactsChunkJob('r', 1, []))->timeout);
        $this->assertSame('1:sess', (new SyncContactsJob(1, 'sess'))->uniqueId());
        $this->assertInstanceOf(\Illuminate\Contracts\Queue\ShouldBeUnique::class, new SyncContactsJob(1, 'sess'), 'a second click while a sync runs is ignored');
    }
}
