<?php

namespace App\Http\Controllers;

use App\Models\TelephonySetting;
use App\Services\Telephony\Telephony;
use Illuminate\Http\Request;

/** Finished calls from the account's telephony provider. The secret (?token= or X-Telephony-Token) identifies the account. */
class TelephonyWebhookController extends Controller
{
    public function receive(Request $request, Telephony $svc, int $user)
    {
        $cfg = TelephonySetting::where('user_id', $user)->first();
        $given = (string) ($request->header('X-Telephony-Token') ?: $request->query('token'));
        if (!$cfg || $given === '' || !hash_equals((string) $cfg->webhook_token, $given)) {
            return response()->json(['ok' => false], 401);
        }
        $data = $request->isJson() ? (array) $request->json()->all() : $request->post();
        try {
            $call = $svc->ingest($user, array_slice($data, 0, 60));
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['ok' => false], 500); // providers retry
        }

        return response()->json(['ok' => true, 'logged' => $call !== null]);
    }
}
