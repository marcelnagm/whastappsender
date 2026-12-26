<?php

namespace App\Http\Controllers;

use App\Models\WebTracker;
use App\Services\Web\WebTracking;
use Illuminate\Http\Request;

/** The public script of the website tracker and the endpoint it reports to. */
class WebTrackingController extends Controller
{
    public function script(string $key)
    {
        $t = WebTracker::where('key', $key)->where('enabled', true)->first();
        $endpoint = json_encode(route('track.collect', $key));
        $js = !$t ? '' : <<<JS
(function(){
  if (navigator.doNotTrack === '1' || navigator.globalPrivacyControl) return;
  try {
    var v = localStorage.getItem('sama_v');
    if (!v) { v = Array.from(crypto.getRandomValues(new Uint8Array(12)), function(b){return ('0'+b.toString(16)).slice(-2)}).join(''); localStorage.setItem('sama_v', v); }
    var q = new URL(location.href), sv = q.searchParams.get('sv');
    navigator.sendBeacon($endpoint, new Blob([JSON.stringify({v:v,u:location.href,t:document.title,r:document.referrer,sv:sv})], {type:'text/plain'}));
    if (sv) { q.searchParams.delete('sv'); history.replaceState(history.state, '', q.toString()); }
  } catch (e) {}
})();
JS;

        return response($js, 200, ['Content-Type' => 'application/javascript; charset=UTF-8', 'Cache-Control' => 'public, max-age=300']);
    }

    public function collect(Request $request, string $key, WebTracking $tracking)
    {
        $t = WebTracker::where('key', $key)->where('enabled', true)->first();
        $p = strlen($request->getContent()) <= 4000 ? json_decode($request->getContent(), true) : null;
        if ($t && is_array($p) && !array_filter($p, fn ($x) => $x !== null && !is_string($x))) {
            $tracking->record($t, $p);
        }

        return response('', 204, ['Access-Control-Allow-Origin' => '*']);
    }
}
