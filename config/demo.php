<?php

/**
 * Presentation (demo) mode: the system runs with made-up data, nothing leaves the server and a banner says so.
 * Turn it on only on a demo installation: DEMO_MODE=true, then `php artisan demo:seed --fresh`.
 */
return [
    'enabled' => (bool) env('DEMO_MODE', false),
    // password of every demo login (shown on the login page while the mode is on)
    'password' => env('DEMO_PASSWORD', 'demo1234'),
    // re-create the demo data every hour so a presentation always starts clean (needs the scheduler)
    'auto_reset' => (bool) env('DEMO_AUTO_RESET', false),
];
