<?php

return [
    // Web Push (VAPID): generate with `php artisan webpush:keys` and copy the lines into .env.
    // Only the private key is stored; the public key is derived from it.
    'vapid_private' => env('WEBPUSH_VAPID_PRIVATE'),   // base64 of the PEM private key
    'subject' => env('WEBPUSH_SUBJECT', 'mailto:' . env('MAIL_FROM_ADDRESS', 'admin@example.com')),
];
