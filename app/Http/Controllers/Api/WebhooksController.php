<?php

namespace App\Http\Controllers\Api;

use App\Models\OutboundWebhook;
use App\Models\WebhookDelivery;
use App\Services\Webhooks\OutboundWebhooks;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/** Outbound webhooks through REST / MCP: endpoints, event catalog with sample bodies, delivery log and redelivery. */
class WebhooksController extends ApiController
{
    private function mine(int $id): OutboundWebhook
    {
        return OutboundWebhook::where('user_id', Auth::id())->findOrFail($id);
    }

    public function index()
    {
        return $this->success(['webhooks' => OutboundWebhook::where('user_id', Auth::id())->orderBy('id')->get()->makeHidden('secret')]);
    }

    public function events()
    {
        $samples = OutboundWebhooks::samples();

        return $this->success(['events' => collect(OutboundWebhooks::EVENTS)->map(fn ($e) => ['event' => $e, 'sample' => ['id' => 'delivery-uuid', 'event' => $e, 'created_at' => now()->toIso8601String(), 'data' => $samples[$e]]])->values(),
            'headers' => ['X-Sama-Event', 'X-Sama-Delivery', 'X-Sama-Signature: sha256=<HMAC-SHA256 of the raw body with the secret>']]);
    }

    public function store(Request $r)
    {
        $d = $r->validate(['name' => 'required|string|max:80', 'url' => 'required|url|max:500', 'events' => 'required|array|min:1', 'events.*' => 'in:' . implode(',', OutboundWebhooks::EVENTS)]);
        if (!OutboundWebhooks::urlAllowed($d['url'])) {
            return $this->error(__('Use a public https address.'), 422);
        }
        if (OutboundWebhook::where('user_id', Auth::id())->count() >= OutboundWebhooks::MAX_HOOKS) {
            return $this->error(__('Limit of :n endpoints reached.', ['n' => OutboundWebhooks::MAX_HOOKS]), 422);
        }
        $h = OutboundWebhook::create(['user_id' => Auth::id(), 'name' => $d['name'], 'url' => $d['url'], 'secret' => Str::random(40), 'events' => array_values(array_unique($d['events'])), 'active' => true]);

        // the secret is returned here and when asked for with ?reveal=1 on show; verify signatures with it
        return $this->success($h->makeVisible('secret')->toArray(), 'Created', 201);
    }

    public function show(Request $r, int $webhook)
    {
        $h = $this->mine($webhook);
        if (!$r->boolean('reveal')) {
            $h->makeHidden('secret');
        }

        return $this->success($h);
    }

    public function update(Request $r, int $webhook)
    {
        $h = $this->mine($webhook);
        $d = $r->validate(['name' => 'sometimes|string|max:80', 'url' => 'sometimes|url|max:500', 'events' => 'sometimes|array|min:1', 'events.*' => 'in:' . implode(',', OutboundWebhooks::EVENTS), 'active' => 'sometimes|boolean']);
        if (isset($d['url']) && !OutboundWebhooks::urlAllowed($d['url'])) {
            return $this->error(__('Use a public https address.'), 422);
        }
        if (array_key_exists('active', $d) && $d['active']) {
            $d['failures'] = 0;
        }
        $h->update($d);

        return $this->success($h->fresh()->makeHidden('secret'));
    }

    public function destroy(int $webhook)
    {
        $h = $this->mine($webhook);
        WebhookDelivery::where('webhook_id', $h->id)->delete();
        $h->delete();

        return $this->success(['deleted' => true]);
    }

    public function test(OutboundWebhooks $s, int $webhook)
    {
        $d = $s->queue($this->mine($webhook), 'ping', ['message' => 'Test event from SAMA']);

        return $this->success(['delivery' => $d->uuid], 'Queued');
    }

    public function deliveries(Request $r, int $webhook)
    {
        $h = $this->mine($webhook);
        $rows = WebhookDelivery::where('webhook_id', $h->id)->when($r->filled('ok'), fn ($q) => $q->where('ok', $r->boolean('ok')))->latest('id')->limit(min(100, (int) $r->input('limit', 25)))->get()
            ->map(fn ($d) => ['id' => $d->id, 'uuid' => $d->uuid, 'event' => $d->event, 'ok' => (bool) $d->ok, 'status_code' => $d->status_code, 'attempts' => $d->attempts, 'error' => $d->error, 'created_at' => $d->created_at]);

        return $this->success(['deliveries' => $rows]);
    }

    public function redeliver(OutboundWebhooks $s, int $delivery)
    {
        $d = WebhookDelivery::whereIn('webhook_id', OutboundWebhook::where('user_id', Auth::id())->pluck('id'))->findOrFail($delivery);
        $s->redeliver($d);

        return $this->success(['queued' => $d->uuid]);
    }
}
