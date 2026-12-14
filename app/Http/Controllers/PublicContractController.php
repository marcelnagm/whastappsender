<?php

namespace App\Http\Controllers;

use App\Models\Contract;
use App\Models\User;
use App\Services\Accounts\Contracts;
use Illuminate\Http\Request;

/** What the customer sees: no login, the long random token is the access. */
class PublicContractController extends Controller
{
    public function __construct(private Contracts $contracts)
    {
    }

    public function show(string $token)
    {
        $c = $this->find($token);

        return response()->view('contracts.public', ['c' => $c, 'company' => User::find($c->user_id)?->name])->header('X-Robots-Tag', 'noindex, nofollow')->header('Referrer-Policy', 'no-referrer');
    }

    public function sign(Request $request, string $token)
    {
        $c = $this->find($token);
        $d = $request->validate(['name' => 'required|string|min:3|max:120', 'agree' => 'accepted']);
        $this->contracts->sign($c, $d['name'], (string) $request->ip());

        return redirect()->route('contracts.public.show', $token)->with('done', __('Thank you! Your signature was recorded.'));
    }

    public function decline(Request $request, string $token)
    {
        $this->contracts->decline($this->find($token), (string) $request->ip());

        return redirect()->route('contracts.public.show', $token)->with('done', __('Your answer was recorded.'));
    }

    private function find(string $token): Contract
    {
        abort_unless(preg_match('/^[a-z0-9]{40}$/', $token), 404);
        $c = Contract::where('token', $token)->firstOrFail();
        abort_if($c->status === 'draft' || $c->status === 'cancelled', 404);

        return $c;
    }
}
