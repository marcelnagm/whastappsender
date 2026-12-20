<?php

namespace App\Http\Controllers;

use App\Models\PortalSetting;
use App\Models\User;
use App\Services\Portal\Portal;
use Illuminate\Http\Request;

/** Customer portal: the long random link is the access; every action is scoped to that customer and throttled. */
class PublicPortalController extends Controller
{
    public function __construct(private Portal $portal)
    {
    }

    private function link(string $token)
    {
        return $this->portal->resolve($token) ?? abort(404);
    }

    public function show(string $token)
    {
        $link = $this->link($token);
        $cfg = PortalSetting::for($link->user_id);

        return response()->view('portal.index', ['d' => $this->portal->view($link), 'cfg' => $cfg, 'token' => $token, 'company' => User::find($link->user_id)?->name])
            ->header('X-Robots-Tag', 'noindex, nofollow')->header('Referrer-Policy', 'no-referrer');
    }

    public function ticket(Request $request, string $token)
    {
        $link = $this->link($token);
        $d = $request->validate(['subject' => 'required|string|min:3|max:160', 'description' => 'nullable|string|max:5000']);
        $t = $this->portal->openTicket($link, $d['subject'], (string) ($d['description'] ?? ''));

        return redirect()->route('portal.show', $token)->with('portal_ok', __('Ticket #:n opened.', ['n' => $t->number]));
    }

    public function reply(Request $request, string $token, int $ticket)
    {
        $link = $this->link($token);
        $d = $request->validate(['body' => 'required|string|min:1|max:5000']);
        $this->portal->reply($link, $ticket, $d['body']);

        return redirect()->route('portal.show', $token)->with('portal_ok', __('Message sent.'));
    }
}
