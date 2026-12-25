<?php

namespace App\Services\Email;

use App\Models\Contact;
use App\Models\ContactSegment;
use App\Models\EmailCampaign;
use App\Models\EmailRecipient;
use App\Models\Instance;
use App\Models\User;
use App\Services\Consent\Consent;
use App\Services\Contacts\ContactFilter;
use Illuminate\Support\Str;

/**
 * E-mail campaigns through the account's own mailbox (SMTP). Only contacts with recorded consent receive them; every message
 * carries an unsubscribe link and header, an open pixel and click tracking. Sending is paced by the command email-campaigns:send.
 */
class EmailMarketing
{
    private const URL = '~https?://[^\s<>"\']+[^\s<>"\'.,;:!?)\]]~i';

    public function create(User $owner, User $actor, array $input): EmailCampaign
    {
        $d = validator($input, ['name' => 'required|string|max:120', 'subject' => 'required|string|max:180', 'body' => 'required|string|max:20000',
            'instance_id' => 'nullable|integer', 'segment_id' => 'nullable|integer', 'lifecycle_stage' => 'nullable|string|max:20'])->validate();
        $mailbox = Instance::where('user_id', $owner->id)->where('channel', 'email')->when(!empty($d['instance_id']), fn ($q) => $q->whereKey($d['instance_id']))->first();
        abort_unless($mailbox, 422, __('Connect an e-mail account first.'));
        if (!empty($d['segment_id'])) {
            abort_unless(ContactSegment::where('user_id', $owner->id)->whereKey($d['segment_id'])->exists(), 422, __('Choose one of your segments.'));
        }
        preg_match_all(self::URL, $d['body'], $m);

        return EmailCampaign::create(['user_id' => $owner->id, 'instance_id' => $mailbox->id, 'name' => $d['name'], 'subject' => str_replace(["\r", "\n"], ' ', $d['subject']), 'body' => $d['body'],
            'filters' => array_filter(['segment_id' => $d['segment_id'] ?? null, 'lifecycle_stage' => $d['lifecycle_stage'] ?? null]),
            'links' => array_values(array_unique($m[0])), 'created_by' => $actor->id, 'status' => 'draft']);
    }

    public function audience(EmailCampaign $c)
    {
        $q = Contact::where('contacts.user_id', $c->user_id)->where('consent_status', 'granted')->whereNull('ignore_me')->whereNotNull('email')->where('email', '!=', '');
        if ($stage = $c->filters['lifecycle_stage'] ?? null) {
            $q->where('lifecycle_stage', $stage);
        }
        if ($id = $c->filters['segment_id'] ?? null) {
            $segment = ContactSegment::where('user_id', $c->user_id)->findOrFail($id); // a deleted segment must never widen the audience
            app(ContactFilter::class)->apply($q, $c->user_id, (array) $segment->filters);
        }

        return $q;
    }

    public function start(EmailCampaign $c): int
    {
        abort_unless($c->status === 'draft', 422, __('This campaign was already started.'));
        $seen = [];
        $this->audience($c)->orderBy('contacts.id')->chunk(500, function ($contacts) use ($c, &$seen) {
            foreach ($contacts as $contact) {
                $email = mb_strtolower(trim($contact->email));
                if (isset($seen[$email]) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    continue;
                }
                $seen[$email] = true;
                EmailRecipient::create(['campaign_id' => $c->id, 'contact_id' => $contact->id, 'email' => $email, 'token' => Str::random(40), 'status' => 'pending']);
            }
        });
        abort_if(!$seen, 422, __('No contact with consent and e-mail matches this audience.'));
        $c->update(['status' => 'sending', 'started_at' => now()]);

        return count($seen);
    }

    public function cancel(EmailCampaign $c): void
    {
        abort_unless(in_array($c->status, ['draft', 'sending'], true), 422, __('This campaign has already finished.'));
        $c->update(['status' => 'canceled', 'finished_at' => now()]);
    }

