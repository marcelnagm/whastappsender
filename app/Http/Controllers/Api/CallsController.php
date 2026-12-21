<?php

namespace App\Http\Controllers\Api;

use App\Models\Contact;
use App\Models\PhoneCall;
use App\Models\TelephonySetting;
use App\Services\Telephony\Telephony;
use App\Services\Team\TeamContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth as A;
use Illuminate\Support\Str;

/** Phone calls: settings and webhook, the call list, logging a call by hand and click-to-call links. */
class CallsController extends ApiController
{
    private function shape(bool $secret): array
    {
        $s = TelephonySetting::for(A::id());

        return $s->only(['enabled', 'dial_template', 'create_contacts', 'task_on_missed']) + ($secret ? ['webhook_url' => $s->webhookUrl()] : ['webhook_url' => preg_replace('/token=.*/', 'token=…', $s->webhookUrl())]);
    }

    public function settings(Request $request)
    {
        return $this->success($this->shape($request->boolean('reveal')));
    }

    public function updateSettings(Request $request)
    {
        $d = $request->validate(['enabled' => 'sometimes|boolean', 'dial_template' => 'sometimes|string|max:200', 'create_contacts' => 'sometimes|boolean', 'task_on_missed' => 'sometimes|boolean', 'rotate_token' => 'sometimes|boolean']);
        if (isset($d['dial_template']) && !Telephony::validTemplate($d['dial_template'])) {
            return $this->error(__('The call link must start with tel:, sip:, callto: or https:// and contain {phone}.'), 422);
        }
        $s = TelephonySetting::for(A::id());
        if ($request->boolean('rotate_token')) {
            $d['webhook_token'] = Str::random(40);
        }
        unset($d['rotate_token']);
        $s->update($d);

        return $this->success($this->shape($request->boolean('rotate_token') || $request->boolean('reveal')));
    }

    public function index(Request $request)
    {
        $q = PhoneCall::where('user_id', A::id())
            ->when($request->query('contact_id'), fn ($w, $v) => $w->where('contact_id', (int) $v))
            ->when(in_array($request->query('direction'), ['in', 'out'], true), fn ($w) => $w->where('direction', $request->query('direction')))
            ->when($request->query('status'), fn ($w, $v) => $w->where('status', $v))
            ->when($request->query('days'), fn ($w, $v) => $w->where('started_at', '>=', now()->subDays(max(1, min(365, (int) $v)))))
            ->orderByDesc('started_at')->limit(200)->get();
        $names = Contact::where('user_id', A::id())->whereIn('id', $q->pluck('contact_id')->filter())->pluck('name', 'id');

        return $this->success(['calls' => $q->map(fn ($c) => $c->toArray() + ['contact' => $names[$c->contact_id] ?? null])->all()]);
    }

    public function store(Request $request, Telephony $svc)
    {
        $d = $request->validate(['contact_id' => 'required|integer', 'direction' => 'required|in:in,out', 'status' => 'sometimes|in:answered,missed,busy,failed', 'duration_sec' => 'nullable|integer|min:0|max:86400', 'started_at' => 'nullable|date', 'notes' => 'nullable|string|max:500']);
        $c = Contact::where('user_id', A::id())->findOrFail($d['contact_id']);

        return $this->success($svc->logManual(A::user(), TeamContext::actor($request) ?? A::user(), $c, $d), '', 201);
    }

    /** The link that starts a call to the contact from a softphone or web phone. */
    public function dial(Telephony $svc, int $contact)
    {
        $c = Contact::where('user_id', A::id())->findOrFail($contact);

        return $this->success(['url' => $svc->dialLink(A::id(), $c), 'phone' => $c->contact]);
    }
}
