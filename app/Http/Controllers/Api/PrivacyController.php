<?php

namespace App\Http\Controllers\Api;

use App\Models\AuditLog;
use App\Models\Contact;
use App\Services\Consent\Consent;
use App\Services\Contacts\ContactPrivacy;
use App\Services\Team\TeamContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** Consent records, data-subject requests (LGPD) and the audit log over REST and MCP. */
class PrivacyController extends ApiController
{
    private function contact(Contact $contact): Contact
    {
        abort_unless((int) $contact->user_id === (int) Auth::id(), 404);

        return $contact;
    }

    /** Consent status and the last records of a contact. */
    public function consent(Contact $contact)
    {
        $c = $this->contact($contact);
        $log = DB::table('consent_logs')->where('user_id', Auth::id())->where('contact_id', $c->id)->orderByDesc('id')->limit(50)->get(['action', 'source', 'evidence', 'ip', 'actor_id', 'created_at']);

        return $this->success(['contact_id' => $c->id, 'status' => $c->consent_status ?: 'unknown', 'source' => $c->consent_source, 'since' => $c->consent_at, 'opted_out' => (int) $c->ignore_me === 1, 'log' => $log]);
    }

    /** Records consent given (grant) or an opt-out (revoke). An opt-out also covers the same person on other channels. */
    public function recordConsent(Request $request, Contact $contact)
    {
        $c = $this->contact($contact);
        $d = $request->validate(['action' => 'required|in:grant,revoke', 'source' => 'nullable|string|max:40', 'evidence' => 'nullable|string|max:1000']);
        $actor = TeamContext::actor($request)?->id;
        $svc = app(Consent::class);
        $source = $d['source'] ?? 'api';
        $d['action'] === 'grant' ? $svc->grant($c, $source, $d['evidence'] ?? null, $request->ip(), $actor) : $svc->revoke($c, $source, $d['evidence'] ?? null, $request->ip(), $actor);

        return $this->consent($c);
    }

    /** Everything kept about the person (data-subject access request). */
    public function export(Contact $contact)
    {
        return $this->success(app(ContactPrivacy::class)->export($this->contact($contact)));
    }

    /** Erases the personal data of the person (needs confirm=true). Cannot be undone. */
    public function erase(Request $request, Contact $contact)
    {
        $c = $this->contact($contact);
        $request->validate(['confirm' => 'required|accepted']);

        return $this->success(app(ContactPrivacy::class)->erase($c), __('Personal data erased.'));
    }

    /** Who did what: filter by actor_id, q (action text) and page. */
    public function audit(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        $logs = AuditLog::where('user_id', Auth::id())
            ->when($request->query('actor_id'), fn ($w, $a) => $w->where('actor_id', (int) $a))
            ->when($q !== '', fn ($w) => $w->where('action', 'like', '%' . str_replace(['%', '_'], ['\%', '\_'], $q) . '%'))
            ->orderByDesc('id')->paginate(min(100, max(1, (int) $request->query('per_page', 50))));

        return $this->success($logs);
    }
}