    /** Sends up to $limit pending messages of the running campaigns. */
    public function sendPending(int $limit): int
    {
        $sent = 0;
        foreach (EmailCampaign::where('status', 'sending')->orderBy('id')->get() as $c) {
            $mailbox = Instance::where('user_id', $c->user_id)->where('channel', 'email')->find($c->instance_id);
            foreach (EmailRecipient::where('campaign_id', $c->id)->where('status', 'pending')->orderBy('id')->limit(max(0, $limit - $sent))->get() as $r) {
                // claimed first, so a crash or a second runner never sends the same message twice
                if (!EmailRecipient::whereKey($r->id)->where('status', 'pending')->update(['status' => 'sending'])) {
                    continue;
                }
                $contact = Contact::where('user_id', $c->user_id)->find($r->contact_id);
                if (!$mailbox || !$contact || $contact->consent_status !== 'granted' || $contact->ignore_me) {
                    $r->update(['status' => 'skipped']);
                    continue;
                }
                try {
                    $this->deliver($c, $r, $mailbox);
                    $r->update(['status' => 'sent', 'sent_at' => now()]);
                } catch (EmailException $e) {
                    $r->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 300)]);
                }
                $sent++;
            }
            if (!EmailRecipient::where('campaign_id', $c->id)->whereIn('status', ['pending', 'sending'])->exists()) {
                EmailCampaign::whereKey($c->id)->where('status', 'sending')->update(['status' => 'sent', 'finished_at' => now()]);
            }
        }

        return $sent;
    }

    private function deliver(EmailCampaign $c, EmailRecipient $r, Instance $mailbox): void
    {
        $unsubscribe = route('email.track.unsubscribe', $r->token);
        $links = (array) $c->links;
        $parts = preg_split('~(https?://[^\s<>"\']+[^\s<>"\'.,;:!?)\]])~i', $c->body, -1, PREG_SPLIT_DELIM_CAPTURE);
        $html = '';
        foreach ($parts as $i => $part) {
            $n = $i % 2 ? array_search($part, $links, true) : false;
            $html .= $n === false ? e($part) : '<a href="' . e(route('email.track.click', [$r->token, $n])) . '">' . e($part) . '</a>';
        }
        $html = '<div style="font-family:sans-serif;white-space:pre-line">' . $html . '</div><p style="font-size:12px;color:#777"><a href="' . e($unsubscribe) . '">' . e(__('Unsubscribe')) . '</a></p>'
            . '<img src="' . e(route('email.track.open', $r->token)) . '" width="1" height="1" alt="">';

        EmailClient::for($mailbox)->send($r->email, $c->subject, $c->body . "\n\n" . __('Unsubscribe') . ': ' . $unsubscribe, [
            'html' => $html, 'headers' => ['List-Unsubscribe' => '<' . $unsubscribe . '>', 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click', 'Precedence' => 'bulk'],
        ]);
    }

    public function unsubscribe(EmailRecipient $r, ?string $ip): void
    {
        if ($contact = Contact::find($r->contact_id)) {
            app(Consent::class)->revoke($contact, 'email', __('Unsubscribe'), $ip);
        }
        $r->unsubscribed_at ??= now();
        $r->save();
    }

    public function present(EmailCampaign $c): array
    {
        $q = EmailRecipient::where('campaign_id', $c->id);
        $n = fn (string $col) => (clone $q)->whereNotNull($col)->count();

        return ['id' => $c->id, 'name' => $c->name, 'subject' => $c->subject, 'body' => $c->body, 'status' => $c->status, 'filters' => $c->filters ?: (object) [],
            'recipients' => (clone $q)->count(), 'sent' => $n('sent_at'), 'failed' => (clone $q)->where('status', 'failed')->count(),
            'opened' => $n('opened_at'), 'clicked' => $n('clicked_at'), 'unsubscribed' => $n('unsubscribed_at'), 'created_at' => $c->created_at?->toIso8601String()];
    }
}
