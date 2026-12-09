<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;
use Laravel\Telescope\TelescopeApplicationServiceProvider;

class TelescopeServiceProvider extends TelescopeApplicationServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Telescope::night();

        $this->hideSensitiveRequestDetails();

        $isLocal = $this->app->environment('local');

        Telescope::filter(function (IncomingEntry $entry) use ($isLocal) {
            return $isLocal ||
                   $entry->isReportableException() ||
                   $entry->isFailedRequest() ||
                   $entry->isFailedJob() ||
                   $entry->isScheduledTask() ||
                   $entry->hasMonitoredTag();
        });
    }

    /**
     * Prevent sensitive request details from being logged by Telescope.
     */
    protected function hideSensitiveRequestDetails(): void
    {
        // always, also on a local / demo install that is reachable from the network
        Telescope::hideRequestParameters(['_token', 'password', 'password_confirmation', 'current_password', 'token', 'secret', 'api_key']);

        Telescope::hideRequestHeaders([
            'cookie',
            'x-csrf-token',
            'x-xsrf-token',
        ]);
    }

    /**
     * Register the Telescope gate.
     *
     * This gate determines who can access Telescope in non-local environments.
     */
    protected function gate(): void
    {
        Gate::define('viewTelescope', function (User $user) {
            return $user->role === 'admin';
        });
    }

    /**
     * Telescope's default lets everybody in when APP_ENV=local, and the installer's local mode and the demo run with
     * APP_ENV=local on a published port. Here the gate always applies: only an administrator signed in can open it.
     */
    protected function authorization(): void
    {
        $this->gate();

        Telescope::auth(function ($request) {
            return $request->user() && Gate::check('viewTelescope', [$request->user()]);
        });
    }
}
