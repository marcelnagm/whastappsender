<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessEvolutionWebhookJob;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class WebhookController extends Controller
{
    public function receive(Request $request)
    {
        $secret = (string) config('evolution.webhook_secret');

        if ($secret === '') {
            if (!config('evolution.allow_unsigned')) {
                Log::warning('Evolution webhook refused: set EVOLUTION_WEBHOOK_SECRET and add ?secret=... to the webhook URL in Evolution.');

                return response()->json(['status' => 'webhook secret not configured'], 503);
            }
        } else {
            $given = (string) ($request->header('X-Webhook-Secret') ?: $request->query('secret', ''));
            if (!hash_equals($secret, $given)) {
                return response()->json(['status' => 'unauthorized'], 401);
            }
        }

        // Minimal validation — ignore junk payloads
        $payload = $request->except('secret');

        if (!isset($payload['event']) || !is_string($payload['event'])) {
            return response()->json(['status' => 'ignored'], 200);
        }

        // Dispatch to the Redis queue
        ProcessEvolutionWebhookJob::dispatch($payload);

        return response()->json(['status' => 'queued'], 200);
    }
}
