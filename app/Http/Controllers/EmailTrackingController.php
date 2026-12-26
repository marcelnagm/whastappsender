<?php

namespace App\Http\Controllers;

use App\Models\EmailCampaign;
use App\Models\EmailRecipient;
use App\Services\Email\EmailMarketing;
use Illuminate\Http\Request;

/** Public links of the marketing e-mails: open pixel, click redirect and unsubscribe. */
class EmailTrackingController extends Controller
{
    public function open(string $token)
    {
        EmailRecipient::where('token', $token)->whereNull('opened_at')->update(['opened_at' => now()]);

        return response(base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'), 200, ['Content-Type' => 'image/gif', 'Cache-Control' => 'no-store']);
    }

    public function click(string $token, int $link)
    {
        $r = EmailRecipient::where('token', $token)->firstOrFail();
        // only addresses written in the campaign: never an open redirect
        $url = EmailCampaign::findOrFail($r->campaign_id)->links[$link] ?? null;
        abort_unless($url, 404);
        $r->clicked_at ??= now();
        $r->opened_at ??= now();
        $r->save();

        $userId = (int) EmailCampaign::whereKey($r->campaign_id)->value('user_id');

        return redirect()->away(app(\App\Services\Web\WebTracking::class)->decorate($userId, (int) $r->contact_id, $url));
    }

    /** GET only asks: mail scanners open every link. */
    public function confirm(string $token)
    {
        $r = EmailRecipient::where('token', $token)->firstOrFail();

        return view('email-campaigns.unsubscribe', ['token' => $token, 'done' => (bool) $r->unsubscribed_at]);
    }

    public function unsubscribe(Request $request, string $token, EmailMarketing $marketing)
    {
        $marketing->unsubscribe(EmailRecipient::where('token', $token)->firstOrFail(), $request->ip());

        return view('email-campaigns.unsubscribe', ['token' => $token, 'done' => true]);
    }
}
