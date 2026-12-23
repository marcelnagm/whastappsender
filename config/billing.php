<?php

/*
|--------------------------------------------------------------------------
| Billing: plans, limits and subscription dates
|--------------------------------------------------------------------------
| Master switch: while BILLING_ENABLED is false nobody is limited or blocked (current behaviour),
| so this can be deployed before the plans are announced. Prices are in cents.
|
| Limits: null = unlimited. Features: true/false.
| "plans" below only seed the `plans` table (php artisan billing:sync-plans [--force]).
*/
return [
    'enabled' => (bool) env('BILLING_ENABLED', false),

    // Base currency: plans are priced in it (prices below are in its cents)
    'currency' => env('BILLING_CURRENCY', 'BRL'),

    // Other currencies a customer may choose (Billing page). rate = units of that currency per 1 unit of the base currency,
    // applied when each invoice is issued. A currency is offered only while an enabled payment gateway supports it
    // (Stripe, PayPal). Pix is BRL only. Set a rate to 0 / remove the line to withdraw a currency.
    'currencies' => [
        'USD' => ['symbol' => 'US$', 'rate' => (float) env('BILLING_RATE_USD', 0.18)],
        'EUR' => ['symbol' => '€', 'rate' => (float) env('BILLING_RATE_EUR', 0.16)],
        // used by the regional gateways; offered only after a rate is set (0 = withdrawn)
        'INR' => ['symbol' => '₹', 'rate' => (float) env('BILLING_RATE_INR', 0)],
        'RUB' => ['symbol' => '₽', 'rate' => (float) env('BILLING_RATE_RUB', 0)],
        'TRY' => ['symbol' => '₺', 'rate' => (float) env('BILLING_RATE_TRY', 0)],
        'PLN' => ['symbol' => 'zł', 'rate' => (float) env('BILLING_RATE_PLN', 0)],
        'CZK' => ['symbol' => 'Kč', 'rate' => (float) env('BILLING_RATE_CZK', 0)],
        'HUF' => ['symbol' => 'Ft', 'rate' => (float) env('BILLING_RATE_HUF', 0)],
        'RON' => ['symbol' => 'lei', 'rate' => (float) env('BILLING_RATE_RON', 0)],
        'UAH' => ['symbol' => '₴', 'rate' => (float) env('BILLING_RATE_UAH', 0)],
        'JPY' => ['symbol' => '¥', 'rate' => (float) env('BILLING_RATE_JPY', 0)],
        'CNY' => ['symbol' => 'CN¥', 'rate' => (float) env('BILLING_RATE_CNY', 0)],
        'VND' => ['symbol' => '₫', 'rate' => (float) env('BILLING_RATE_VND', 0)],
        'IDR' => ['symbol' => 'Rp', 'rate' => (float) env('BILLING_RATE_IDR', 0)],
        'BDT' => ['symbol' => '৳', 'rate' => (float) env('BILLING_RATE_BDT', 0)],
        'PKR' => ['symbol' => 'Rs', 'rate' => (float) env('BILLING_RATE_PKR', 0)],
        'SAR' => ['symbol' => 'SAR', 'rate' => (float) env('BILLING_RATE_SAR', 0)],
        'AED' => ['symbol' => 'AED', 'rate' => (float) env('BILLING_RATE_AED', 0)],
        'KWD' => ['symbol' => 'KWD', 'rate' => (float) env('BILLING_RATE_KWD', 0)],
        'EGP' => ['symbol' => 'EGP', 'rate' => (float) env('BILLING_RATE_EGP', 0)],
    ],

    // Free trial given on the FIRST paid subscription of a user (0 = none)
    'trial_days' => (int) env('BILLING_TRIAL_DAYS', 7),

    // The renewal invoice is issued this many days before the period ends
    'invoice_days_before' => (int) env('BILLING_INVOICE_DAYS_BEFORE', 5),

    // After the period ends without payment: full access continues for this many days (status past_due)
    'grace_days' => (int) env('BILLING_GRACE_DAYS', 3),

    // ...then the account is blocked (read-only, status suspended) for this many days before falling back to Free
    'suspension_days' => (int) env('BILLING_SUSPENSION_DAYS', 30),

    // A paid plan chosen without trial must be paid within this many days or the request expires
    'pending_days' => (int) env('BILLING_PENDING_DAYS', 3),

    'yearly_months_charged' => 10, // yearly = 10 monthly payments (2 months free)

    'plans' => [
        'free' => [
            'name' => 'Free',
            'sort' => 0,
            'price_cents' => 0,
            'features' => [
                'chat' => false,
                'ai_auto_reply' => false,
                'welcome_campaign' => false,
                'warmup' => false,
                'api_access' => false,
                'mcp_access' => false,
                'priority_support' => false,
            ],
            'limits' => [
                'instances' => 1,
                'contacts' => 100,
                'messages_per_month' => 100,
                'ai_replies_per_month' => 0,
                'insights_per_month' => 0,
                'knowledge_sources' => 3,
                'team_members' => 0,
                'queue_priority' => 1,
            ],
        ],
        'starter' => [
            'name' => 'Starter',
            'sort' => 1,
            'price_cents' => 4900,
            'features' => [
                'chat' => true,
                'ai_auto_reply' => false,
                'welcome_campaign' => false,
                'warmup' => false,
                'api_access' => false,
                'mcp_access' => false,
                'priority_support' => false,
            ],
            'limits' => [
                'instances' => 2,
                'contacts' => 2000,
                'messages_per_month' => 2000,
                'ai_replies_per_month' => 0,
                'insights_per_month' => 2,
                'knowledge_sources' => 10,
                'team_members' => 2,
                'queue_priority' => 2,
            ],
        ],
        'pro' => [
            'name' => 'Pro',
            'sort' => 2,
            'price_cents' => 12900,
            'features' => [
                'chat' => true,
                'ai_auto_reply' => true,
                'welcome_campaign' => true,
                'warmup' => true,
                'api_access' => true,
                'mcp_access' => false,
                'priority_support' => false,
            ],
            'limits' => [
                'instances' => 5,
                'contacts' => 20000,
                'messages_per_month' => 10000,
                'ai_replies_per_month' => 1000,
                'insights_per_month' => 20,
                'knowledge_sources' => 100,
                'team_members' => 5,
                'queue_priority' => 4,
            ],
        ],
        'business' => [
            'name' => 'Business',
            'sort' => 3,
            'price_cents' => 29900,
            'features' => [
                'chat' => true,
                'ai_auto_reply' => true,
                'welcome_campaign' => true,
                'warmup' => true,
                'api_access' => true,
                'mcp_access' => true,
                'priority_support' => true,
            ],
            'limits' => [
                'instances' => 15,
                'contacts' => null,
                'messages_per_month' => 50000,
                'ai_replies_per_month' => 10000,
                'insights_per_month' => 200,
                'knowledge_sources' => null,
                'team_members' => 20,
                'queue_priority' => 8,
            ],
        ],
    ],
];
