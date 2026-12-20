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

    // Chat translation: longest text sent to the AI in one translation
    'translation' => ['max_chars' => (int) env('COPILOT_TRANSLATE_MAX_CHARS', 2000)],

    // Best send time: how much history is read and how many customer messages are needed before the pattern is trusted
    'send_time' => [
        'days' => (int) env('COPILOT_SENDTIME_DAYS', 180),
        'min_contact_samples' => (int) env('COPILOT_SENDTIME_MIN_CONTACT', 3),
        'min_account_samples' => (int) env('COPILOT_SENDTIME_MIN_ACCOUNT', 20),
    ],

    // Conversation quality (AI scoring): conversations with fewer messages are not scored
    'qa' => ['min_messages' => (int) env('COPILOT_QA_MIN_MESSAGES', 4)],

    // Urgency alerts: minimum score (0-100) of a customer message to flag the conversation, and quiet time before the same chat is flagged again
    'urgency' => ['min_score' => (int) env('COPILOT_URGENCY_MIN_SCORE', 35), 'cooldown_hours' => (int) env('COPILOT_URGENCY_COOLDOWN_HOURS', 6)],

    // Ask the CRM: queries one question may run, and the largest data block sent to the AI to phrase the answer
    'ask' => ['max_queries' => 3, 'max_data_chars' => (int) env('COPILOT_ASK_MAX_DATA_CHARS', 6000)],

    // Payment proofs (images read by the AI) and call notes (audio or text summarised by the AI)
    'proof' => ['max_mb' => (int) env('COPILOT_PROOF_MAX_MB', 8)],
    'voice' => ['max_chars' => (int) env('COPILOT_VOICE_MAX_CHARS', 1000), 'summary_min_chars' => (int) env('COPILOT_VOICE_SUMMARY_MIN', 300)],
    'calls' => ['max_mb' => (int) env('COPILOT_CALL_MAX_MB', 25), 'max_chars' => (int) env('COPILOT_CALL_MAX_CHARS', 20000)],
];
