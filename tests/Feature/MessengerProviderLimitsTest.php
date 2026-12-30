<?php

namespace Tests\Feature;

use App\Models\Instance;
use App\Models\User;
use App\Services\Messengers\MessengerException;
use App\Services\Messengers\Messengers;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

class MessengerProviderLimitsTest extends TestCase
{
    use CreatesTestSchema;

    private function account(string $channel): Instance
    {
        $this->createTestSchema();
        config(['app.url' => 'https://crm.test']);
        $user = User::create(['name' => 'u', 'email' => 'u@t.dev', 'username' => 'u', 'password' => 'x', 'role' => 'admin']);

        return Instance::create([
            'user_id' => $user->id, 'name' => $channel, 'instance_name' => $channel . '-1', 'status' => 'connected', 'channel' => $channel,
            'ext_token' => 'tok', 'ext_secret' => 'sekret', 'ext_id' => '999', 'ext_username' => 'acc', 'ext_extra' => [],
        ]);
    }

    public function test_max_retries_until_attachment_is_ready_and_unsubscribes_by_query(): void
    {
        $i = $this->account('max');
        Sleep::fake();
        Http::fake([
            'platform-api2.max.ru/uploads*' => Http::response(['url' => 'https://up.test/x', 'token' => 'v1']),
            'up.test/*' => Http::response([]),
            'platform-api2.max.ru/messages*' => Http::sequence()
                ->push(['code' => 'attachment.not.ready'], 400)->push(['message' => ['body' => ['mid' => 'm1']]]),
            'platform-api2.max.ru/subscriptions*' => Http::response(['success' => true]),
        ]);
        $driver = Messengers::driver('max');
        $this->assertSame('m1', $driver->sendMedia($i, '5', ['type' => 'video', 'name' => 'a.mp4', 'caption' => '', 'binary' => fn () => 'x']));
        Sleep::assertSleptTimes(1);

        $driver->unregister($i);
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_contains($r->url(), '/subscriptions?url=https%3A%2F%2Fcrm.test'));
    }

    public function test_vk_random_id_is_int32_and_text_is_capped(): void
    {
        $i = $this->account('vk');
        Http::fake(['api.vk.com/*' => Http::response(['response' => 1])]);
        Messengers::driver('vk')->send($i, '5', str_repeat('a', 9100));
        Http::assertSent(fn (Request $r) => $r['random_id'] >= 1 && $r['random_id'] <= 2147483647 && strlen($r['message']) === 9000);
    }

    public function test_line_counts_utf16_units_and_refuses_unsupported_images(): void
    {
        $i = $this->account('line');
        Http::fake(['api.line.me/*' => Http::response(['sentMessages' => [['id' => '1']]])]);
        $driver = Messengers::driver('line');
        $driver->send($i, 'U1', str_repeat('😀', 3000));
        Http::assertSent(fn (Request $r) => mb_strlen($r['messages'][0]['text']) === 2500);

        $this->expectException(MessengerException::class);
        $driver->sendMedia($i, 'U1', ['type' => 'image', 'mime' => 'image/webp', 'size' => 10, 'url' => 'https://crm.test/a', 'caption' => '']);
    }
}
