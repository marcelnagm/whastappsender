<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to the "home" route for your application.
     *
     * This is used by Laravel authentication to redirect users after login.
     *
     * @var string
     */
    public const HOME = '/';

    /**
     * The controller namespace for the application.
     *
     * When present, controller route declarations will automatically be prefixed with this namespace.
     *
     * @var string|null
     */
     protected $namespace = 'App\\Http\\Controllers';

    /**
     * Define your route model bindings, pattern filters, etc.
     *
     * @return void
     */
    public function boot()
    {
        $this->configureRateLimiting();

        $this->routes(function () {
            Route::prefix('api')
                ->middleware('api')
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->group(base_path('routes/web.php'));
        });
    }

    /**
     * Configure the rate limiters for the application.
     *
     * @return void
     */
    protected function configureRateLimiting()
    {
        // public contact-form submissions: per IP address, so one bot cannot flood the CRM
        RateLimiter::for('webchat', function (Request $request) {
            return [Limit::perMinute(30)->by($request->ip()), Limit::perMinute(20)->by((string) $request->input('visitor', $request->ip()))];
        });
        RateLimiter::for('forms', function (Request $request) {
            return Limit::perMinute(max(1, (int) config('forms.throttle_per_minute', 10)))->by($request->ip());
        });

        // password guessing: per account+address and per address (a wrong password still counts, a right one too: it is a cheap, safe cap)
        RateLimiter::for('login', function (Request $request) {
            return [
                Limit::perMinute(max(1, (int) config('auth_limits.login_per_minute', 6)))->by('login|' . mb_strtolower((string) $request->input('username', $request->input('email', ''))) . '|' . $request->ip()),
                Limit::perMinute(max(1, (int) config('auth_limits.login_per_ip', 30)))->by('login-ip|' . $request->ip()),
            ];
        });
        // gateways retry from a few addresses; this only stops a flood from the open internet
        RateLimiter::for('payment-webhooks', function (Request $request) {
            return Limit::perMinute(max(1, (int) config('auth_limits.payment_webhooks_per_minute', 300)))->by('pay-wh|' . $request->ip());
        });
        RateLimiter::for('password-reset', function (Request $request) {
            return [
                Limit::perHour(max(1, (int) config('auth_limits.password_reset_per_hour', 5)))->by('pw-reset|' . mb_strtolower((string) $request->input('email', '')) . '|' . $request->ip()),
                Limit::perHour(max(1, (int) config('auth_limits.password_reset_per_ip', 20)))->by('pw-reset-ip|' . $request->ip()),
            ];
        });
        RateLimiter::for('register', function (Request $request) {
            return Limit::perHour(max(1, (int) config('auth_limits.register_per_hour', 10)))->by($request->ip());
        });

        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });
    }
}
