<?php

return [
    /*
    | Shared secret of the Evolution webhook (/api/webhook/whatsapp). Evolution cannot sign its calls, so the secret travels with the URL:
    |   WEBHOOK_GLOBAL_URL=https://your-domain.com/api/webhook/whatsapp?secret=<this value>
    | It is also accepted in the header X-Webhook-Secret. Without it the endpoint refuses every call (503),
    | because anyone on the internet could otherwise forge customer messages, trigger paid AI replies and flip instance states.
    */
    'webhook_secret' => env('EVOLUTION_WEBHOOK_SECRET'),

    // Escape hatch for a private network where nothing but Evolution can reach the app. Not recommended.
    'allow_unsigned' => (bool) env('EVOLUTION_WEBHOOK_ALLOW_UNSIGNED', false),
];
