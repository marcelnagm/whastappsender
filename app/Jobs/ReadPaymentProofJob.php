<?php

namespace App\Jobs;

use App\Models\ChatMessage;
use App\Models\User;
use App\Services\Copilot\PaymentProofReader;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/** Reads an inbound image as a possible payment proof in the background (account option "read_proofs"). Failures are logged, never retried in a loop. */
class ReadPaymentProofJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public int $messageId)
    {
    }

    public function handle(PaymentProofReader $svc): void
    {
        $m = ChatMessage::find($this->messageId);
        $owner = $m ? User::find($m->user_id) : null;
        if (!$m || !$owner || $m->from_me) {
            return;
        }
        try {
            $svc->read($m, $owner);
        } catch (\Throwable $e) {
            Log::info('Payment proof skipped: ' . $e->getMessage());
        }
    }
}
