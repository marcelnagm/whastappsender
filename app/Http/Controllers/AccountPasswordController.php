<?php

namespace App\Http\Controllers;

use App\Services\Team\TeamContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * Change your own password. It works on the real person signed in: a team member's request runs as the account owner, so the
 * ordinary profile page (which would edit the owner) is closed to members and this one is open to everybody.
 */
class AccountPasswordController extends Controller
{
    public function edit()
    {
        return view('account.password');
    }

    public function update(Request $request)
    {
        $user = TeamContext::actor($request);
        $request->validate(['current_password' => ['required', 'string'], 'password' => ['required', 'string', 'min:8', 'confirmed', 'different:current_password']]);

        if (!Hash::check((string) $request->input('current_password'), (string) $user->password)) {
            return back()->withErrors(['current_password' => __('The current password is incorrect.')]);
        }
        $user->forceFill(['password' => Hash::make($request->input('password'))])->save();

        return redirect()->route('account.password.edit')->with('success', __('Password updated.'));
    }
}
