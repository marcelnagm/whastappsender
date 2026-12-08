<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * "Forgot my password", on top of Laravel's own password broker (config/auth.php `passwords`, table `password_resets`):
 * single-use hashed tokens that expire, and a throttle on requests. No package needed.
 */
class PasswordResetController extends Controller
{
    public function request()
    {
        return view('auth.forgot-password');
    }

    public function email(Request $request)
    {
        $data = $request->validate(['email' => ['required', 'string', 'email', 'max:255']]);

        // Same answer whether or not the address has an account: the form must not tell who is registered
        $generic = back()->with('success', __('If that email belongs to an account, a reset link is on its way.'));

        if (config('demo.enabled')) {
            return back()->withErrors(['email' => __('Password reset is turned off in presentation mode.')]);
        }

        // the broker throttles repeated requests for the same account itself and sends the e-mail through User::sendPasswordResetNotification
        Password::sendResetLink(['email' => $data['email']]);

        return $generic;
    }

    public function form(Request $request, string $token)
    {
        return view('auth.reset-password', ['token' => $token, 'email' => (string) $request->query('email', '')]);
    }

    public function reset(Request $request)
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:8', 'max:255', 'confirmed'],
        ]);

        if (config('demo.enabled')) {
            throw ValidationException::withMessages(['email' => __('Password reset is turned off in presentation mode.')]);
        }

        $status = Password::reset($data, function (User $user, string $password) {
            $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
            $user->tokens()->delete(); // API tokens issued before the reset stop working: whoever had the old password loses access
            event(new PasswordReset($user));
        });

        if ($status !== Password::PASSWORD_RESET) {
            // invalid / expired / reused token and unknown address all look the same
            throw ValidationException::withMessages(['email' => __('This reset link is invalid or has expired. Request a new one.')]);
        }

        return redirect()->route('login')->with('success', __('Your password was changed. Sign in with the new one.'));
    }
}
