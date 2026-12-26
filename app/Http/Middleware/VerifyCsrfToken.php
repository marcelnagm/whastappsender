<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken as Middleware;

class VerifyCsrfToken extends Middleware
{
    /**
     * The URIs that should be excluded from CSRF verification.
     *
     * @var array<int, string>
     */
    protected $except = [
        't/*', // website tracker beacon from the account's own site
        'e/u/*', // one-click unsubscribe from mail clients
        'billing/return/*', // payment providers send the customer back with a POST
    ];
}
