<?php

namespace App\Http\Controllers\Api;

use App\Models\Contact;
use App\Models\PortalSetting;
use App\Services\Portal\Portal;
use App\Services\Team\TeamContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Customer portal: settings, magic links (optionally sent in the conversation) and revoking them. */
class PortalController extends ApiController
{
    private function shape(): array
    {
        return PortalSetting::for(Auth::id())->only(['enabled', 'title', 'welcome', 'link_days', 'allow_tickets']);
    }

    public function settings()
    {
        return $this->success($this->shape());
    }

    public function updateSettings(Request $request)
    {
        $d = $request->validate(['enabled' => 'sometimes|boolean', 'title' => 'nullable|string|max:120', 'welcome' => 'nullable|string|max:1000', 'link_days' => 'sometimes|integer|min:1|max:365', 'allow_tickets' => 'sometimes|boolean']);
        PortalSetting::updateOrCreate(['user_id' => Auth::id()], $d);

        return $this->success($this->shape());
    }

    /** Creates a magic link for the contact; send=true also sends it in their latest conversation. The link is shown only now. */
    public function createLink(Request $request, Portal $portal)
    {
        $d = $request->validate(['contact_id' => 'required|integer', 'send' => 'sometimes|boolean']);
        $contact = Contact::where('user_id', Auth::id())->findOrFail($d['contact_id']);
        $actor = TeamContext::actor($request);
        $l = $portal->issue(Auth::user(), $contact, $actor?->id);
        $sent = null;
        if ($request->boolean('send')) {
            $why = $portal->send(Auth::user(), $contact, $l['url'], $actor?->id);
            $sent = $why === null ? true : $why;
        }

        return $this->success(['url' => $l['url'], 'expires_at' => $l['expires_at'], 'sent' => $sent], $l['url'], 201);
    }

    public function revoke(Request $request, Portal $portal)
    {
        $d = $request->validate(['contact_id' => 'required|integer']);
        $contact = Contact::where('user_id', Auth::id())->findOrFail($d['contact_id']);

        return $this->success(['revoked' => $portal->revoke(Auth::user(), $contact)], __('Portal links revoked.'));
    }
}
