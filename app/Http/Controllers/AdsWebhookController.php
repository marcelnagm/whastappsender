<?php

namespace App\Http\Controllers;

use App\Models\AdConnection;
use App\Services\Ads\AdLeads;
use Illuminate\Http\Request;

/** Lead forms of Meta and Google Ads. Each account has its own address; both sides are authenticated. */
class AdsWebhookController extends Controller
{
    public function meta(Request $request, string $key, AdLeads $ads)
    {
        $c = AdConnection::where('key', $key)->firstOrFail();
        if ($request->isMethod('get')) {
            abort_unless(hash_equals($c->meta_verify_token, (string) $request->query('hub_verify_token')), 403);

            return response((string) $request->query('hub_challenge'), 200, ['Content-Type' => 'text/plain']);
        }
        abort_unless($c->meta_app_secret && hash_equals('sha256=' . hash_hmac('sha256', $request->getContent(), $c->meta_app_secret), (string) $request->header('X-Hub-Signature-256')), 403);
        $ok = true;
        foreach ((array) $request->input('entry') as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $id = (string) ($change['value']['leadgen_id'] ?? '');
                if (($change['field'] ?? '') === 'leadgen' && ctype_digit($id)) {
                    $ok = $ads->fromMeta($c, $id) && $ok;
                }
            }
        }

        return response()->json(['ok' => $ok], $ok ? 200 : 503); // 503 = Meta delivers again
    }

    public function google(Request $request, string $key, AdLeads $ads)
    {
        $c = AdConnection::where('key', $key)->firstOrFail();
        abort_unless(hash_equals($c->google_key, (string) $request->input('google_key')), 403);
        abort_unless(is_string($request->input('lead_id')) && $request->input('lead_id') !== '', 400);
        $ads->fromGoogle($c, $request->all());

        return response()->json((object) []);
    }
}
