<?php

namespace App\Http\Controllers\Api;

use App\Models\PushSubscription;
use App\Services\Push\WebPush;
use App\Services\Team\TeamContext;
use Illuminate\Http\Request;

/** Browser / installed-app push notifications for the person behind the token (not the account owner). */
class PushController extends ApiController
{
    public function status(WebPush $push)
    {
        $me = TeamContext::actor(request());

        return $this->success(['configured' => $push->configured(), 'public_key' => $push->publicKey(),
            'devices' => PushSubscription::where('user_id', $me->id)->get(['id', 'user_agent', 'last_pushed_at', 'created_at'])]);
    }

    public function subscribe(Request $r, WebPush $push)
    {
        $d = $r->validate(['endpoint' => 'required|url|max:1000', 'keys.p256dh' => 'nullable|string|max:200', 'keys.auth' => 'nullable|string|max:100']);
        $s = $push->subscribe((int) TeamContext::actor($r)->id, $d['endpoint'], $d['keys']['p256dh'] ?? null, $d['keys']['auth'] ?? null, $r->userAgent());

        return $this->success(['id' => $s->id], 'Subscribed', 201);
    }

    public function unsubscribe(Request $r, WebPush $push)
    {
        $d = $r->validate(['endpoint' => 'required|string|max:1000']);

        return $this->success(['removed' => $push->unsubscribe((int) TeamContext::actor($r)->id, $d['endpoint'])]);
    }

    public function test(WebPush $push)
    {
        $me = TeamContext::actor(request());
        $me->notify(new \App\Notifications\AutomationNotice(__('Push notifications are working on this device.'), url('/chat')));

        return $this->success(['configured' => $push->configured(), 'woken' => $push->configured() ? $push->wake((int) $me->id) : 0]);
    }
}
