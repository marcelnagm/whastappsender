<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CampaignItem;
use App\Models\Contact;
use App\Models\User;
use App\Models\WhatsappJob;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** Launching the same message twice (double click, retried job) must not queue anyone twice. */
class CampaignLaunchIdempotencyTest extends TestCase
{
    use CreatesTestSchema;

    public function test_generating_twice_queues_each_contact_once(): void
    {
        $this->createTestSchema();
        Cache::flush();
        $u = User::create(['name' => 'A', 'email' => 'a@t.dev', 'username' => 'a', 'password' => 'x'])->fresh();
        $c = Campaign::create(['name' => 'C', 'user_id' => $u->id]);
        $item = CampaignItem::create(['name' => 'n', 'text' => 't', 'user_id' => $u->id, 'campaign_id' => $c->id]);
        foreach ([1, 2, 3] as $i) {
            Contact::create(['user_id' => $u->id, 'name' => "C$i", 'contact' => "5511999990$i", 'status' => 'ativo']);
        }

        Artisan::call('whatsapp:gerar', ['item_id' => $item->id]);
        $this->assertSame(3, WhatsappJob::where('campaign_item_id', $item->id)->count());

        Artisan::call('whatsapp:gerar', ['item_id' => $item->id]);
        $this->assertSame(3, WhatsappJob::where('campaign_item_id', $item->id)->count(), 'second launch must add nothing');

        Contact::create(['user_id' => $u->id, 'name' => 'New', 'contact' => '5511999990009', 'status' => 'ativo']);
        Artisan::call('whatsapp:gerar', ['item_id' => $item->id]);
        $this->assertSame(4, WhatsappJob::where('campaign_item_id', $item->id)->count(), 'only the newcomer is added');
    }
}
