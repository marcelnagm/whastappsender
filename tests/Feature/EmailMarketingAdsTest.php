<?php

namespace Tests\Feature;

use App\Models\AdLead;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\EmailRecipient;
use App\Models\Instance;
use App\Models\User;
use App\Services\Ads\AdLeads;
use App\Services\Email\EmailClient;
use App\Services\Email\EmailMarketing;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

class EmailMarketingAdsTest extends TestCase
{
    use CreatesTestSchema;

    private User $owner;
    private object $smtp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        Redis::spy();
        Queue::fake();
        Cache::flush();
        $this->owner = User::create(['name' => 'Dono', 'email' => 'd@t.dev', 'username' => 'd', 'password' => 'x', 'role' => 'admin'])->fresh();
        Sanctum::actingAs($this->owner);
        $this->smtp = new class extends AbstractTransport {
            public array $mails = [];
            protected function doSend(SentMessage $message): void
            {
                $this->mails[] = $message->getOriginalMessage();
            }
            public function __toString(): string
            {
                return 'fake://';
            }
        };
        EmailClient::$transportFactory = fn () => $this->smtp;
    }

    protected function tearDown(): void
    {
        EmailClient::$transportFactory = null;
        parent::tearDown();
    }

    private function contact(string $email, ?string $consent): Contact
    {
        $c = Contact::create(['user_id' => $this->owner->id, 'name' => $email, 'contact' => (string) random_int(1000000, 9999999), 'email' => $email]);
        if ($consent) {
            $c->forceFill(['consent_status' => $consent])->save();
        }

        return $c;
    }

    public function test_campaign_reaches_only_consenting_contacts_and_tracks(): void
    {
        Instance::create(['user_id' => $this->owner->id, 'name' => 'm', 'instance_name' => 'mail', 'status' => 'connected', 'channel' => 'email', 'email_address' => 'loja@t.dev']);
        $ana = $this->contact('ana@t.dev', 'granted');
        $this->contact('bia@t.dev', null);

        $id = $this->postJson('/api/v1/email-campaigns', ['name' => 'N', 'subject' => 'Oferta', 'body' => 'Veja https://loja.dev/x <b>'])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/email-campaigns/$id/send")->assertOk()->assertJsonPath('data.queued', 1);
        $this->assertSame(1, app(EmailMarketing::class)->sendPending(10));
        $this->assertSame(0, app(EmailMarketing::class)->sendPending(10));

        $mail = $this->smtp->mails[0];
        $this->assertStringContainsString('&lt;b&gt;', $mail->getHtmlBody());
        $this->assertTrue($mail->getHeaders()->has('List-Unsubscribe'));
        $token = EmailRecipient::first()->token;

        $this->get("/e/o/$token")->assertOk();
        $this->get("/e/c/$token/0")->assertRedirect('https://loja.dev/x');
        $this->get("/e/c/$token/9")->assertNotFound();
        $this->get("/e/u/$token")->assertOk();
        $this->assertSame('granted', $ana->fresh()->consent_status);
        $this->post("/e/u/$token")->assertOk();
        $this->assertSame('revoked', $ana->fresh()->consent_status);
        $this->getJson("/api/v1/email-campaigns/$id")->assertJsonPath('data.opened', 1)->assertJsonPath('data.clicked', 1)->assertJsonPath('data.unsubscribed', 1)->assertJsonPath('data.status', 'sent');
    }

    public function test_ad_leads_enter_the_crm_and_sales_go_back(): void
    {
        $this->owner->forceFill(['deal_auto_form' => true])->save();
        $data = $this->putJson('/api/v1/ads', ['meta_app_secret' => 's3', 'meta_page_token' => 'pt', 'meta_capi_token' => 'ct', 'meta_pixel_id' => '123456', 'send_conversions' => true])->assertOk()->json('data');
        $this->assertArrayNotHasKey('meta_app_secret', $data);

        $google = parse_url($data['google_webhook_url'], PHP_URL_PATH);
        $lead = ['lead_id' => 'g1', 'gcl_id' => 'Cj0abc', 'user_column_data' => [['column_id' => 'EMAIL', 'string_value' => 'g@t.dev']]];
        $this->postJson($google, $lead + ['google_key' => 'wrong'])->assertForbidden();
        $this->postJson($google, $lead + ['google_key' => $data['google_key']])->assertOk();
        $this->postJson($google, $lead + ['google_key' => $data['google_key']])->assertOk();
        $this->assertSame(1, AdLead::count());

        Http::fake([
            '*/555' => Http::response(['form_id' => '9', 'field_data' => [['name' => 'full_name', 'values' => ['Caio']], ['name' => 'phone_number', 'values' => ['+55 95 98888-7777']]]]),
            '*/123456/events' => Http::response(['events_received' => 1]),
        ]);
        $meta = parse_url($data['meta_webhook_url'], PHP_URL_PATH);
        $this->get("$meta?hub_verify_token={$data['meta_verify_token']}&hub_challenge=42")->assertOk()->assertSee('42');
        $body = json_encode(['entry' => [['changes' => [['field' => 'leadgen', 'value' => ['leadgen_id' => '555']]]]]]);
        $this->call('POST', $meta, [], [], [], ['CONTENT_TYPE' => 'application/json'], $body)->assertForbidden();
        $this->call('POST', $meta, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $body, 's3')], $body)->assertOk();
        $this->assertSame('5595988887777', Contact::where('name', 'Caio')->value('contact'));

        $this->assertSame(2, Deal::count());
        Deal::query()->update(['status' => 'won', 'closed_at' => now(), 'value' => 100]);
        $this->assertSame(1, app(AdLeads::class)->sendConversions(app(AdLeads::class)->connection($this->owner)));
        $this->assertSame(0, app(AdLeads::class)->sendConversions(app(AdLeads::class)->connection($this->owner)));
        // Graph API version still supported, and the fields Meta requires for CRM lead events
        Http::assertSent(fn ($r) => str_contains($r->url(), '/v25.0/123456/events')
            && $r['data'][0]['custom_data']['event_source'] === 'crm' && $r['data'][0]['custom_data']['lead_event_source'] !== '');
        $this->assertStringContainsString('Cj0abc,CRM sale,', $this->getJson('/api/v1/ads/conversions/google')->json('data.csv'));
    }
}
