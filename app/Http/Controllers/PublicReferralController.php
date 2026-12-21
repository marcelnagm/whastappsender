<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Referrals\Referrals;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Public page a friend opens from the personal link. The code is the access; submissions are throttled. */
class PublicReferralController extends Controller
{
    public function __construct(private Referrals $svc)
    {
    }

    private function page(string $view, array $data)
    {
        return response()->view($view, $data)->header('X-Robots-Tag', 'noindex, nofollow')->header('Referrer-Policy', 'no-referrer');
    }

    public function show(string $code)
    {
        $r = $this->svc->resolve($code);

        return $this->page('referral.public', $r + ['company' => User::find($r['setting']->user_id)?->name, 'code' => $code, 'done' => false]);
    }

    public function submit(Request $request, string $code)
    {
        $r = $this->svc->resolve($code);
        $d = $request->validate(['name' => 'required|string|min:2|max:120', 'phone' => 'required|string|max:40', 'website' => 'nullable|max:0']); // "website" is a honeypot
        try {
            $this->svc->submit($code, $d['name'], $d['phone']);
        } catch (HttpException $e) {
            return back()->withInput()->withErrors(['phone' => $e->getMessage() ?: __('Try again later.')]);
        }

        return $this->page('referral.public', $r + ['company' => User::find($r['setting']->user_id)?->name, 'code' => $code, 'done' => true]);
    }
}
