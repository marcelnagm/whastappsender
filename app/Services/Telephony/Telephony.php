<?php

namespace App\Services\Telephony;

use App\Models\Contact;
use App\Models\PhoneCall;
use App\Models\TelephonySetting;
use App\Models\User;
use App\Notifications\AutomationNotice;
use App\Services\Contacts\ContactDuplicates;
use App\Services\Forms\ContactFormFields;
use App\Services\Tasks\FollowUps;

/**
 * Phone calls on the customer's timeline. The account's telephony provider (Twilio, Zenvia, Twilio-compatible PBX, any system
 * that can call a URL) posts each finished call to a webhook with the account's secret; calls can also be logged by hand.
 * Click-to-call is a link built from a template ("tel:{phone}", a SIP/softphone scheme or a web softphone URL).
 */
class Telephony
{
    private const STATUS = ['completed' => 'answered', 'answered' => 'answered', 'in-progress' => 'answered', 'no-answer' => 'missed', 'missed' => 'missed', 'canceled' => 'missed', 'cancelled' => 'missed',
        'busy' => 'busy', 'failed' => 'failed', 'voicemail' => 'missed'];

    /** First of the given keys that has a value (providers name the same thing differently). */
    private static function pick(array $p, array $keys): mixed
    {
        foreach ($keys as $k) {
            if (isset($p[$k]) && $p[$k] !== '' && is_scalar($p[$k])) {
                return $p[$k];
            }
        }

        return null;
    }

    /** Accepts the generic JSON (id, direction, from, to, status, duration, started_at, recording_url) and Twilio-style fields. @return PhoneCall|null null when ignored */
    public function ingest(int $userId, array $p): ?PhoneCall
    {
        $cfg = TelephonySetting::for($userId);
        if (!$cfg->enabled) {
            return null;
        }
        $dir = strtolower((string) self::pick($p, ['direction', 'Direction']));
        $dir = str_contains($dir, 'out') ? 'out' : 'in';
        $from = (string) self::pick($p, ['from', 'From', 'caller']);
        $to = (string) self::pick($p, ['to', 'To', 'called']);
        $number = ContactFormFields::normalizePhone($dir === 'in' ? $from : $to);
        $key = $number ? ContactDuplicates::phoneKey($number) : null;
        if (!$number || !$key) {
            return null; // withheld or unusable number: nothing to attach it to
        }
        $status = self::STATUS[strtolower((string) self::pick($p, ['status', 'CallStatus']))] ?? 'missed';
        $secs = max(0, min(86400, (int) self::pick($p, ['duration', 'CallDuration', 'duration_sec'])));
        if ($status === 'answered' && $secs === 0) {
            $status = 'missed';
        }
        $pid = self::pick($p, ['id', 'CallSid', 'call_id']);
        $pid = $pid !== null ? mb_substr((string) $pid, 0, 80) : null;
        if ($pid && PhoneCall::where('user_id', $userId)->where('provider_id', $pid)->exists()) {
            return null; // providers repeat notifications
        }
        $rec = (string) self::pick($p, ['recording_url', 'RecordingUrl']);
        $startedRaw = self::pick($p, ['started_at', 'Timestamp', 'start_time']);
        try {
            $started = $startedRaw ? \Illuminate\Support\Carbon::parse((string) $startedRaw) : now();
        } catch (\Throwable $e) {
            $started = now();
        }

        $contact = Contact::where('user_id', $userId)->get(['id', 'contact'])->first(fn ($c) => ContactDuplicates::phoneKey($c->contact) === $key);
        $contact = $contact ? Contact::find($contact->id) : null;
        if (!$contact && $cfg->create_contacts && $dir === 'in') {
            $contact = Contact::create(['user_id' => $userId, 'contact' => $number, 'name' => '+' . $number, 'status' => 'ativo']);
        }
        $agent = null;
        if ($email = self::pick($p, ['agent_email'])) {
            $agent = User::where(fn ($q) => $q->where('id', $userId)->orWhere('parent_user_id', $userId))->where('email', (string) $email)->value('id');
        }

        $call = PhoneCall::create(['user_id' => $userId, 'contact_id' => $contact?->id, 'agent_id' => $agent, 'direction' => $dir, 'status' => $status, 'number' => $number, 'duration_sec' => $secs,
            'started_at' => $started, 'recording_url' => str_starts_with($rec, 'https://') ? mb_substr($rec, 0, 500) : null, 'provider_id' => $pid, 'source' => 'webhook']);
        $this->afterCall($call, $cfg, $contact);

        return $call;
    }

    /** A call logged by a person. */
    public function logManual(User $owner, User $actor, Contact $contact, array $d): PhoneCall
    {
        $call = PhoneCall::create(['user_id' => $owner->id, 'contact_id' => $contact->id, 'agent_id' => $actor->id, 'direction' => $d['direction'], 'status' => $d['status'] ?? 'answered', 'number' => (string) $contact->contact,
            'duration_sec' => max(0, min(86400, (int) ($d['duration_sec'] ?? 0))), 'started_at' => !empty($d['started_at']) ? \Illuminate\Support\Carbon::parse($d['started_at']) : now(), 'source' => 'manual', 'notes' => isset($d['notes']) ? mb_substr((string) $d['notes'], 0, 500) : null]);

        return $call;
    }

    /** A missed inbound call asks for a call back (once per open task) and tells the owner. */
    private function afterCall(PhoneCall $call, TelephonySetting $cfg, ?Contact $contact): void
    {
        if ($call->direction !== 'in' || $call->status !== 'missed' || !$cfg->task_on_missed) {
            return;
        }
        $owner = User::find($call->user_id);
        if (!$owner) {
            return;
        }
        $name = $contact?->name ?: '+' . $call->number;
        $title = __('Call back :n', ['n' => $name]);
        if (!\App\Models\Task::where('user_id', $owner->id)->where('title', $title)->whereNull('done_at')->exists()) {
            app(FollowUps::class)->create($owner, $owner, ['title' => $title, 'assigned_to' => $owner->id, 'due_at' => now()->addHour()->format('Y-m-d\TH:i'), 'contact_id' => $contact?->id]);
        }
        $owner->notify(new AutomationNotice(__('Missed call from :n', ['n' => $name]), route('salesops.index', 'calls')));
    }

    /** The link that starts a call from the browser (softphone / web phone) for a number. */
    public function dialLink(int $userId, Contact $contact): string
    {
        $phone = preg_replace('/\D+/', '', (string) $contact->contact);
        $tpl = TelephonySetting::for($userId)->dial_template;

        return str_replace('{phone}', $phone, $tpl);
    }

    public static function validTemplate(string $t): bool
    {
        return str_contains($t, '{phone}') && preg_match('#^(tel:|sip:|sips:|callto:|https://)#i', $t) === 1 && strlen($t) <= 200;
    }
}
