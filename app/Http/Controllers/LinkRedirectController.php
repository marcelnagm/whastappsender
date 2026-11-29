<?php

namespace App\Http\Controllers;

use App\Models\TrackedLink;
use App\Services\Copilot\LinkTracker;
use Illuminate\Http\Request;

/** Public short address of a tracked link: records the click and redirects. Never reveals who owns the link. */
class LinkRedirectController extends Controller
{
    public function go(Request $request, string $code)
    {
        $link = TrackedLink::where('code', $code)->first();
        abort_if(!$link || !LinkTracker::validUrl($link->url), 404);
        app(LinkTracker::class)->click($link, $request);

        return redirect()->away($link->url, 302, ['Referrer-Policy' => 'no-referrer', 'Cache-Control' => 'no-store']);
    }
}
