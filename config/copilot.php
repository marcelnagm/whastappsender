<?php

/*
|--------------------------------------------------------------------------
| Sales copilot: autonomous follow-up, predictive lead score and churn risk
|--------------------------------------------------------------------------
*/
return [
    // Blend the deal chance to close with the win rate of the account's own closed deals
    'history' => ['enabled' => (bool) env('COPILOT_HISTORY_ENABLED', true)],

    'followup' => [
        // Master switch for the scheduled run (each account also has to turn it on)
        'enabled' => (bool) env('COPILOT_FOLLOWUP_ENABLED', true),

        // Hard ceiling on drafts per run and per account, whatever the account settings say
        'max_per_run' => max(1, (int) env('COPILOT_FOLLOWUP_MAX_PER_RUN', 20)),
    ],

    // Contacts whose churn risk is recalculated per run
    'churn_batch' => max(1, (int) env('COPILOT_CHURN_BATCH', 500)),

    // Voice notes: largest audio file sent to the provider (MB)
    'transcription' => ['max_mb' => max(1, (int) env('COPILOT_TRANSCRIBE_MAX_MB', 20))],

    // Campaign return: attribution window (days after the campaign message) and what one message costs you
    'roi' => [
        'window_days' => max(1, (int) env('COPILOT_ROI_WINDOW_DAYS', 7)),
        'cost_per_message' => (float) env('COPILOT_ROI_COST_PER_MESSAGE', 0),
    ],

    // Pricing by result: rates used to ESTIMATE what the AI delivered (0 = not priced). Plan invoices are not changed by these.
    'outcomes' => [
        'per_resolved_cents' => (int) env('COPILOT_PRICE_PER_RESOLVED_CENTS', 0),
        'per_ai_message_cents' => (int) env('COPILOT_PRICE_PER_AI_MESSAGE_CENTS', 0),
        'won_value_pct' => (float) env('COPILOT_PRICE_WON_VALUE_PCT', 0),
        'currency' => env('COPILOT_PRICE_CURRENCY', 'BRL'),
    ],
];
