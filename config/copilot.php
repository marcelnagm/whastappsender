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
];
