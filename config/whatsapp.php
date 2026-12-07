<?php

/*
| The Evolution API gateway and the WhatsApp sending switches. Always read these with config('whatsapp.*'), never env():
| once `php artisan config:cache` runs (the VPS installer does it) env() returns null outside the config files.
*/
return [
    'protocol' => env('WHATSAPP_PROTOCOL', 'http'),
    'url' => env('WHATSAPP_URL', 'localhost'),
    'port' => env('WHATSAPP_PORT', '8080'),
    'apikey' => env('WHATSAPP_APIKEY', ''),
    'contact_test' => env('WHATSAPP_CONTACT_TEST'),
    'autosend' => (bool) env('WHATSAPP_AUTOSEND', false),
    'debug_qr' => (bool) env('DEBUG_WHATSAPP_QR', false),
    'debug_webhook_status' => (bool) env('DEBUG_WEBHOOK_STATUS', false),
];
