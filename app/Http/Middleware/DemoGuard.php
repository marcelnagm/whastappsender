<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/** Presentation mode only: keeps a visitor from wiping or locking the demo account (everything else is free to try; the data is re-created by demo:seed). */
class DemoGuard
{
    private const BLOCKED = ['contact/clean', 'user/password*', 'profile/password*', 'password/*'];

    public function handle(Request $request, Closure $next)
    {
        if (config('demo.enabled') && $request->is(...self::BLOCKED)) {
            $msg = __('Not available in demo mode.');

            return $request->expectsJson() ? response()->json(['success' => false, 'message' => $msg], 403) : back()->with('error', $msg);
        }

        return $next($request);
    }
}
