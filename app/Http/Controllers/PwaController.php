<?php

namespace App\Http\Controllers;

use App\Services\Push\WebPush;
use App\Services\Team\TeamContext;
use Illuminate\Http\Request;

/** Installable app (manifest + service worker) and browser push notifications. */
class PwaController extends Controller
{
    public function manifest()
    {
        $name = config('app.name', 'SAMA');

        return response()->json([
            'name' => $name, 'short_name' => mb_substr($name, 0, 12), 'description' => __('WhatsApp and omnichannel CRM'),
            'start_url' => '/chat', 'scope' => '/', 'display' => 'standalone', 'orientation' => 'portrait-primary',
            'background_color' => '#f8fafc', 'theme_color' => '#0d6efd', 'lang' => app()->getLocale(),
            'icons' => [
                ['src' => '/images/pwa-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any maskable'],
                ['src' => '/images/pwa-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any maskable'],
            ],
            'shortcuts' => [['name' => __('Conversations'), 'url' => '/chat'], ['name' => __('Sales operations'), 'url' => '/sales-ops']],
        ], 200, ['Content-Type' => 'application/manifest+json']);
    }

    public function index(WebPush $push)
    {
        $me = TeamContext::actor();

        return view('pwa.index', ['configured' => $push->configured(), 'publicKey' => $push->publicKey(), 'devices' => $me->pushSubscriptions()->count()]);
    }

    /** What the service worker shows when a push arrives: the newest unread notification of the signed-in person. */
    public function latest(Request $request)
    {
        $me = TeamContext::actor($request);
        $n = $me->unreadNotifications()->latest()->first();

        return response()->json($n ? ['title' => $n->data['title'] ?? config('app.name'), 'message' => $n->data['message'] ?? '', 'url' => $n->data['url'] ?? url('/chat'), 'count' => $me->unreadNotifications()->count()]
            : ['title' => config('app.name'), 'message' => '', 'url' => url('/chat'), 'count' => 0])->header('Cache-Control', 'no-store');
    }

    public function subscribe(Request $request, WebPush $push)
    {
        $d = $request->validate(['endpoint' => 'required|url|max:1000', 'keys.p256dh' => 'nullable|string|max:200', 'keys.auth' => 'nullable|string|max:100']);
        $push->subscribe((int) TeamContext::actor($request)->id, $d['endpoint'], $d['keys']['p256dh'] ?? null, $d['keys']['auth'] ?? null, $request->userAgent());

        return response()->json(['ok' => true]);
    }

    public function unsubscribe(Request $request, WebPush $push)
    {
        $d = $request->validate(['endpoint' => 'required|string|max:1000']);
        $push->unsubscribe((int) TeamContext::actor($request)->id, $d['endpoint']);

        return response()->json(['ok' => true]);
    }

    public function test(Request $request, WebPush $push)
    {
        $me = TeamContext::actor($request);
        $me->notify(new \App\Notifications\AutomationNotice(__('Push notifications are working on this device.'), url('/chat')));

        return response()->json(['ok' => true, 'woken' => $push->configured() ? $push->wake((int) $me->id) : 0]);
    }
}
