<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CampaignItem;
use App\Models\Instance;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** One account must never read, change, send or delete another account's campaigns, messages or WhatsApp session. */
class CrossAccountAccessTest extends TestCase
{
    use CreatesTestSchema;

    private User $a;
    private User $b;
    private Campaign $camp;
    private CampaignItem $item;
    private Instance $inst;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        Redis::spy();
        Queue::fake();
        Cache::flush();
        Http::fake();
        $this->a = User::create(['name' => 'A', 'email' => 'a@t.dev', 'username' => 'a', 'password' => 'x'])->fresh();
        $this->b = User::create(['name' => 'B', 'email' => 'b@t.dev', 'username' => 'b', 'password' => 'x'])->fresh();
        $this->camp = Campaign::create(['name' => 'Da A', 'user_id' => $this->a->id]);
        $this->item = CampaignItem::create(['name' => 'Msg A', 'text' => 'Olá', 'user_id' => $this->a->id, 'campaign_id' => $this->camp->id]);
        $this->inst = Instance::create(['user_id' => $this->a->id, 'name' => 'n', 'instance_name' => 'sessao-a', 'status' => 'close']);
    }

    public function test_other_account_cannot_see_edit_or_delete_a_campaign(): void
    {
        $this->actingAs($this->b);
        $this->get("/campaigns/{$this->camp->id}")->assertNotFound();
        $this->get("/campaigns/{$this->camp->id}/edit")->assertNotFound();
        $this->put("/campaigns/{$this->camp->id}", ['name' => 'Roubada'])->assertNotFound();
        $this->delete("/campaigns/{$this->camp->id}")->assertNotFound();
        $this->assertSame('Da A', $this->camp->fresh()->name);
        $this->assertNotNull(Campaign::find($this->camp->id));
    }

    public function test_a_record_that_does_not_exist_is_a_404_not_a_server_error(): void
    {
        $this->actingAs($this->a);
        $this->get('/campaigns/999999')->assertNotFound();
        $this->get('/campaign-items/999999')->assertNotFound();
        $this->delete('/campaigns/999999')->assertNotFound();
    }

    public function test_other_account_cannot_see_edit_send_or_delete_a_message(): void
    {
        $this->actingAs($this->b);
        $this->get("/campaign-items/{$this->item->id}")->assertNotFound();
        $this->get("/campaign-items/{$this->item->id}/edit")->assertNotFound();
        $this->put("/campaign-items/{$this->item->id}", ['name' => 'X', 'text' => 'Hackeado', 'campaign_id' => $this->camp->id])->assertStatus(404);
        $this->delete("/campaign-items/{$this->item->id}")->assertNotFound();
        $this->post("/campaign-items/{$this->item->id}/generate")->assertNotFound();
        $this->assertSame(403, $this->post("/campaign-items/{$this->item->id}/generateAll")->status());
        $this->assertSame(403, $this->post("/campaign-items/{$this->item->id}/send")->status());
        $this->assertSame('Olá', $this->item->fresh()->text);
        $this->assertNotNull(CampaignItem::find($this->item->id));
    }

    public function test_other_account_cannot_attach_a_message_to_someone_elses_campaign(): void
    {
        $this->actingAs($this->b)->post('/campaign-items', ['name' => 'Intruso', 'text' => 'oi', 'campaign_id' => $this->camp->id])->assertSessionHasErrors('campaign_id');
        $this->assertSame(0, CampaignItem::where('name', 'Intruso')->count());
    }

    public function test_owner_cannot_hand_a_record_over_through_the_form(): void
    {
        $this->actingAs($this->a)->put("/campaigns/{$this->camp->id}", ['name' => 'Renomeada', 'user_id' => $this->b->id]);
        $this->assertSame('Renomeada', $this->camp->fresh()->name);
        $this->assertSame($this->a->id, (int) $this->camp->fresh()->user_id);
        $this->actingAs($this->a)->put("/campaign-items/{$this->item->id}", ['name' => 'M', 'text' => 'Novo', 'campaign_id' => $this->camp->id, 'user_id' => $this->b->id]);
        $this->assertSame($this->a->id, (int) $this->item->fresh()->user_id);
    }

    public function test_other_account_cannot_get_the_qr_code_of_a_session(): void
    {
        $this->actingAs($this->b);
        $this->get("/whatsapp/{$this->inst->id}")->assertNotFound();
        $this->get("/whatsapp/{$this->inst->id}/qr")->assertNotFound();
        $this->get("/whatsapp/{$this->inst->id}/status")->assertForbidden();
        $this->get("/instances/{$this->inst->id}")->assertForbidden();
        $this->post("/instances/{$this->inst->id}/sync")->assertRedirect(route('instances.index'));
        Http::assertNothingSent();
    }

    public function test_actions_that_send_or_log_out_need_a_post(): void
    {
        $this->actingAs($this->a);
        $this->get("/campaign-items/{$this->item->id}/send")->assertStatus(405);
        $this->get("/campaign-items/{$this->item->id}/generateAll")->assertStatus(405);
        $this->get('/logout')->assertRedirect('/');
        $this->assertAuthenticatedAs($this->a);
        $this->post('/logout')->assertRedirect();
        $this->assertGuest();
    }

    /** Every API route that takes a {chat}, {contact} or {deal} must refuse another account's record (anything but a 2xx/5xx is acceptable). */
    public function test_no_api_route_hands_over_another_accounts_chat_contact_or_deal(): void
    {
        $contact = \App\Models\Contact::create(['user_id' => $this->a->id, 'name' => 'Cliente A', 'contact' => '5595999990100']);
        $chat = \App\Models\Chat::create(['user_id' => $this->a->id, 'instance_id' => $this->inst->id, 'contact_id' => $contact->id, 'remote_jid' => '5595999990100@s.whatsapp.net', 'name' => 'Cliente A']);
        $f = app(\App\Services\Pipeline\SalesPipeline::class);
        $deal = $f->open($f->defaultFor($this->a), ['title' => 'Negócio A', 'value' => 10, 'contact_id' => $contact->id]);
        $ids = ['chat' => $chat->id, 'contact' => $contact->id, 'deal' => $deal->id];

        $this->actingAs($this->b, 'sanctum');
        \Laravel\Sanctum\Sanctum::actingAs($this->b);
        $bad = [];
        $checked = 0;
        foreach (app('router')->getRoutes() as $route) {
            if (!str_starts_with($route->uri(), 'api/v1/') || !array_intersect(array_keys($ids), $route->parameterNames())) {
                continue;
            }
            $uri = $route->uri();
            foreach ($ids as $k => $v) {
                $uri = str_replace('{' . $k . '}', (string) $v, $uri);
            }
            $uri = preg_replace('/\{[^}?]+\??\}/', '1', $uri);
            $method = in_array('GET', $route->methods(), true) ? 'GET' : $route->methods()[0];
            $status = $this->json($method, '/' . $uri, [])->status();
            $checked++;
            if ($status < 300 || $status >= 500) {
                $bad[] = "$method /$uri -> $status";
            }
        }
        $this->assertGreaterThan(10, $checked);
        $this->assertSame([], $bad, "Another account got through:\n" . implode("\n", $bad));
    }
}
