<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessMessengerEventsJob;
use App\Models\Instance;
use App\Services\Messengers\Messengers;
use Illuminate\Http\Request;

/** GET|POST /api/webhooks/messenger/{driver}/{instance}: each driver authenticates its own provider's calls. */
class MessengerWebhookController extends Controller
{
    public function receive(Request $request, string $driver, int $instance)
    {
        $inst = Instance::where('id', $instance)->where('channel', $driver)->first();
        abort_unless($inst && $inst->ext_secret, 404);

        $out = Messengers::driver($driver)->webhook($request, $inst);
        if ($out['events']) {
            ProcessMessengerEventsJob::dispatch($inst->id, $out['events'])->onQueue('default');
        }

        return $out['response'];
    }
}
