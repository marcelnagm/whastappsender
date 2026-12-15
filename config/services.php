<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],
    'whatsapp' => [
        'protocol' => env('WHATSAPP_PROTOCOL', 'http'),
        'url'      => env('WHATSAPP_URL', 'localhost'),
        'port'     => env('WHATSAPP_PORT', '8080'),
        'apikey'   => env('WHATSAPP_APIKEY'),
        // Fallback for the signup welcome message (the administrator chooses it in Admin > Signup welcome)
        'message_up' => env('WHATSAPP_MESSAGE_UP'),
    ],
    'groq' => [
        'key' => env('GROQ_API_KEY', null),
        
    ],
    'ai' => [
        'debug_webhook' => env('AI_DEBUG_WEBHOOK', false),
        'debug_flow' => env('AI_DEBUG_FLOW', false),
    ],

    // Calendar sync (OAuth apps you create in Google Cloud / Microsoft Entra; redirect URI: {APP_URL}/sales-ops/calendar/callback/{google|microsoft})
    'google_calendar' => ['client_id' => env('GOOGLE_CALENDAR_CLIENT_ID'), 'client_secret' => env('GOOGLE_CALENDAR_CLIENT_SECRET')],
    'microsoft_calendar' => ['client_id' => env('MICROSOFT_CALENDAR_CLIENT_ID'), 'client_secret' => env('MICROSOFT_CALENDAR_CLIENT_SECRET'), 'tenant' => env('MICROSOFT_CALENDAR_TENANT', 'common')],

];
