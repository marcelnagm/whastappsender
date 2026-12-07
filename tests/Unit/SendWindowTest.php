<?php

namespace Tests\Unit;

use App\Jobs\EnviarMensagemJob;
use App\Models\WhatsappJob;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class SendWindowTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function wait(string $when): Carbon
    {
        Carbon::setTestNow(Carbon::parse($when, 'America/Sao_Paulo'));
        $job = new EnviarMensagemJob(new WhatsappJob());

        return Carbon::now()->addSeconds($job->secondsUntilNextWindow())->setTimezone('America/Sao_Paulo');
    }

    public function test_early_morning_waits_for_nine_not_eight(): void
    {
        $this->assertSame('2026-12-07 09:00', $this->wait('2026-12-07 03:00')->format('Y-m-d H:i')); // Monday
        $this->assertSame('2026-12-07 09:00', $this->wait('2026-12-07 08:05')->format('Y-m-d H:i'));
    }

    public function test_evening_goes_to_next_weekday(): void
    {
        $this->assertSame('2026-12-08 09:00', $this->wait('2026-12-07 20:00')->format('Y-m-d H:i')); // Mon -> Tue
        $this->assertSame('2026-12-14 09:00', $this->wait('2026-12-11 19:30')->format('Y-m-d H:i')); // Fri -> Mon
        $this->assertSame('2026-12-14 09:00', $this->wait('2026-12-12 11:00')->format('Y-m-d H:i')); // Sat -> Mon
        $this->assertSame('2026-12-14 09:00', $this->wait('2026-12-13 22:00')->format('Y-m-d H:i')); // Sun -> Mon
    }
}
