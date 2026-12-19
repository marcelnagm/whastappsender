<?php

namespace App\Http\Controllers;

use App\Models\ReceivableAccount;
use App\Services\Receivables\Receivables;
use Illuminate\Http\Request;

/** Asaas notifications for an account's own charges (header asaas-access-token = that account's token). */
class ReceivablesWebhookController extends Controller
{
    public function receive(Request $request, Receivables $svc, int $user)
    {
        $acc = ReceivableAccount::where('user_id', $user)->first();
        $given = (string) $request->header('asaas-access-token');
        if (!$acc || $given === '' || !hash_equals((string) $acc->webhook_token, $given)) {
            return response()->json(['ok' => false], 401);
        }
        try {
            $svc->handle($acc, (array) $request->json()->all());
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['ok' => false], 500); // Asaas retries
        }

        return response()->json(['ok' => true]);
    }
}
