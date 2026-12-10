<?php

namespace Tests\Feature;

use App\Jobs\SendWelcomeCampaignMessageJob;
use App\Models\Campaign;
use App\Models\CampaignItem;
use App\Models\Contact;
use App\Models\Instance;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

class WelcomeSendOnceTest extends TestCase
{
    use CreatesTestSchema;

    public function test_a_second_launch_does_not_greet_the_same_lead_again(): void
    {
        $this->createTestSchema();
        Cache::flush();
        Redis::spy();
        config(['services.whatsapp.url' => 'evo.test', 'services.whatsapp.port' => '8080', 'services.whatsapp.protocol' => 'http', 'billing.enabled' => false]);
        Http::fake(['*' => Http::response(['key' => ['id' => 'X']])]);
        Redis::shouldReceive('llen')->andReturn(1);
        Redis::shouldReceive('lpop')->andReturn('Hello!');

        $u = User::create(['name' => 'a', 'email' => 'a@t.dev', 'username' => 'a', 'password' => 'x'])->fresh();
        Instance::create(['user_id' => $u->id, 'name' => 'i', 'instance_name' => 'sess', 'status' => 'connected']);
        $c = Campaign::create(['name' => 'C', 'user_id' => $u->id]);
        $item = CampaignItem::create(['name' => 'n', 'text' => 't', 'user_id' => $u->id, 'campaign_id' => $c->id]);
        $contact = Contact::create(['user_id' => $u->id, 'name' => 'C', 'contact' => '5511999990001', 'status' => 'ativo']);

        (new SendWelcomeCampaignMessageJob($item->id, $contact->id, $u->id))->handle();
        (new SendWelcomeCampaignMessageJob($item->id, $contact->id, $u->id))->handle();

        $texts = Http::recorded(fn ($r) => str_contains($r->url(), 'sendText'));
        $this->assertCount(1, $texts);
    }

    public function test_someone_who_opted_out_after_the_launch_is_not_greeted(): void
    {
        $this->createTestSchema();
        Cache::flush();
        Redis::spy();
        config(['services.whatsapp.url' => 'evo.test', 'services.whatsapp.port' => '8080', 'services.whatsapp.protocol' => 'http', 'billing.enabled' => false]);
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => Http::response(['key' => ['id' => 'X']])]);
        Redis::shouldReceive('llen')->andReturn(1);
        Redis::shouldReceive('lpop')->andReturn('Hello!');

        $u = User::create(['name' => 'a', 'email' => 'a@t.dev', 'username' => 'a', 'password' => 'x'])->fresh();
        Instance::create(['user_id' => $u->id, 'name' => 'i', 'instance_name' => 'sess', 'status' => 'connected']);
        $c = Campaign::create(['name' => 'C', 'user_id' => $u->id]);
        $item = CampaignItem::create(['name' => 'n', 'text' => 't', 'user_id' => $u->id, 'campaign_id' => $c->id]);
        $contact = Contact::create(['user_id' => $u->id, 'name' => 'C', 'contact' => '5511999990001', 'status' => 'ativo']);
        $contact->forceFill(['ignore_me' => 1])->save();

        (new SendWelcomeCampaignMessageJob($item->id, $contact->id, $u->id))->handle();

        Http::assertNothingSent();
    }
}
