<?php

namespace App\Services\Portal;

use App\Models\Booking;
use App\Models\Charge;
use App\Models\Chat;
use App\Models\Contact;
use App\Models\Contract;
use App\Models\Order;
use App\Models\PortalLink;
use App\Models\PortalSetting;
use App\Models\Proposal;
use App\Models\Ticket;
use App\Models\TicketComment;
use App\Models\User;
use App\Services\Copilot\ChatSender;
use App\Services\SalesOps\Tickets;
use Illuminate\Support\Str;

/**
 * Customer portal: a magic link (long random token, only its hash is stored, expires, revocable) opens a read view of
 * the customer's own tickets, contracts, proposals, orders/charges and bookings, and lets them open or answer a ticket.
 */
class Portal
{
    /** @return array{url:string,expires_at:\Illuminate\Support\Carbon} */
    public function issue(User $owner, Contact $contact, ?int $by = null): array
    {
        abort_unless((int) $contact->user_id === (int) $owner->id, 404);
        $cfg = PortalSetting::for($owner->id);
        abort_unless($cfg->enabled, 422, __('Turn on the customer portal first.'));
        $token = Str::random(48);
        $link = PortalLink::create(['user_id' => $owner->id, 'contact_id' => $contact->id, 'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addDays(max(1, $cfg->link_days)), 'created_by' => $by]);

        return ['url' => route('portal.show', $token), 'expires_at' => $link->expires_at];
    }

    /** Sends the link to the customer through their latest conversation. @return string|null the reason it was not sent */
    public function send(User $owner, Contact $contact, string $url, ?int $by = null): ?string
    {
        $chat = Chat::where('user_id', $owner->id)->where('contact_id', $contact->id)->orderByDesc('last_message_at')->first();
        if (!$chat) {
            return __('The customer has no conversation to send it to.');
        }
        $r = app(ChatSender::class)->send($chat, __('Your customer area (tickets, contracts, proposals and payments): :u', ['u' => $url]), 'portal', $by);

        return is_string($r) ? $r : null;
    }

    public function revoke(User $owner, Contact $contact): int
    {
        return PortalLink::where('user_id', $owner->id)->where('contact_id', $contact->id)->delete();
    }

    public function resolve(string $token): ?PortalLink
    {
        if (!preg_match('/^[A-Za-z0-9]{48}$/', $token)) {
            return null;
        }
        $link = PortalLink::where('token_hash', hash('sha256', $token))->where('expires_at', '>', now())->first();
        if (!$link || !PortalSetting::for($link->user_id)->enabled) {
            return null;
        }
        if (!$link->last_used_at || $link->last_used_at->lt(now()->subMinutes(10))) {
            $link->update(['last_used_at' => now()]);
        }

        return $link;
    }

    /** Everything the customer may see (never internal notes). */
    public function view(PortalLink $link): array
    {
        $uid = (int) $link->user_id;
        $cid = (int) $link->contact_id;
        $deals = \App\Models\Deal::where('user_id', $uid)->where('contact_id', $cid)->pluck('id');
        $tickets = Ticket::where('user_id', $uid)->where('contact_id', $cid)->orderByDesc('id')->limit(30)->get();
        $comments = TicketComment::whereIn('ticket_id', $tickets->pluck('id'))->where('internal', false)->orderBy('id')->get()->groupBy('ticket_id');

        return [
            'contact' => Contact::find($cid),
            'tickets' => $tickets->map(fn ($t) => ['id' => $t->id, 'number' => $t->number, 'subject' => $t->subject, 'status' => $t->status, 'created_at' => $t->created_at,
                'comments' => ($comments[$t->id] ?? collect())->map(fn ($c) => ['mine' => $c->user_id === null, 'body' => $c->body, 'at' => $c->created_at])->all()])->all(),
            'contracts' => Contract::where('user_id', $uid)->where('contact_id', $cid)->where('status', '!=', 'draft')->orderByDesc('id')->limit(20)->get(['title', 'number', 'status', 'token', 'total', 'ends_on']),
            'proposals' => Proposal::where('user_id', $uid)->whereIn('deal_id', $deals)->whereNotNull('sent_at')->orderByDesc('id')->limit(20)->get(['title', 'number', 'status', 'token', 'total', 'valid_until']),
            'orders' => Order::where('user_id', $uid)->where('contact_id', $cid)->orderByDesc('id')->limit(20)->get(['id', 'number', 'status', 'total', 'created_at']),
            'charges' => Charge::where('user_id', $uid)->where('contact_id', $cid)->orderByDesc('id')->limit(20)->get(['description', 'amount', 'method', 'status', 'due_date', 'pix_payload', 'boleto_line', 'boleto_url', 'invoice_url']),
            'bookings' => Booking::where('user_id', $uid)->where('contact_id', $cid)->where('starts_at', '>=', now()->subDay())->orderBy('starts_at')->limit(10)->get(['name', 'starts_at', 'status', 'meeting_url']),
        ];
    }

    public function openTicket(PortalLink $link, string $subject, string $description): Ticket
    {
        abort_unless(PortalSetting::for($link->user_id)->allow_tickets, 403);
        abort_if(Ticket::where('user_id', $link->user_id)->where('contact_id', $link->contact_id)->where('created_at', '>=', now()->subHour())->count() >= 5, 429);

        return app(Tickets::class)->create((int) $link->user_id, null, ['contact_id' => $link->contact_id, 'subject' => mb_substr($subject, 0, 160), 'description' => mb_substr($description, 0, 5000), 'category' => 'portal']);
    }

    public function reply(PortalLink $link, int $ticketId, string $body): TicketComment
    {
        $t = Ticket::where('user_id', $link->user_id)->where('contact_id', $link->contact_id)->findOrFail($ticketId);
        $c = app(Tickets::class)->comment($t, null, $body, false);
        if (in_array($t->status, ['solved', 'closed'], true)) {
            $t->update(['status' => 'open', 'solved_at' => null]);
        }

        return $c;
    }
}
