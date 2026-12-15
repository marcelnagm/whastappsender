<?php

namespace App\Services\Api;

class ToolRegistry
{
    /**
     * OpenAI-compatible function definitions for AI agent tool calling.
     */
    public static function definitions(bool $isAdmin = false): array
    {
        $tools = [
            // Dashboard & Profile
            self::tool('get_dashboard_overview', 'The dashboard in one call: what needs attention now (people asked for, late replies, channels offline), a plain-language briefing, health score 0-100 with its reasons, key numbers with trend, month revenue pace and goal, deals going cold, funnel, agenda and recent events. Sections are limited to what the role may see.'),
            self::tool('get_dashboard', 'Get dashboard stats: contacts count, delivery rate, error rate, connected instances.'),
            self::tool('get_my_permissions', 'What the signed-in person may do: team role, permission list and, optionally, whether one tool, API path (with method) or web route is allowed. Use it before attempting an action.', ['tool' => ['type' => 'string'], 'api_path' => ['type' => 'string'], 'method' => ['type' => 'string'], 'route' => ['type' => 'string']]),
            self::tool('get_profile', 'Get current user profile and AI agent settings.'),
            self::tool('update_profile', 'Update user profile and AI agent settings.', [
                'name' => ['type' => 'string', 'description' => 'Display name'],
                'email' => ['type' => 'string', 'description' => 'Email address'],
                'username' => ['type' => 'string', 'description' => 'Username'],
                'password' => ['type' => 'string', 'description' => 'New password'],
                'password_confirmation' => ['type' => 'string', 'description' => 'Password confirmation'],
                'ai_enabled' => ['type' => 'boolean', 'description' => 'Enable AI auto-reply'],
                'ai_mode' => ['type' => 'string', 'enum' => ['off', 'assist', 'auto'], 'description' => 'AI mode'],
                'ai_model' => ['type' => 'string', 'description' => 'LLM model name'],
                'ai_temperature' => ['type' => 'number', 'description' => 'LLM temperature 0-2'],
                'ai_max_tokens' => ['type' => 'integer', 'description' => 'Max tokens per reply'],
                'ai_system_prompt' => ['type' => 'string', 'description' => 'System prompt for AI agent'],
                'ai_business_hours_only' => ['type' => 'boolean', 'description' => 'Reply only during business hours'],
            ]),

            // Contacts
            self::tool('list_contacts', 'List contacts with optional search and pagination.', [
                'search' => ['type' => 'string', 'description' => 'Search by name, phone or email'],
                'page' => ['type' => 'integer', 'description' => 'Page number'],
                'per_page' => ['type' => 'integer', 'description' => 'Items per page (max 100)'],
                'tier' => ['type' => 'string', 'enum' => ['hot', 'warm', 'cold', 'frozen'], 'description' => 'Only contacts of this engagement tier'],
                'status' => ['type' => 'string', 'description' => 'Filter by status (ativo, inativo, no-whatsapp, telegram, instagram, facebook, tiktok)'],
                'sort' => ['type' => 'string', 'enum' => ['score'], 'description' => 'score = best engagement first'],
            ]),
            self::tool('get_contact', 'Get a contact by ID.', [
                'contact_id' => ['type' => 'integer', 'description' => 'Contact ID'],
            ], ['contact_id']),
            self::tool('create_contact', 'Create a new contact.', [
                'name' => ['type' => 'string', 'description' => 'Contact name'],
                'contact' => ['type' => 'string', 'description' => 'Phone number'],
                'email' => ['type' => 'string', 'description' => 'Email address'],
                'status' => ['type' => 'string', 'enum' => ['ativo', 'inativo', 'no-whatsapp']],
            ], ['name', 'contact']),
            self::tool('update_contact', 'Update an existing contact.', [
                'contact_id' => ['type' => 'integer', 'description' => 'Contact ID'],
                'name' => ['type' => 'string'],
                'contact' => ['type' => 'string'],
                'email' => ['type' => 'string'],
                'status' => ['type' => 'string', 'enum' => ['ativo', 'inativo', 'no-whatsapp']],
                'score' => ['type' => 'integer', 'description' => 'Set the score by hand (0-100); it stops being recalculated'],
                'score_locked' => ['type' => 'boolean', 'description' => 'false hands the score back to the automatic calculation'],
            ], ['contact_id']),
            self::tool('delete_contact', 'Delete a contact.', [
                'contact_id' => ['type' => 'integer', 'description' => 'Contact ID'],
            ], ['contact_id']),
            self::tool('bulk_delete_contacts', 'Delete multiple contacts.', [
                'ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Contact IDs'],
            ], ['ids']),
            self::tool('bulk_update_contact_status', 'Update status of multiple contacts.', [
                'ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
                'status' => ['type' => 'string', 'enum' => ['ativo', 'inativo', 'no-whatsapp']],
            ], ['ids', 'status']),
            self::tool('clear_contacts', 'Delete all contacts of the account (destructive: confirm must be true). Contacts with message history are kept and counted in `kept`.', ['confirm' => ['type' => 'boolean']], ['confirm']),
            self::tool('sync_contact_photo', 'Sync contact profile photo from WhatsApp.', [
                'contact_id' => ['type' => 'integer'],
            ], ['contact_id']),

            self::tool('get_contact_ranking', 'Contacts ranked by engagement score (0-100) with tier (hot/warm/cold/frozen) and what the score is made of.', [
                'tier' => ['type' => 'string', 'enum' => ['hot', 'warm', 'cold', 'frozen']],
                'limit' => ['type' => 'integer', 'description' => 'Max 100, default 20'],
            ]),
            self::tool('rescore_contact', 'Recalculate the automatic score of a contact now (manual scores are kept).', [
                'contact_id' => ['type' => 'integer'],
            ], ['contact_id']),
            self::tool('get_contact_channels', 'Show the Telegram/Instagram/Facebook/TikTok identities linked to a contact and all their conversations.', [
                'contact_id' => ['type' => 'integer'],
            ], ['contact_id']),
            self::tool('link_contacts', 'Link a Telegram/Instagram/Facebook/TikTok contact to a WhatsApp contact (same person).', [
                'contact_id' => ['type' => 'integer'],
                'linked_contact_id' => ['type' => 'integer'],
            ], ['contact_id', 'linked_contact_id']),
            self::tool('unlink_contact', 'Remove the link of a Telegram/Instagram/Facebook/TikTok contact.', [
                'contact_id' => ['type' => 'integer'],
            ], ['contact_id']),
            self::tool('check_unresponsive_contacts', 'Deactivate contacts whose WhatsApp messages were never delivered for X hours (default from config). Use dry_run to only list.', [
                'dry_run' => ['type' => 'boolean'],
                'hours' => ['type' => 'integer', 'description' => 'Override the configured period'],
            ]),

            // Channels
            self::tool('list_channels', 'List connected channel accounts (telegram, instagram, tiktok, whatsapp).', [
                'channel' => ['type' => 'string', 'enum' => ['whatsapp', 'telegram', 'instagram', 'facebook', 'tiktok', 'email']],
            ]),
            self::tool('connect_messenger_channel', 'Connect Viber, VK, WeChat, MAX or RCS (Infobip), SMS via Twilio (account_sid + token + from) or Telnyx (token + from). Viber/VK/MAX: token. WeChat: app_id + token (AppSecret). RCS: base_url + token (API key) + sender.', [
                'channel' => ['type' => 'string', 'enum' => ['viber', 'vk', 'wechat', 'max', 'rcs', 'sms_twilio', 'sms_telnyx']],
                'token' => ['type' => 'string'], 'app_id' => ['type' => 'string'], 'base_url' => ['type' => 'string'], 'sender' => ['type' => 'string'], 'account_sid' => ['type' => 'string'], 'from' => ['type' => 'string'],
            ], ['channel', 'token']),
            self::tool('connect_telegram_bot', 'Connect a Telegram bot with its BotFather token.', [
                'token' => ['type' => 'string'],
            ], ['token']),
            self::tool('connect_instagram_account', 'Connect an Instagram professional account with its access token.', [
                'token' => ['type' => 'string'],
            ], ['token']),
            self::tool('connect_facebook_page', 'Connect a Facebook Page (Messenger) with its Page access token.', [
                'token' => ['type' => 'string'],
            ], ['token']),
            self::tool('connect_email_account', 'Connect a mailbox: SMTP credentials send (and answer with the AI), IMAP (optional) receives into the chat.', [
                'email' => ['type' => 'string'], 'from_name' => ['type' => 'string'],
                'smtp_host' => ['type' => 'string'], 'smtp_port' => ['type' => 'integer'], 'smtp_encryption' => ['type' => 'string', 'enum' => ['ssl', 'tls', 'none']],
                'smtp_username' => ['type' => 'string'], 'smtp_password' => ['type' => 'string'],
                'imap_host' => ['type' => 'string'], 'imap_port' => ['type' => 'integer'], 'imap_encryption' => ['type' => 'string', 'enum' => ['ssl', 'tls', 'none']],
                'imap_username' => ['type' => 'string'], 'imap_password' => ['type' => 'string'],
            ], ['email', 'smtp_host', 'smtp_port', 'smtp_encryption', 'smtp_username', 'smtp_password']),
            self::tool('get_tiktok_connect_url', 'URL the person must open in a browser to authorise a TikTok account.'),
            self::tool('renew_channel_connection', 'Renew tokens / webhook of a Telegram, Instagram, Facebook, TikTok or e-mail account.', [
                'instance_id' => ['type' => 'integer'],
            ], ['instance_id']),
            self::tool('remove_channel_account', 'Disconnect and remove a Telegram, Instagram, Facebook, TikTok or e-mail account.', [
                'instance_id' => ['type' => 'integer'],
            ], ['instance_id']),
            self::tool('get_copilot_settings', 'Guard-rails of the autonomous follow-up agent (limits, quiet hours, discount ceiling, forbidden words, approval).'),
            self::tool('update_copilot_settings', 'Change the follow-up agent guard-rails. require_approval=false lets it send without a person approving.', [
                'followup_enabled' => ['type' => 'boolean'], 'require_approval' => ['type' => 'boolean'],
                'max_per_day' => ['type' => 'integer'], 'max_per_contact' => ['type' => 'integer', 'description' => 'Follow-ups in a row without an answer (1-5)'],
                'min_silence_hours' => ['type' => 'integer'], 'quiet_start' => ['type' => 'integer', 'description' => 'Hour 0-23'], 'quiet_end' => ['type' => 'integer', 'description' => 'Hour 0-23'],
                'max_discount_pct' => ['type' => 'integer', 'description' => '0 = never mention discounts'], 'min_chance' => ['type' => 'integer'],
                'forbidden_words' => ['type' => 'string'], 'instructions' => ['type' => 'string'],
            ]),
            self::tool('list_copilot_drafts', 'Follow-up messages written by the AI agent. status: pending (waiting for approval, default), sent, rejected, blocked, expired.', [
                'status' => ['type' => 'string', 'enum' => ['pending', 'sent', 'rejected', 'blocked', 'expired']], 'limit' => ['type' => 'integer'],
            ]),
            self::tool('approve_copilot_draft', 'Approve and send a pending follow-up draft (optionally with an edited body). Guard-rails are checked again.', [
                'action_id' => ['type' => 'integer'], 'body' => ['type' => 'string'],
            ], ['action_id']),
            self::tool('reject_copilot_draft', 'Discard a pending follow-up draft.', ['action_id' => ['type' => 'integer']], ['action_id']),
            self::tool('run_copilot_followup', 'Run the follow-up agent now for this account (needs it turned on; every guard-rail applies).'),
            self::tool('get_lead_scores', 'Open deals ranked by chance to close (rules + the account\'s own win-rate history) with the reasons and next step.', ['limit' => ['type' => 'integer']]),
            self::tool('get_churn_risk', 'Customers at risk of leaving (risk 0-100 with reasons), highest first.', ['min_risk' => ['type' => 'integer'], 'limit' => ['type' => 'integer']]),
            self::tool('refresh_churn_risk', 'Recalculate the churn risk of one contact now.', ['contact_id' => ['type' => 'integer']], ['contact_id']),
            self::tool('summarize_conversation', 'Summary, sentiment, objections, next best action and a suggested reply for a conversation. refresh=true asks the AI agent for a new one (spends AI).', [
                'chat_id' => ['type' => 'integer'], 'refresh' => ['type' => 'boolean'],
            ], ['chat_id']),
            self::tool('get_payment_settings', 'Payment instructions (Pix copy-and-paste, payment link) and payment-reminder settings for the account\'s own customers.'),
            self::tool('update_payment_settings', 'Set the payment instructions sent to customers and the reminder schedule (dunning_days: days from the renewal date, e.g. "-2,0,3,7").', [
                'payment_instructions' => ['type' => 'string'], 'dunning_enabled' => ['type' => 'boolean'], 'dunning_days' => ['type' => 'string'],
            ]),
            self::tool('list_payment_reminders', 'Subscriptions renewing or overdue with the reminder that would be sent.'),
            self::tool('run_payment_reminders', 'Send the due payment reminders now through each customer chat (opt-out, reply window and quiet hours respected).'),
            self::tool('mark_renewal_paid', 'Confirm a subscription payment: the renewal date moves forward and the reminders for the cycle stop.', ['deal_id' => ['type' => 'integer']], ['deal_id']),
            self::tool('send_catalog', 'Send the product catalog to a conversation as a message.', ['chat_id' => ['type' => 'integer']], ['chat_id']),
            self::tool('create_chat_cart', 'Turn a cart into the items of the conversation deal and a proposal, and send the order, the proposal link and the payment instructions in the chat.', [
                'chat_id' => ['type' => 'integer'], 'send' => ['type' => 'boolean'],
                'items' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['product_id' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'unit_price' => ['type' => 'number'], 'quantity' => ['type' => 'number'], 'discount_pct' => ['type' => 'number']]]],
            ], ['chat_id', 'items']),
            self::tool('confirm_order_payment', 'A person confirms the payment of an order: the open deal is closed as won.', ['deal_id' => ['type' => 'integer']], ['deal_id']),
            self::tool('get_identity_suggestions', 'Telegram/Instagram/Facebook/TikTok/e-mail contacts that are probably the same person as a WhatsApp contact (confidence high/medium, with reasons).', ['limit' => ['type' => 'integer']]),
            self::tool('link_identities', 'Link a channel contact to a WhatsApp contact so they share one timeline, score and deals.', ['channel_contact_id' => ['type' => 'integer'], 'whatsapp_contact_id' => ['type' => 'integer']], ['channel_contact_id', 'whatsapp_contact_id']),
            self::tool('auto_link_identities', 'Link every high-confidence suggestion (same e-mail or phone, one candidate).'),
            self::tool('get_privacy_settings', 'Data retention and AI privacy settings.'),
            self::tool('update_privacy_settings', 'Set retention of message texts (months), anonymisation of inactive contacts (months) and masking of personal data sent to AI providers.', [
                'message_retention_months' => ['type' => 'integer'], 'inactive_contact_months' => ['type' => 'integer'], 'mask_pii_for_ai' => ['type' => 'boolean'],
            ]),
            self::tool('get_ai_disclosure_log', 'What was sent to AI providers in the last days: calls, characters and masked identifiers per provider (never the content).', ['days' => ['type' => 'integer']]),
            self::tool('run_data_retention', 'Apply the retention policy. dry_run defaults to TRUE (only counts); pass dry_run=false to really wipe.', ['dry_run' => ['type' => 'boolean']]),
            self::tool('get_campaign_roi', 'Return of every campaign: delivered, replied, deals won and revenue in the attribution window, cost and ROI.', [
                'days' => ['type' => 'integer'], 'window_days' => ['type' => 'integer'], 'cost_per_message' => ['type' => 'number'],
            ]),
            self::tool('get_coaching', 'Sales coaching numbers (reply time, win rate, lost without follow-up, tips) for one person (agent_id) or the whole team.', ['agent_id' => ['type' => 'integer'], 'days' => ['type' => 'integer']]),
            self::tool('coach_agent', 'Ask the AI agent for a written coaching note for one person from won/lost conversations (spends AI).', ['agent_id' => ['type' => 'integer'], 'days' => ['type' => 'integer']], ['agent_id']),
            self::tool('list_industry_packs', 'Industry packs available (real estate, clinic, law firm, e-commerce).'),
            self::tool('apply_industry_pack', 'Add an industry pack (pipeline, fields, lost reasons, quick replies, inactive sequence). Only adds what is missing.', ['key' => ['type' => 'string', 'enum' => ['realestate', 'clinic', 'law', 'ecommerce']]], ['key']),
            self::tool('get_outcome_usage', 'Results delivered by the AI in a month (conversations resolved by AI, AI messages, won deals) and the estimate by the configured result rates. month=YYYY-MM.', ['month' => ['type' => 'string']]),
            self::tool('transcribe_audio', 'Transcribe a voice note (audio message) of a conversation; the text becomes the message body. Needs an AI agent on Groq or OpenAI.', [
                'chat_id' => ['type' => 'integer'], 'message_id' => ['type' => 'integer'], 'force' => ['type' => 'boolean'],
            ], ['chat_id', 'message_id']),
            self::tool('create_tracked_link', 'Create a tracked short link (counts clicks) for an http(s) address, optionally tied to a campaign or contact.', [
                'url' => ['type' => 'string'], 'label' => ['type' => 'string'], 'campaign_id' => ['type' => 'integer'], 'contact_id' => ['type' => 'integer'],
            ], ['url']),
            self::tool('get_link_stats', 'Clicks and distinct visitors of tracked links, optionally for one campaign or contact, plus totals per campaign.', ['campaign_id' => ['type' => 'integer'], 'contact_id' => ['type' => 'integer'], 'limit' => ['type' => 'integer']]),
            self::tool('translate_message', 'Translate a conversation message into the language the team reads (or `to`, e.g. pt-BR); cached per language. Needs an AI agent.', [
                'chat_id' => ['type' => 'integer'], 'message_id' => ['type' => 'integer'], 'to' => ['type' => 'string'], 'force' => ['type' => 'boolean'],
            ], ['chat_id', 'message_id']),
            self::tool('translate_text', 'Translate a draft text into the language of the customer. Nothing is stored or sent.', ['text' => ['type' => 'string'], 'to' => ['type' => 'string']], ['text', 'to']),
            self::tool('get_best_send_time', 'Hours of the day when a contact (or, without contact_id, the whole account) usually writes to us, with the sample size.', ['contact_id' => ['type' => 'integer']]),
            self::tool('score_conversation', 'Score the service quality of a conversation (courtesy, clarity, resolution 1-5) with the AI agent; cached until a newer message arrives.', [
                'chat_id' => ['type' => 'integer'], 'refresh' => ['type' => 'boolean'],
            ], ['chat_id']),
            self::tool('get_quality_report', 'Average conversation quality per attendant and the worst scored conversations of the last days. Never spends AI.', ['days' => ['type' => 'integer']]),
            self::tool('get_customer_briefing', 'Briefing of a customer before answering: contact, deals, purchases, tasks, sentiment, churn risk, satisfaction, urgency, last messages and the highlights to read first. Give chat_id or contact_id. No AI cost.', [
                'chat_id' => ['type' => 'integer'], 'contact_id' => ['type' => 'integer'],
            ]),
            self::tool('list_urgent_conversations', 'Conversations flagged as urgent (angry, legal threat, cancel/refund, shouting) that still wait for a person; all=true includes handled ones.', [
                'days' => ['type' => 'integer'], 'all' => ['type' => 'boolean'], 'limit' => ['type' => 'integer'],
            ]),
            self::tool('analyze_sentiment', 'Read how the customer of a conversation feels (-2 very negative .. +2 very positive) and whether it is getting better or worse. Needs an AI agent.', ['chat_id' => ['type' => 'integer'], 'refresh' => ['type' => 'boolean']], ['chat_id']),
            self::tool('get_next_offer', 'Products to offer a customer next: what customers who bought the same were also sold (with the number of deals behind it), or best sellers for a new customer. Send contact_id or chat_id.', ['contact_id' => ['type' => 'integer'], 'chat_id' => ['type' => 'integer'], 'limit' => ['type' => 'integer']]),
            self::tool('suggest_reply', 'Draft (never sent) the next reply of a conversation from the last messages and the matching knowledge-base articles; returns sources and a guard-rail warning if any. Needs an AI agent.', ['chat_id' => ['type' => 'integer']], ['chat_id']),
            self::tool('suggest_assignee', 'Ranking of the team members for a conversation (familiarity, current load, quality) with the reasons. Changes nothing.', ['chat_id' => ['type' => 'integer']], ['chat_id']),
            self::tool('assign_chat_smart', 'Assign a conversation to the best-ranked member (or to member_id).', ['chat_id' => ['type' => 'integer'], 'member_id' => ['type' => 'integer']], ['chat_id']),
            self::tool('list_inactive_customers', 'Past customers (won deals) who went quiet for N days and may be contacted (no opt-out, channel open, not approached in 30 days), biggest first. Spends no AI.', ['days' => ['type' => 'integer'], 'limit' => ['type' => 'integer']]),
            self::tool('draft_cold_lead_replies', 'For leads nobody answered (see list_cold_leads): the AI drafts the reply to the customer\'s last message, using the conversation and the knowledge base. Drafts wait as pending; a person approves them with approve_copilot_draft. chat_id = one conversation, else the longest-waiting `limit` (max 10, default 5). Needs an AI agent.', ['chat_id' => ['type' => 'integer'], 'limit' => ['type' => 'integer']]),
            self::tool('draft_reengagement', 'Write pending drafts (max 10) to bring quiet customers back; a person approves them with approve_copilot_draft. Needs an AI agent.', ['days' => ['type' => 'integer'], 'limit' => ['type' => 'integer'], 'chat_id' => ['type' => 'integer']]),
            self::tool('get_objection_report', 'Objections customers raised (price, timing, needs to think, someone else decides, trust, no interest, no budget), with the deals won/lost of those customers. Needs "Track objections" on.', ['days' => ['type' => 'integer']]),
            self::tool('suggest_objection_reply', 'Draft (never sent) a reply to the latest objection of a conversation. Needs an AI agent.', ['chat_id' => ['type' => 'integer']], ['chat_id']),
            self::tool('get_deal_close_forecast', 'When open deals are likely to close: estimated date (expected date typed on the deal, or the account history), chance, days open. deal_id for one deal.', ['deal_id' => ['type' => 'integer'], 'limit' => ['type' => 'integer']]),
            self::tool('get_sentiment_report', 'Customers whose mood is negative, getting worse or improving, from the readings already made (spends no AI).', ['days' => ['type' => 'integer']]),
            self::tool('get_competitor_report', 'Competitors customers named in conversations (the names listed in the copilot settings): mentions, customers and the deals won/lost of those customers.', ['days' => ['type' => 'integer']]),
            self::tool('get_digest', 'The latest business summaries (daily/weekly) kept by the account.', ['limit' => ['type' => 'integer']]),
            self::tool('generate_digest', 'Make a business summary now (new contacts, won/lost, open pipeline, conversations waiting, overdue tasks, urgent and unhappy customers, the month against the goal). Also notifies the owner unless notify=false.', [
                'period' => ['type' => 'string', 'enum' => ['daily', 'weekly']], 'notify' => ['type' => 'boolean'],
            ]),
            self::tool('get_pipeline_velocity', 'Sales cycle (days from creation to close, won and lost) and average days a deal stays in each stage; slowest stage. days=7..365 (default 90).', ['days' => ['type' => 'integer']]),
            self::tool('get_stage_funnel', 'Deals that reached each pipeline stage and the % of the previous stage; win rate. Optional pipeline_id, days.', ['pipeline_id' => ['type' => 'integer'], 'days' => ['type' => 'integer']]),
            self::tool('get_customer_ltv', 'Lifetime value per customer from won deals: top customers, average LTV and repeat-purchase rate. limit up to 50.', ['limit' => ['type' => 'integer']]),
            self::tool('get_lead_sources', 'Deals, win rate and value won per deal source (WhatsApp, site, referral...). days=7..365.', ['days' => ['type' => 'integer']]),
            self::tool('get_peak_hours', 'When customers write: inbound messages by hour and weekday, busiest hour/weekday and top slots. days=7..365.', ['days' => ['type' => 'integer']]),
            self::tool('get_response_leaderboard', 'Average and median minutes to answer a customer, per team member, fastest first; plus turns still unanswered. days=7..365.', ['days' => ['type' => 'integer']]),
            self::tool('get_agent_workload', 'Open conversations, unread messages and open deals (with value) per team member now, plus what is unassigned.'),
            self::tool('list_proposal_followups', 'Proposals sent and unanswered after after_days (default 3): never opened or opened without a decision, oldest first, with the value at stake.', ['after_days' => ['type' => 'integer'], 'limit' => ['type' => 'integer']]),
            self::tool('get_cohort_retention', 'Customers grouped by the month of their first purchase and the % that bought again in each later month. months=2..12.', ['months' => ['type' => 'integer']]),
            self::tool('get_campaign_performance', 'Per campaign: messages, delivered, read, answered and failed, with delivery and answer rates, best campaign first. days=7..365, limit up to 100.', ['days' => ['type' => 'integer'], 'limit' => ['type' => 'integer']]),
            self::tool('get_send_health', 'Weekly sending health: messages, failures, contacts without WhatsApp, held back for opt-out, people who asked to stop, failure rate, trend (worsening/improving/stable) and risk (low/medium/high). days=7..365 (default 28).', ['days' => ['type' => 'integer']]),
            self::tool('get_message_effectiveness', 'Which messages get an answer: each campaign message text and each quick reply with how many went out and how many were answered (campaign: any later reply; quick reply: within 24 h), best first. days=7..365, limit up to 100.', ['days' => ['type' => 'integer'], 'limit' => ['type' => 'integer']]),
            self::tool('get_top_products', 'What sells: products on won deals by revenue, with quantity, deals, share, average ticket, main lead source and the change against the previous period. days=7..365, limit up to 100.', ['days' => ['type' => 'integer'], 'limit' => ['type' => 'integer']]),
            self::tool('get_stage_bottlenecks', 'Where open deals get stuck: per stage the typical stay (median) and the open deals that stayed 1.5x longer, with their value; names the bottleneck stage. days=7..365 (default 180).', ['days' => ['type' => 'integer']]),
            self::tool('get_source_roi', 'Return by lead source: deals, won value and, for sources with a cost entered (set_source_cost), cost, cost per won deal and ROI %. days=7..365.', ['days' => ['type' => 'integer']]),
            self::tool('list_source_costs', 'The costs entered per lead source and month (used by get_source_roi).'),
            self::tool('get_conversation_topics', 'What customers talk about: words in the most conversations (once per chat) with the change against the previous period (new/rising/steady/falling). days=7..365 (default 30), limit up to 100.', ['days' => ['type' => 'integer'], 'limit' => ['type' => 'integer']]),
            self::tool('get_stage_forecast', 'Expected revenue of the open pipeline per stage from the account history: open value x share of deals that went through the stage and were won. days=7..365 (default 180).', ['days' => ['type' => 'integer']]),
            self::tool('get_repurchase_report', 'Do customers come back: repeat rate, usual days between purchases and the customers who are late to buy again, biggest first. days=7..365 (default 365), limit up to 100.', ['days' => ['type' => 'integer'], 'limit' => ['type' => 'integer']]),
            self::tool('get_service_quality', 'Service quality: conversations answered, median and slowest-10% wait for the first reply, by hour of day and by person, messages per conversation. days=7..365 (default 30).', ['days' => ['type' => 'integer']]),
            self::tool('set_source_cost', 'Enter what was spent on a lead source in a month (amount 0 removes it). source = the origin name used on deals, month = YYYY-MM.', ['source' => ['type' => 'string'], 'month' => ['type' => 'string'], 'amount' => ['type' => 'number']], ['source', 'month', 'amount']),
            self::tool('compare_report', 'One report for two windows of the same length: the current one and the one right before it (with=previous) or the same dates a year earlier (with=year). Gives both, the change of the big number and of each numeric column per row. Only for: campaigns, messages, products, lost, sellers, ai, topics, quality.', ['report' => ['type' => 'string', 'enum' => \App\Services\Analytics\ReportCatalog::COMPARABLE], 'with' => ['type' => 'string', 'enum' => \App\Services\Analytics\ReportCatalog::COMPARE_WITH], 'days' => ['type' => 'integer']], ['report']),
            self::tool('export_report', 'A report as a file: format csv (returned as text) or pdf (base64), days=7..365, optional compare=previous|year for the comparable reports. Same numbers as the report card.', ['report' => ['type' => 'string'], 'format' => ['type' => 'string', 'enum' => ['csv', 'pdf']], 'days' => ['type' => 'integer'], 'compare' => ['type' => 'string', 'enum' => ['previous', 'year']]], ['report']),
            self::tool('list_assignment_rules', 'Rules that give new conversations to people automatically (round-robin or least-loaded), by channel, number prefix or source.'),
            self::tool('create_assignment_rule', 'Create a lead assignment rule. agents = user ids of the team; strategy round_robin|least_loaded; optional match_channel, match_prefix (country+area code), match_source; fallback_hours moves unanswered conversations to the next person.', [
                'name' => ['type' => 'string'], 'agents' => ['type' => 'array', 'items' => ['type' => 'integer']], 'strategy' => ['type' => 'string', 'enum' => ['round_robin', 'least_loaded']],
                'match_channel' => ['type' => 'string'], 'match_prefix' => ['type' => 'string'], 'match_source' => ['type' => 'string'], 'priority' => ['type' => 'integer'],
                'fallback_hours' => ['type' => 'integer'], 'active' => ['type' => 'boolean'],
            ], ['name', 'agents']),
            self::tool('update_assignment_rule', 'Change a lead assignment rule.', ['rule_id' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'agents' => ['type' => 'array', 'items' => ['type' => 'integer']], 'strategy' => ['type' => 'string'], 'match_channel' => ['type' => 'string'], 'match_prefix' => ['type' => 'string'], 'match_source' => ['type' => 'string'], 'priority' => ['type' => 'integer'], 'fallback_hours' => ['type' => 'integer'], 'active' => ['type' => 'boolean']], ['rule_id']),
            self::tool('delete_assignment_rule', 'Delete a lead assignment rule.', ['rule_id' => ['type' => 'integer']], ['rule_id']),
            self::tool('run_lead_reassignment', 'Move conversations nobody answered within the rule fallback time to the next person, now.'),
            self::tool('list_price_lists', 'Price lists with their per-product prices and volume tiers.'),
            self::tool('create_price_list', 'Create a price list (discount_pct applies to products without a price row; is_default makes it the default for customers without a list).', ['name' => ['type' => 'string'], 'discount_pct' => ['type' => 'number'], 'is_default' => ['type' => 'boolean']], ['name']),
            self::tool('set_price_list_item', 'Set the price of a product in a list; min_qty makes it a volume tier (default 1).', ['list_id' => ['type' => 'integer'], 'product_id' => ['type' => 'integer'], 'price' => ['type' => 'number'], 'min_qty' => ['type' => 'number']], ['list_id', 'product_id', 'price']),
            self::tool('delete_price_list', 'Delete a price list (customers on it go back to the default).', ['list_id' => ['type' => 'integer']], ['list_id']),
            self::tool('assign_price_list', 'Put a customer on a price list (price_list_id null removes it).', ['contact_id' => ['type' => 'integer'], 'price_list_id' => ['type' => 'integer']], ['contact_id']),
            self::tool('get_price', 'Price of a product for a customer and quantity (price list, volume tier or catalog).', ['product_id' => ['type' => 'integer'], 'contact_id' => ['type' => 'integer'], 'quantity' => ['type' => 'number']], ['product_id']),
            self::tool('get_discount_policy', 'Maximum discount (percent) a seller can give without approval.'),
            self::tool('set_discount_policy', 'Set the maximum discount in percent that proposals can carry without approval.', ['max_pct' => ['type' => 'number']], ['max_pct']),
            self::tool('list_discount_approvals', 'Discount approval requests (status pending|approved|rejected).', ['status' => ['type' => 'string']]),
            self::tool('request_discount_approval', 'Ask for approval of a discount on a deal (default: the highest discount of its items).', ['deal_id' => ['type' => 'integer'], 'discount_pct' => ['type' => 'number'], 'reason' => ['type' => 'string']], ['deal_id']),
            self::tool('decide_discount_approval', 'Approve or reject a discount request.', ['approval_id' => ['type' => 'integer'], 'approve' => ['type' => 'boolean'], 'note' => ['type' => 'string']], ['approval_id', 'approve']),
            self::tool('list_tickets', 'Support tickets. Filters: status open|pending|solved|closed, priority, assigned_to, contact_id, overdue.', ['status' => ['type' => 'string'], 'priority' => ['type' => 'string'], 'assigned_to' => ['type' => 'integer'], 'contact_id' => ['type' => 'integer'], 'overdue' => ['type' => 'boolean']]),
            self::tool('create_ticket', 'Open a support ticket (priority low|normal|high|urgent sets the due time).', ['subject' => ['type' => 'string'], 'description' => ['type' => 'string'], 'category' => ['type' => 'string'], 'priority' => ['type' => 'string'], 'contact_id' => ['type' => 'integer'], 'chat_id' => ['type' => 'integer'], 'deal_id' => ['type' => 'integer'], 'assigned_to' => ['type' => 'integer']], ['subject']),
            self::tool('get_ticket', 'A ticket with its comments.', ['ticket_id' => ['type' => 'integer']], ['ticket_id']),
            self::tool('update_ticket', 'Change a ticket: status, priority, assignee, subject...', ['ticket_id' => ['type' => 'integer'], 'status' => ['type' => 'string'], 'priority' => ['type' => 'string'], 'assigned_to' => ['type' => 'integer'], 'subject' => ['type' => 'string'], 'category' => ['type' => 'string']], ['ticket_id']),
            self::tool('add_ticket_comment', 'Comment on a ticket (internal = visible to the team only).', ['ticket_id' => ['type' => 'integer'], 'body' => ['type' => 'string'], 'internal' => ['type' => 'boolean']], ['ticket_id', 'body']),
            self::tool('get_ticket_stats', 'Open, overdue, solved, first response and resolution time of tickets.', ['days' => ['type' => 'integer']]),
            self::tool('get_account_tree', 'A company with its subsidiaries, people (with buying roles) and rolled-up open/won value.', ['company_id' => ['type' => 'integer']], ['company_id']),
            self::tool('set_company_parent', 'Make a company a subsidiary of another (parent_id null removes it).', ['company_id' => ['type' => 'integer'], 'parent_id' => ['type' => 'integer']], ['company_id']),
            self::tool('set_buying_role', 'Set the role of a person in the purchase: decision_maker, influencer, champion, user, blocker, finance (null clears).', ['contact_id' => ['type' => 'integer'], 'role' => ['type' => 'string']], ['contact_id']),
            self::tool('list_contracts', 'Contracts (status draft|sent|signed|declined|expired|cancelled) with their signing link.', ['status' => ['type' => 'string']]),
            self::tool('create_contract', 'Create a contract from a deal (term_months, auto_renew, adjustment_pct at each renewal, notice_days, optional body with {{customer}} style text).', ['deal_id' => ['type' => 'integer'], 'title' => ['type' => 'string'], 'body' => ['type' => 'string'], 'total' => ['type' => 'number'], 'starts_on' => ['type' => 'string'], 'term_months' => ['type' => 'integer'], 'auto_renew' => ['type' => 'boolean'], 'adjustment_pct' => ['type' => 'number'], 'notice_days' => ['type' => 'integer']], ['deal_id']),
            self::tool('get_contract', 'A contract, its signing link and whether the signed text is intact.', ['contract_id' => ['type' => 'integer']], ['contract_id']),
            self::tool('send_contract', 'Open a contract for online signature; share sign_url with the customer.', ['contract_id' => ['type' => 'integer']], ['contract_id']),
            self::tool('cancel_contract', 'Cancel a contract.', ['contract_id' => ['type' => 'integer']], ['contract_id']),
            self::tool('list_custom_objects', 'Custom objects (own entities such as property or vehicle) and their fields.'),
            self::tool('define_custom_object', 'Create or change a custom object. fields: [{key,label,type text|number|date|select|boolean,required,options}].', ['key' => ['type' => 'string'], 'name' => ['type' => 'string'], 'fields' => ['type' => 'array', 'items' => ['type' => 'object']]], ['key', 'name', 'fields']),
            self::tool('delete_custom_object', 'Delete a custom object and its records.', ['key' => ['type' => 'string']], ['key']),
            self::tool('list_custom_records', 'Records of a custom object (optionally of one contact).', ['key' => ['type' => 'string'], 'contact_id' => ['type' => 'integer']], ['key']),
            self::tool('create_custom_record', 'Add a record to a custom object; data holds the field values.', ['key' => ['type' => 'string'], 'title' => ['type' => 'string'], 'data' => ['type' => 'object'], 'contact_id' => ['type' => 'integer'], 'company_id' => ['type' => 'integer']], ['key', 'data']),
            self::tool('update_custom_record', 'Change a custom record (data is merged).', ['record_id' => ['type' => 'integer'], 'title' => ['type' => 'string'], 'data' => ['type' => 'object'], 'contact_id' => ['type' => 'integer']], ['record_id']),
            self::tool('delete_custom_record', 'Delete a custom record.', ['record_id' => ['type' => 'integer']], ['record_id']),
            self::tool('list_field_permissions', 'Fields hidden from team roles.'),
            self::tool('set_field_permission', 'Hide a custom-object field from team roles (hidden_for [] shows it again). entity is custom:<key>.', ['entity' => ['type' => 'string'], 'field' => ['type' => 'string'], 'hidden_for' => ['type' => 'array', 'items' => ['type' => 'string']]], ['entity', 'field', 'hidden_for']),
            self::tool('get_calendar_feed', 'Private iCalendar link (tasks, bookings, expected closes) to subscribe in Google Calendar, Outlook or Apple Calendar; rotate=true invalidates the old link.', ['rotate' => ['type' => 'boolean']]),
            self::tool('get_erp_connection', 'SAP Business One connection status and last sync result.'),
            self::tool('connect_erp', 'Connect SAP Business One (Service Layer): base_url, company_db, username, password.', ['base_url' => ['type' => 'string'], 'company_db' => ['type' => 'string'], 'username' => ['type' => 'string'], 'password' => ['type' => 'string'], 'push_orders' => ['type' => 'boolean']], ['base_url', 'company_db', 'username', 'password']),
            self::tool('disconnect_erp', 'Remove the ERP connection.'),
            self::tool('sync_erp', 'Sync now: items to products, customers to contacts, won deals to sales orders.'),
            self::tool('push_deal_to_erp', 'Create the SAP sales order for one deal.', ['deal_id' => ['type' => 'integer']], ['deal_id']),
            self::tool('list_partners', 'Partners (resellers) with their API key and commission.'),
            self::tool('create_partner', 'Create a partner; give its api_key to the partner for deal registration.', ['name' => ['type' => 'string'], 'email' => ['type' => 'string'], 'commission_pct' => ['type' => 'number']], ['name']),
            self::tool('update_partner', 'Change a partner (commission_pct, active...).', ['partner_id' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'email' => ['type' => 'string'], 'commission_pct' => ['type' => 'number'], 'active' => ['type' => 'boolean']], ['partner_id']),
            self::tool('list_partner_registrations', 'Opportunities registered by partners (status pending|approved|rejected|conflict).', ['status' => ['type' => 'string']]),
            self::tool('approve_partner_registration', 'Approve a registration: creates the contact and the deal for the partner and protects the lead for 90 days.', ['registration_id' => ['type' => 'integer']], ['registration_id']),
            self::tool('reject_partner_registration', 'Reject a partner registration.', ['registration_id' => ['type' => 'integer']], ['registration_id']),
            self::tool('list_commissions', 'Commission lines of won deals (partners and sellers) with totals pending and paid.', ['status' => ['type' => 'string']]),
            self::tool('pay_commission', 'Mark a commission as paid.', ['commission_id' => ['type' => 'integer']], ['commission_id']),
            self::tool('get_commission_settings', 'Commission percentage of sellers on won deals.'),
            self::tool('set_commission_settings', 'Set the seller commission percentage.', ['seller_pct' => ['type' => 'number']], ['seller_pct']),
            self::tool('list_report_schedules', 'The reports that are e-mailed on a rhythm (daily, every Monday, or the 1st of the month, from 07:00), with the last send and the last error.'),
            self::tool('create_report_schedule', 'E-mail a report on a rhythm. frequency daily|weekly|monthly, format csv|pdf (default pdf), days 7..365 (default 30), compare previous|year (comparable reports only), recipients up to 10 e-mail addresses. Up to 20 schedules per account.', ['report' => ['type' => 'string'], 'frequency' => ['type' => 'string', 'enum' => ['daily', 'weekly', 'monthly']], 'format' => ['type' => 'string', 'enum' => ['csv', 'pdf']], 'days' => ['type' => 'integer'], 'compare' => ['type' => 'string', 'enum' => ['previous', 'year']], 'recipients' => ['type' => 'array', 'items' => ['type' => 'string']]], ['report', 'frequency', 'recipients']),
            self::tool('delete_report_schedule', 'Stop a scheduled report.', ['schedule_id' => ['type' => 'integer']], ['schedule_id']),
            self::tool('get_weekly_review', 'The weekly meeting in one call: ten indicators for the last N days against the N before (with the change and whether it is good news), highlights (top seller, best product, biggest deal, main loss reason, topics on the rise) and talking points. days=7..28 (default 7).', ['days' => ['type' => 'integer']]),
            self::tool('get_dashboard_layout', 'Which dashboard sections come in which order and which blocks are hidden for the signed-in person.'),
            self::tool('set_dashboard_layout', 'Choose the order of the four dashboard sections (top, kpis, cards, activity) and the blocks to hide (briefing, health, kpis, month, funnel, cold_leads, stale_deals, my_goal, agenda, recent). Empty lists restore the default.', ['sections' => ['type' => 'array', 'items' => ['type' => 'string']], 'hidden' => ['type' => 'array', 'items' => ['type' => 'string']]]),
            self::tool('get_summary_settings', 'The daily summary (hour, e-mail / WhatsApp) and the proactive alerts (health drop, leads waiting over a limit, month goal at risk) of the owner.'),
            self::tool('update_summary_settings', 'Change the daily summary and alerts; only the fields sent change. daily_hour 0..23, whatsapp_to with country code (needed for daily_whatsapp), alert_cold_over 1..500.', ['daily_enabled' => ['type' => 'boolean'], 'daily_hour' => ['type' => 'integer'], 'daily_email' => ['type' => 'boolean'], 'daily_whatsapp' => ['type' => 'boolean'], 'whatsapp_to' => ['type' => 'string'], 'alerts_enabled' => ['type' => 'boolean'], 'alerts_email' => ['type' => 'boolean'], 'alert_cold_over' => ['type' => 'integer']]),
            self::tool('send_daily_summary_now', 'Send the summary now on the channels that are set (e-mail and/or WhatsApp).'),
            self::tool('get_best_send_window', 'When campaign messages get answered: answer rate by hour of day and by weekday of the send, plus the best hour and weekday (slots with at least 3 messages). days=7..365.', ['days' => ['type' => 'integer']]),
            self::tool('get_contact_base_health', 'Is the contact base growing and alive: new contacts and opt-outs per month, net growth, and how many contacts are active (talked in 90 days), dormant or opted out. months=2..24.', ['months' => ['type' => 'integer']]),
            self::tool('list_cold_leads', 'Chats where the customer wrote last and nobody answered, longest wait first: the list of who to call back now. days=7..365 (default 30), after_hours (default 24), limit up to 200.', ['days' => ['type' => 'integer'], 'after_hours' => ['type' => 'integer'], 'limit' => ['type' => 'integer']]),
            self::tool('get_lost_reasons', 'Lost deals grouped by reason: count, value and share, biggest first; how many were closed without a reason. days=7..365.', ['days' => ['type' => 'integer']]),
            self::tool('get_sales_cycle', 'How long deals take to win: median and average days from creation to win, by month, and the change against the previous period (faster/slower/stable). days=7..365 (default 180).', ['days' => ['type' => 'integer']]),
            self::tool('get_seller_ranking', 'Per person: deals won and lost, value won, conversion (won / closed) and average ticket, best first. days=7..365.', ['days' => ['type' => 'integer']]),
            self::tool('get_ai_resolution', 'How much the AI handles alone: conversations answered by the AI vs handed to a person, replies sent and failed, and what happened to the follow-up drafts (sent, rejected, blocked, pending). days=7..365.', ['days' => ['type' => 'integer']]),
            self::tool('get_revenue_concentration', 'How dependent revenue is on few customers: share of top 1/5/10, customers making 80% and a risk level. days=7..365 (default 365).', ['days' => ['type' => 'integer']]),
            self::tool('get_revenue_forecast', 'Where the month is heading against the value-won goals: won so far, pace, weighted pipeline closing this month, projection and status (reached / on_track / behind), for the team and each person. month=YYYY-MM.', ['month' => ['type' => 'string']]),
            self::tool('get_sales_goals', 'Goals of the month (Team performance) with progress.'),
            self::tool('set_sales_goal', 'Set a goal of the month. metric defaults to won_value; member_id 0 or omitted = the whole team.', [
                'target' => ['type' => 'number'], 'member_id' => ['type' => 'integer'], 'metric' => ['type' => 'string', 'enum' => \App\Models\TeamGoal::METRICS],
            ], ['target']),
            self::tool('delete_sales_goal', 'Remove a goal by id.', ['goal_id' => ['type' => 'integer']], ['goal_id']),
            self::tool('resolve_urgent_alert', 'Mark an urgent alert as handled.', ['alert_id' => ['type' => 'integer']], ['alert_id']),
            self::tool('ask_crm', 'Ask a business question in plain language ("which deals are most likely to close?", "how many customers wait for an answer?"); it runs read-only queries on the account and answers from the numbers. Needs an AI agent.', [
                'question' => ['type' => 'string'],
            ], ['question']),
            self::tool('read_payment_proof', 'Read an image sent by the customer as a payment proof (amount, date, payer, bank, reference) and compare it with the customer\'s open deals. It is a suggestion: nothing is marked as paid. Needs an AI agent on Groq or OpenAI.', [
                'chat_id' => ['type' => 'integer'], 'message_id' => ['type' => 'integer'], 'force' => ['type' => 'boolean'],
            ], ['chat_id', 'message_id']),
            self::tool('list_payment_proofs', 'Payment proofs read from images, by status (pending, confirmed, dismissed, all).', ['status' => ['type' => 'string', 'enum' => ['pending', 'confirmed', 'dismissed', 'all']], 'limit' => ['type' => 'integer']]),
            self::tool('review_payment_proof', 'A person decides a payment proof: confirm (closes the matched order as won or renews the matched subscription) or dismiss.', [
                'proof_id' => ['type' => 'integer'], 'action' => ['type' => 'string', 'enum' => ['confirm', 'dismiss']],
            ], ['proof_id', 'action']),
            self::tool('summarize_call', 'Write the notes of a call or meeting (summary, decisions, action items) from a transcript or a recording (audio_base64 + audio_name); with create_tasks the items that are ours become follow-up tasks.', [
                'transcript' => ['type' => 'string'], 'audio_base64' => ['type' => 'string'], 'audio_name' => ['type' => 'string'], 'title' => ['type' => 'string'],
                'contact_id' => ['type' => 'integer'], 'chat_id' => ['type' => 'integer'], 'create_tasks' => ['type' => 'boolean'],
            ]),
            self::tool('list_call_notes', 'Recent call notes, optionally of one contact.', ['contact_id' => ['type' => 'integer'], 'limit' => ['type' => 'integer']]),
            self::tool('get_channel_stats', 'Per-channel numbers (chats, messages, AI replies, first response time) for the last 7, 30 or 90 days.', [
                'days' => ['type' => 'integer', 'enum' => [7, 30, 90]],
            ]),

            // Omnichannel inbox
            self::tool('list_conversations', 'List conversations of every channel, newest first. window_open tells whether we can still reply (Instagram/Facebook 24h, TikTok 48h).', [
                'channel' => ['type' => 'string', 'enum' => ['whatsapp', 'telegram', 'instagram', 'facebook', 'tiktok', 'email']],
                'instance_id' => ['type' => 'integer'],
                'unread' => ['type' => 'boolean', 'description' => 'Only conversations with unread messages'],
                'search' => ['type' => 'string'],
                'page' => ['type' => 'integer'],
                'per_page' => ['type' => 'integer'],
            ]),
            self::tool('get_conversation_messages', 'Messages of a conversation (latest page; pass before_id for older ones).', [
                'chat_id' => ['type' => 'integer'],
                'before_id' => ['type' => 'integer'],
            ], ['chat_id']),
            self::tool('send_conversation_message', 'Send a message in a conversation, through the channel it belongs to. Text, or a file (public https link or base64) with the text as caption.', [
                'chat_id' => ['type' => 'integer'],
                'text' => ['type' => 'string', 'description' => 'Message, or the caption when a file is attached'],
                'file_url' => ['type' => 'string', 'description' => 'Public https link of the file to attach'],
                'file_base64' => ['type' => 'string', 'description' => 'Alternative to file_url: the file, base64 encoded'],
                'file_name' => ['type' => 'string'],
                'as_voice' => ['type' => 'boolean', 'description' => 'Send an audio file as a voice note'],
            ], ['chat_id']),
            self::tool('mark_conversation_read', 'Mark a conversation as read.', [
                'chat_id' => ['type' => 'integer'],
            ], ['chat_id']),
            self::tool('pause_conversation_ai', 'Pause (true) or resume (false) the AI agent in a conversation.', [
                'chat_id' => ['type' => 'integer'],
                'paused' => ['type' => 'boolean'],
            ], ['chat_id', 'paused']),

            // Approval, audience and team
            self::tool('preview_campaign_audience', 'How many contacts a campaign message would reach, by score (tiers / min_score / max_score) and channels. save=true stores it on the message.', [
                'campaign_item_id' => ['type' => 'integer'],
                'tiers' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['hot', 'warm', 'cold', 'frozen']]],
                'min_score' => ['type' => 'integer'],
                'max_score' => ['type' => 'integer'],
                'channels' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['whatsapp', 'telegram', 'instagram', 'facebook', 'tiktok']]],
                'save' => ['type' => 'boolean'],
            ], ['campaign_item_id']),
            self::tool('submit_campaign_item_for_approval', 'Send a campaign message to the approvers (optionally suggesting the audience).', [
                'campaign_item_id' => ['type' => 'integer'],
                'tiers' => ['type' => 'array', 'items' => ['type' => 'string']],
                'channels' => ['type' => 'array', 'items' => ['type' => 'string']],
            ], ['campaign_item_id']),
            self::tool('list_pending_approvals', 'Campaign messages waiting for approval.'),
            self::tool('approve_campaign_item', 'Approve a campaign message with its audience (score + channels). Without audience fields the saved audience is used.', [
                'campaign_item_id' => ['type' => 'integer'],
                'tiers' => ['type' => 'array', 'items' => ['type' => 'string']],
                'min_score' => ['type' => 'integer'],
                'max_score' => ['type' => 'integer'],
                'channels' => ['type' => 'array', 'items' => ['type' => 'string']],
                'note' => ['type' => 'string'],
            ], ['campaign_item_id']),
            self::tool('reject_campaign_item', 'Reject a campaign message.', [
                'campaign_item_id' => ['type' => 'integer'],
                'note' => ['type' => 'string'],
            ], ['campaign_item_id']),
            self::tool('list_team_members', 'Sub-users of the account and the available roles (admin, approver, creator, sender, agent, analyst).'),
            self::tool('add_team_member', 'Add a sub-user with a role.', [
                'name' => ['type' => 'string'], 'email' => ['type' => 'string'], 'password' => ['type' => 'string'],
                'role' => ['type' => 'string', 'enum' => ['admin', 'approver', 'creator', 'sender', 'agent', 'analyst']],
            ], ['name', 'email', 'password', 'role']),
            self::tool('update_team_member', 'Change a sub-user (role, active, name, password).', [
                'member_id' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'password' => ['type' => 'string'],
                'role' => ['type' => 'string', 'enum' => ['admin', 'approver', 'creator', 'sender', 'agent', 'analyst']], 'active' => ['type' => 'boolean'],
            ], ['member_id']),
            self::tool('remove_team_member', 'Remove a sub-user.', [
                'member_id' => ['type' => 'integer'],
            ], ['member_id']),

            // Campaigns
            self::tool('list_campaigns', 'List campaigns.', [
                'page' => ['type' => 'integer'],
                'per_page' => ['type' => 'integer'],
            ]),
            self::tool('get_campaign', 'Get campaign details.', [
                'campaign_id' => ['type' => 'integer'],
            ], ['campaign_id']),
            self::tool('create_campaign', 'Create a campaign.', [
                'name' => ['type' => 'string', 'description' => 'Campaign name'],
            ], ['name']),
            self::tool('update_campaign', 'Update a campaign.', [
                'campaign_id' => ['type' => 'integer'],
                'name' => ['type' => 'string'],
            ], ['campaign_id', 'name']),
            self::tool('delete_campaign', 'Delete a campaign and its items.', [
                'campaign_id' => ['type' => 'integer'],
            ], ['campaign_id']),
            self::tool('get_campaign_report', 'Get campaign delivery report with stats.', [
                'campaign_id' => ['type' => 'integer'],
            ], ['campaign_id']),

            // Campaign Items
            self::tool('list_campaign_items', 'List campaign message items.', [
                'campaign_id' => ['type' => 'integer', 'description' => 'Filter by campaign'],
                'page' => ['type' => 'integer'],
                'per_page' => ['type' => 'integer'],
            ]),
            self::tool('get_campaign_item', 'Get campaign item details.', [
                'campaign_item_id' => ['type' => 'integer'],
            ], ['campaign_item_id']),
            self::tool('create_campaign_item', 'Create a campaign message item.', [
                'campaign_id' => ['type' => 'integer'],
                'name' => ['type' => 'string'],
                'text' => ['type' => 'string', 'description' => 'Message text or caption'],
                'image_url' => ['type' => 'string', 'description' => 'Optional media URL'],
                'welcome_enabled' => ['type' => 'boolean'],
            ], ['campaign_id', 'name', 'text']),
            self::tool('update_campaign_item', 'Update a campaign item.', [
                'campaign_item_id' => ['type' => 'integer'],
                'name' => ['type' => 'string'],
                'text' => ['type' => 'string'],
                'image_url' => ['type' => 'string'],
                'welcome_enabled' => ['type' => 'boolean'],
            ], ['campaign_item_id']),
            self::tool('delete_campaign_item', 'Delete a campaign item.', [
                'campaign_item_id' => ['type' => 'integer'],
            ], ['campaign_item_id']),
            self::tool('generate_test_send', 'Create a test send job for one contact.', [
                'campaign_item_id' => ['type' => 'integer'],
            ], ['campaign_item_id']),
            self::tool('launch_campaign', 'Generate send jobs for all validated contacts and queue campaign.', [
                'campaign_item_id' => ['type' => 'integer'],
            ], ['campaign_item_id']),

            // WhatsApp Jobs
            self::tool('list_send_jobs', 'List send jobs for a campaign item with filters.', [
                'campaign_item_id' => ['type' => 'integer'],
                'contact' => ['type' => 'string', 'description' => 'Filter by contact name or phone'],
                'status' => ['type' => 'string', 'description' => 'Job status filter'],
                'evolution_status' => ['type' => 'string'],
                'page' => ['type' => 'integer'],
                'per_page' => ['type' => 'integer'],
            ], ['campaign_item_id']),
            self::tool('retry_send_job', 'Retry a failed send job.', [
                'job_id' => ['type' => 'integer'],
            ], ['job_id']),
            self::tool('bulk_retry_send_jobs', 'Retry multiple failed send jobs.', [
                'ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
            ], ['ids']),
            self::tool('bulk_delete_send_jobs', 'Delete multiple send jobs.', [
                'ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
            ], ['ids']),

            // Instances
            self::tool('list_instances', 'List WhatsApp instances.', [
                'page' => ['type' => 'integer'],
                'per_page' => ['type' => 'integer'],
            ]),
            self::tool('get_instance', 'Get instance details and connection status.', [
                'instance_id' => ['type' => 'integer'],
            ], ['instance_id']),
            self::tool('create_instance', 'Register a new WhatsApp instance.', [
                'name' => ['type' => 'string', 'description' => 'Friendly name'],
                'phone' => ['type' => 'string', 'description' => 'Phone number'],
            ], ['name', 'phone']),
            self::tool('delete_instance', 'Delete a WhatsApp instance.', [
                'instance_id' => ['type' => 'integer'],
            ], ['instance_id']),
            self::tool('get_instance_qr', 'Get QR code to connect WhatsApp instance.', [
                'instance_id' => ['type' => 'integer'],
            ], ['instance_id']),
            self::tool('check_instance_connection', 'Check if instance is connected to WhatsApp.', [
                'instance_id' => ['type' => 'integer'],
            ], ['instance_id']),
            self::tool('toggle_instance_warmup', 'Enable or disable warmup for an instance.', [
                'instance_id' => ['type' => 'integer'],
            ], ['instance_id']),
            self::tool('sync_instance_contacts', 'Sync contacts from WhatsApp to database.', [
                'instance_id' => ['type' => 'integer'],
            ], ['instance_id']),

            // Notifications
            self::tool('list_notifications', 'List user notifications.', [
                'page' => ['type' => 'integer'],
                'per_page' => ['type' => 'integer'],
            ]),
            self::tool('mark_notifications_read', 'Mark all notifications as read.'),
        ];

        if ($isAdmin) {
            $tools = array_merge($tools, self::adminTools());
        }

        return $tools;
    }

    /**
     * Map tool name to controller action.
     */
    public static function handlers(): array
    {
        return [
            'get_dashboard_overview' => [\App\Http\Controllers\Api\DashboardController::class, 'overview'],
            'get_dashboard' => [\App\Http\Controllers\Api\DashboardController::class, 'index'],
            'get_my_permissions' => [\App\Http\Controllers\Api\AuthController::class, 'permissions'],
            'get_profile' => [\App\Http\Controllers\Api\ProfileController::class, 'show'],
            'update_profile' => [\App\Http\Controllers\Api\ProfileController::class, 'update'],

            'list_contacts' => [\App\Http\Controllers\Api\ContactController::class, 'index'],
            'get_contact' => [\App\Http\Controllers\Api\ContactController::class, 'show', 'contact_id' => 'contact'],
            'create_contact' => [\App\Http\Controllers\Api\ContactController::class, 'store'],
            'update_contact' => [\App\Http\Controllers\Api\ContactController::class, 'update', 'contact_id' => 'contact'],
            'delete_contact' => [\App\Http\Controllers\Api\ContactController::class, 'destroy', 'contact_id' => 'contact'],
            'bulk_delete_contacts' => [\App\Http\Controllers\Api\ContactController::class, 'bulkDelete'],
            'bulk_update_contact_status' => [\App\Http\Controllers\Api\ContactController::class, 'bulkStatus'],
            'clear_contacts' => [\App\Http\Controllers\Api\ContactController::class, 'clean'],
            'sync_contact_photo' => [\App\Http\Controllers\Api\ContactController::class, 'syncPhoto', 'contact_id' => 'contact'],

            'get_contact_ranking' => [\App\Http\Controllers\Api\ContactController::class, 'ranking'],
            'rescore_contact' => [\App\Http\Controllers\Api\ContactController::class, 'rescore', 'contact_id' => 'contact'],
            'get_contact_channels' => [\App\Http\Controllers\Api\ContactController::class, 'channels', 'contact_id' => 'contact'],
            'link_contacts' => [\App\Http\Controllers\Api\ContactController::class, 'link', 'contact_id' => 'contact'],
            'unlink_contact' => [\App\Http\Controllers\Api\ContactController::class, 'unlink', 'contact_id' => 'contact'],
            'check_unresponsive_contacts' => [\App\Http\Controllers\Api\ContactController::class, 'checkUnresponsive'],

            'list_channels' => [\App\Http\Controllers\Api\ChannelController::class, 'index'],
            'connect_messenger_channel' => [\App\Http\Controllers\Api\ChannelController::class, 'connectMessenger'],
            'connect_telegram_bot' => [\App\Http\Controllers\Api\ChannelController::class, 'connectTelegram'],
            'connect_instagram_account' => [\App\Http\Controllers\Api\ChannelController::class, 'connectInstagram'],
            'connect_facebook_page' => [\App\Http\Controllers\Api\ChannelController::class, 'connectFacebook'],
            'connect_email_account' => [\App\Http\Controllers\Api\ChannelController::class, 'connectEmail'],
            'get_tiktok_connect_url' => [\App\Http\Controllers\Api\ChannelController::class, 'tiktokUrl'],
            'renew_channel_connection' => [\App\Http\Controllers\Api\ChannelController::class, 'renew', 'instance_id' => 'instance'],
            'remove_channel_account' => [\App\Http\Controllers\Api\ChannelController::class, 'destroy', 'instance_id' => 'instance'],
            'get_copilot_settings' => [\App\Http\Controllers\Api\CopilotController::class, 'settings'],
            'update_copilot_settings' => [\App\Http\Controllers\Api\CopilotController::class, 'updateSettings'],
            'list_copilot_drafts' => [\App\Http\Controllers\Api\CopilotController::class, 'drafts'],
            'approve_copilot_draft' => [\App\Http\Controllers\Api\CopilotController::class, 'approve', 'action_id' => 'action'],
            'reject_copilot_draft' => [\App\Http\Controllers\Api\CopilotController::class, 'reject', 'action_id' => 'action'],
            'run_copilot_followup' => [\App\Http\Controllers\Api\CopilotController::class, 'run'],
            'get_lead_scores' => [\App\Http\Controllers\Api\CopilotController::class, 'leads'],
            'get_churn_risk' => [\App\Http\Controllers\Api\CopilotController::class, 'churn'],
            'refresh_churn_risk' => [\App\Http\Controllers\Api\CopilotController::class, 'refreshChurn', 'contact_id' => 'contact'],
            'summarize_conversation' => [\App\Http\Controllers\Api\CopilotController::class, 'summary', 'chat_id' => 'chat'],
            'get_payment_settings' => [\App\Http\Controllers\Api\GrowthController::class, 'paymentSettings'],
            'update_payment_settings' => [\App\Http\Controllers\Api\GrowthController::class, 'updatePaymentSettings'],
            'list_payment_reminders' => [\App\Http\Controllers\Api\GrowthController::class, 'reminders'],
            'run_payment_reminders' => [\App\Http\Controllers\Api\GrowthController::class, 'runReminders'],
            'mark_renewal_paid' => [\App\Http\Controllers\Api\GrowthController::class, 'markPaid', 'deal_id' => 'deal'],
            'send_catalog' => [\App\Http\Controllers\Api\GrowthController::class, 'sendCatalog', 'chat_id' => 'chat'],
            'create_chat_cart' => [\App\Http\Controllers\Api\GrowthController::class, 'cart', 'chat_id' => 'chat'],
            'confirm_order_payment' => [\App\Http\Controllers\Api\GrowthController::class, 'confirmOrder', 'deal_id' => 'deal'],
            'get_identity_suggestions' => [\App\Http\Controllers\Api\GrowthController::class, 'identitySuggestions'],
            'link_identities' => [\App\Http\Controllers\Api\GrowthController::class, 'linkIdentities'],
            'auto_link_identities' => [\App\Http\Controllers\Api\GrowthController::class, 'autoLinkIdentities'],
            'get_privacy_settings' => [\App\Http\Controllers\Api\GrowthController::class, 'privacySettings'],
            'update_privacy_settings' => [\App\Http\Controllers\Api\GrowthController::class, 'updatePrivacySettings'],
            'get_ai_disclosure_log' => [\App\Http\Controllers\Api\GrowthController::class, 'aiDisclosure'],
            'run_data_retention' => [\App\Http\Controllers\Api\GrowthController::class, 'retention'],
            'get_campaign_roi' => [\App\Http\Controllers\Api\GrowthController::class, 'roi'],
            'get_coaching' => [\App\Http\Controllers\Api\GrowthController::class, 'coaching'],
            'coach_agent' => [\App\Http\Controllers\Api\GrowthController::class, 'coach', 'agent_id' => 'agent'],
            'list_industry_packs' => [\App\Http\Controllers\Api\GrowthController::class, 'packs'],
            'apply_industry_pack' => [\App\Http\Controllers\Api\GrowthController::class, 'applyPack', 'key' => 'key'],
            'get_outcome_usage' => [\App\Http\Controllers\Api\GrowthController::class, 'outcomes'],
            'transcribe_audio' => [\App\Http\Controllers\Api\GrowthController::class, 'transcribe', 'chat_id' => 'chat', 'message_id' => 'message'],
            'create_tracked_link' => [\App\Http\Controllers\Api\GrowthController::class, 'createLink'],
            'get_link_stats' => [\App\Http\Controllers\Api\GrowthController::class, 'linkStats'],
            'translate_message' => [\App\Http\Controllers\Api\GrowthController::class, 'translate', 'chat_id' => 'chat', 'message_id' => 'message'],
            'translate_text' => [\App\Http\Controllers\Api\GrowthController::class, 'translateText'],
            'get_best_send_time' => [\App\Http\Controllers\Api\GrowthController::class, 'sendTime'],
            'score_conversation' => [\App\Http\Controllers\Api\GrowthController::class, 'qaScore', 'chat_id' => 'chat'],
            'get_quality_report' => [\App\Http\Controllers\Api\GrowthController::class, 'qaReport'],
            'get_customer_briefing' => [\App\Http\Controllers\Api\GrowthController::class, 'briefing'],
            'list_urgent_conversations' => [\App\Http\Controllers\Api\GrowthController::class, 'urgent'],
            'resolve_urgent_alert' => [\App\Http\Controllers\Api\GrowthController::class, 'handleUrgent', 'alert_id' => 'alert'],
            'analyze_sentiment' => [\App\Http\Controllers\Api\GrowthController::class, 'sentiment', 'chat_id' => 'chat'],
            'get_next_offer' => [\App\Http\Controllers\Api\GrowthController::class, 'nextOffer'],
            'suggest_reply' => [\App\Http\Controllers\Api\GrowthController::class, 'suggestReply', 'chat_id' => 'chat'],
            'suggest_assignee' => [\App\Http\Controllers\Api\GrowthController::class, 'suggestAssignee', 'chat_id' => 'chat'],
            'assign_chat_smart' => [\App\Http\Controllers\Api\GrowthController::class, 'assignSmart', 'chat_id' => 'chat'],
            'list_inactive_customers' => [\App\Http\Controllers\Api\GrowthController::class, 'inactive'],
            'draft_cold_lead_replies' => [\App\Http\Controllers\Api\GrowthController::class, 'draftColdReplies'],
            'draft_reengagement' => [\App\Http\Controllers\Api\GrowthController::class, 'reengage'],
            'get_objection_report' => [\App\Http\Controllers\Api\GrowthController::class, 'objections'],
            'suggest_objection_reply' => [\App\Http\Controllers\Api\GrowthController::class, 'objectionReply', 'chat_id' => 'chat'],
            'get_deal_close_forecast' => [\App\Http\Controllers\Api\GrowthController::class, 'closeForecast'],
            'get_sentiment_report' => [\App\Http\Controllers\Api\GrowthController::class, 'sentimentReport'],
            'get_competitor_report' => [\App\Http\Controllers\Api\GrowthController::class, 'competitors'],
            'get_digest' => [\App\Http\Controllers\Api\GrowthController::class, 'digest'],
            'generate_digest' => [\App\Http\Controllers\Api\GrowthController::class, 'generateDigest'],
            'get_pipeline_velocity' => [\App\Http\Controllers\Api\AnalyticsController::class, 'velocity'],
            'get_stage_funnel' => [\App\Http\Controllers\Api\AnalyticsController::class, 'funnel'],
            'get_customer_ltv' => [\App\Http\Controllers\Api\AnalyticsController::class, 'ltv'],
            'get_lead_sources' => [\App\Http\Controllers\Api\AnalyticsController::class, 'sources'],
            'get_peak_hours' => [\App\Http\Controllers\Api\AnalyticsController::class, 'peakHours'],
            'get_response_leaderboard' => [\App\Http\Controllers\Api\AnalyticsController::class, 'responseTimes'],
            'get_agent_workload' => [\App\Http\Controllers\Api\AnalyticsController::class, 'workload'],
            'list_proposal_followups' => [\App\Http\Controllers\Api\AnalyticsController::class, 'proposalFollowups'],
            'get_cohort_retention' => [\App\Http\Controllers\Api\AnalyticsController::class, 'cohorts'],
            'get_revenue_concentration' => [\App\Http\Controllers\Api\AnalyticsController::class, 'concentration'],
            'get_ai_resolution' => [\App\Http\Controllers\Api\AnalyticsController::class, 'aiResolution'],
            'get_seller_ranking' => [\App\Http\Controllers\Api\AnalyticsController::class, 'sellerRanking'],
            'get_sales_cycle' => [\App\Http\Controllers\Api\AnalyticsController::class, 'salesCycle'],
            'get_lost_reasons' => [\App\Http\Controllers\Api\AnalyticsController::class, 'lostReasons'],
            'list_cold_leads' => [\App\Http\Controllers\Api\AnalyticsController::class, 'coldLeads'],
            'get_contact_base_health' => [\App\Http\Controllers\Api\AnalyticsController::class, 'contactBase'],
            'get_message_effectiveness' => [\App\Http\Controllers\Api\AnalyticsController::class, 'messageEffectiveness'],
            'get_top_products' => [\App\Http\Controllers\Api\AnalyticsController::class, 'topProducts'],
            'get_stage_bottlenecks' => [\App\Http\Controllers\Api\AnalyticsController::class, 'stageBottlenecks'],
            'get_source_roi' => [\App\Http\Controllers\Api\AnalyticsController::class, 'sourceRoi'],
            'list_source_costs' => [\App\Http\Controllers\Api\AnalyticsController::class, 'sourceCosts'],
            'set_source_cost' => [\App\Http\Controllers\Api\AnalyticsController::class, 'setSourceCost'],
            'get_conversation_topics' => [\App\Http\Controllers\Api\AnalyticsController::class, 'topics'],
            'get_stage_forecast' => [\App\Http\Controllers\Api\AnalyticsController::class, 'stageForecast'],
            'get_repurchase_report' => [\App\Http\Controllers\Api\AnalyticsController::class, 'repurchase'],
            'get_service_quality' => [\App\Http\Controllers\Api\AnalyticsController::class, 'serviceQuality'],
            'compare_report' => [\App\Http\Controllers\Api\AnalyticsController::class, 'compare'],
            'export_report' => [\App\Http\Controllers\Api\AnalyticsController::class, 'exportJson'],
            'list_assignment_rules' => [\App\Http\Controllers\Api\SalesOpsController::class, 'rules'],
            'create_assignment_rule' => [\App\Http\Controllers\Api\SalesOpsController::class, 'createRule'],
            'update_assignment_rule' => [\App\Http\Controllers\Api\SalesOpsController::class, 'updateRule', 'rule_id' => 'rule'],
            'delete_assignment_rule' => [\App\Http\Controllers\Api\SalesOpsController::class, 'deleteRule', 'rule_id' => 'rule'],
            'run_lead_reassignment' => [\App\Http\Controllers\Api\SalesOpsController::class, 'reassignNow'],
            'list_price_lists' => [\App\Http\Controllers\Api\SalesOpsController::class, 'priceLists'],
            'create_price_list' => [\App\Http\Controllers\Api\SalesOpsController::class, 'createPriceList'],
            'set_price_list_item' => [\App\Http\Controllers\Api\SalesOpsController::class, 'setPriceItem', 'list_id' => 'list'],
            'delete_price_list' => [\App\Http\Controllers\Api\SalesOpsController::class, 'deletePriceList', 'list_id' => 'list'],
            'assign_price_list' => [\App\Http\Controllers\Api\SalesOpsController::class, 'assignPriceList', 'contact_id' => 'contact'],
            'get_price' => [\App\Http\Controllers\Api\SalesOpsController::class, 'price'],
            'get_discount_policy' => [\App\Http\Controllers\Api\SalesOpsController::class, 'discountPolicy'],
            'set_discount_policy' => [\App\Http\Controllers\Api\SalesOpsController::class, 'setDiscountPolicy'],
            'list_discount_approvals' => [\App\Http\Controllers\Api\SalesOpsController::class, 'approvals'],
            'request_discount_approval' => [\App\Http\Controllers\Api\SalesOpsController::class, 'requestApproval'],
            'decide_discount_approval' => [\App\Http\Controllers\Api\SalesOpsController::class, 'decideApproval', 'approval_id' => 'approval'],
            'list_tickets' => [\App\Http\Controllers\Api\SalesOpsController::class, 'tickets'],
            'create_ticket' => [\App\Http\Controllers\Api\SalesOpsController::class, 'createTicket'],
            'get_ticket' => [\App\Http\Controllers\Api\SalesOpsController::class, 'ticket', 'ticket_id' => 'ticket'],
            'update_ticket' => [\App\Http\Controllers\Api\SalesOpsController::class, 'updateTicket', 'ticket_id' => 'ticket'],
            'add_ticket_comment' => [\App\Http\Controllers\Api\SalesOpsController::class, 'commentTicket', 'ticket_id' => 'ticket'],
            'get_ticket_stats' => [\App\Http\Controllers\Api\SalesOpsController::class, 'ticketStats'],
            'get_account_tree' => [\App\Http\Controllers\Api\AccountsController::class, 'companyTree', 'company_id' => 'company'],
            'set_company_parent' => [\App\Http\Controllers\Api\AccountsController::class, 'setCompanyParent', 'company_id' => 'company'],
            'set_buying_role' => [\App\Http\Controllers\Api\AccountsController::class, 'setBuyingRole', 'contact_id' => 'contact'],
            'list_contracts' => [\App\Http\Controllers\Api\AccountsController::class, 'contracts'],
            'create_contract' => [\App\Http\Controllers\Api\AccountsController::class, 'createContract'],
            'get_contract' => [\App\Http\Controllers\Api\AccountsController::class, 'contract', 'contract_id' => 'contract'],
            'send_contract' => [\App\Http\Controllers\Api\AccountsController::class, 'sendContract', 'contract_id' => 'contract'],
            'cancel_contract' => [\App\Http\Controllers\Api\AccountsController::class, 'cancelContract', 'contract_id' => 'contract'],
            'list_custom_objects' => [\App\Http\Controllers\Api\AccountsController::class, 'objects'],
            'define_custom_object' => [\App\Http\Controllers\Api\AccountsController::class, 'defineObject'],
            'delete_custom_object' => [\App\Http\Controllers\Api\AccountsController::class, 'deleteObject'],
            'list_custom_records' => [\App\Http\Controllers\Api\AccountsController::class, 'records'],
            'create_custom_record' => [\App\Http\Controllers\Api\AccountsController::class, 'createRecord'],
            'update_custom_record' => [\App\Http\Controllers\Api\AccountsController::class, 'updateRecord', 'record_id' => 'record'],
            'delete_custom_record' => [\App\Http\Controllers\Api\AccountsController::class, 'deleteRecord', 'record_id' => 'record'],
            'list_field_permissions' => [\App\Http\Controllers\Api\AccountsController::class, 'fieldPermissions'],
            'set_field_permission' => [\App\Http\Controllers\Api\AccountsController::class, 'setFieldPermission'],
            'get_calendar_feed' => [\App\Http\Controllers\Api\AccountsController::class, 'calendarFeed'],
            'get_erp_connection' => [\App\Http\Controllers\Api\ErpController::class, 'show'],
            'connect_erp' => [\App\Http\Controllers\Api\ErpController::class, 'connect'],
            'disconnect_erp' => [\App\Http\Controllers\Api\ErpController::class, 'disconnect'],
            'sync_erp' => [\App\Http\Controllers\Api\ErpController::class, 'sync'],
            'push_deal_to_erp' => [\App\Http\Controllers\Api\ErpController::class, 'pushDeal', 'deal_id' => 'deal'],
            'list_partners' => [\App\Http\Controllers\Api\PartnersController::class, 'partners'],
            'create_partner' => [\App\Http\Controllers\Api\PartnersController::class, 'createPartner'],
            'update_partner' => [\App\Http\Controllers\Api\PartnersController::class, 'updatePartner', 'partner_id' => 'partner'],
            'list_partner_registrations' => [\App\Http\Controllers\Api\PartnersController::class, 'registrations'],
            'approve_partner_registration' => [\App\Http\Controllers\Api\PartnersController::class, 'approveRegistration', 'registration_id' => 'registration'],
            'reject_partner_registration' => [\App\Http\Controllers\Api\PartnersController::class, 'rejectRegistration', 'registration_id' => 'registration'],
            'list_commissions' => [\App\Http\Controllers\Api\PartnersController::class, 'commissions'],
            'pay_commission' => [\App\Http\Controllers\Api\PartnersController::class, 'payCommission', 'commission_id' => 'commission'],
            'get_commission_settings' => [\App\Http\Controllers\Api\PartnersController::class, 'commissionSettings'],
            'set_commission_settings' => [\App\Http\Controllers\Api\PartnersController::class, 'setCommissionSettings'],
            'list_report_schedules' => [\App\Http\Controllers\Api\AnalyticsController::class, 'schedules'],
            'create_report_schedule' => [\App\Http\Controllers\Api\AnalyticsController::class, 'createSchedule'],
            'delete_report_schedule' => [\App\Http\Controllers\Api\AnalyticsController::class, 'deleteSchedule', 'schedule_id' => 'schedule'],
            'get_weekly_review' => [\App\Http\Controllers\Api\AnalyticsController::class, 'weeklyReview'],
            'get_dashboard_layout' => [\App\Http\Controllers\Api\DashboardController::class, 'layout'],
            'set_dashboard_layout' => [\App\Http\Controllers\Api\DashboardController::class, 'setLayout'],
            'get_summary_settings' => [\App\Http\Controllers\Api\DashboardController::class, 'summarySettings'],
            'update_summary_settings' => [\App\Http\Controllers\Api\DashboardController::class, 'updateSummarySettings'],
            'send_daily_summary_now' => [\App\Http\Controllers\Api\DashboardController::class, 'sendSummaryNow'],
            'get_best_send_window' => [\App\Http\Controllers\Api\AnalyticsController::class, 'sendWindow'],
            'get_send_health' => [\App\Http\Controllers\Api\AnalyticsController::class, 'sendHealth'],
            'get_campaign_performance' => [\App\Http\Controllers\Api\AnalyticsController::class, 'campaignPerformance'],
            'get_revenue_forecast' => [\App\Http\Controllers\Api\GrowthController::class, 'forecast'],
            'get_sales_goals' => [\App\Http\Controllers\Api\GrowthController::class, 'goals'],
            'set_sales_goal' => [\App\Http\Controllers\Api\GrowthController::class, 'setGoal'],
            'delete_sales_goal' => [\App\Http\Controllers\Api\GrowthController::class, 'deleteGoal', 'goal_id' => 'goal'],
            'ask_crm' => [\App\Http\Controllers\Api\GrowthController::class, 'ask'],
            'read_payment_proof' => [\App\Http\Controllers\Api\GrowthController::class, 'readProof', 'chat_id' => 'chat', 'message_id' => 'message'],
            'list_payment_proofs' => [\App\Http\Controllers\Api\GrowthController::class, 'proofs'],
            'review_payment_proof' => [\App\Http\Controllers\Api\GrowthController::class, 'reviewProof', 'proof_id' => 'proof'],
            'summarize_call' => [\App\Http\Controllers\Api\GrowthController::class, 'summarizeCall'],
            'list_call_notes' => [\App\Http\Controllers\Api\GrowthController::class, 'calls'],
            'get_channel_stats' => [\App\Http\Controllers\Api\ChannelController::class, 'stats'],

            'list_conversations' => [\App\Http\Controllers\Api\ConversationController::class, 'index'],
            'get_conversation_messages' => [\App\Http\Controllers\Api\ConversationController::class, 'messages', 'chat_id' => 'chat'],
            'send_conversation_message' => [\App\Http\Controllers\Api\ConversationController::class, 'send', 'chat_id' => 'chat'],
            'mark_conversation_read' => [\App\Http\Controllers\Api\ConversationController::class, 'markRead', 'chat_id' => 'chat'],
            'pause_conversation_ai' => [\App\Http\Controllers\Api\ConversationController::class, 'aiPause', 'chat_id' => 'chat'],

            'preview_campaign_audience' => [\App\Http\Controllers\Api\ApprovalController::class, 'audience', 'campaign_item_id' => 'campaignItem'],
            'submit_campaign_item_for_approval' => [\App\Http\Controllers\Api\ApprovalController::class, 'submit', 'campaign_item_id' => 'campaignItem'],
            'list_pending_approvals' => [\App\Http\Controllers\Api\ApprovalController::class, 'pending'],
            'approve_campaign_item' => [\App\Http\Controllers\Api\ApprovalController::class, 'approve', 'campaign_item_id' => 'campaignItem'],
            'reject_campaign_item' => [\App\Http\Controllers\Api\ApprovalController::class, 'reject', 'campaign_item_id' => 'campaignItem'],
            'list_team_members' => [\App\Http\Controllers\Api\TeamController::class, 'index'],
            'add_team_member' => [\App\Http\Controllers\Api\TeamController::class, 'store'],
            'update_team_member' => [\App\Http\Controllers\Api\TeamController::class, 'update', 'member_id' => 'member'],
            'remove_team_member' => [\App\Http\Controllers\Api\TeamController::class, 'destroy', 'member_id' => 'member'],

            'list_campaigns' => [\App\Http\Controllers\Api\CampaignController::class, 'index'],
            'get_campaign' => [\App\Http\Controllers\Api\CampaignController::class, 'show', 'campaign_id' => 'campaign'],
            'create_campaign' => [\App\Http\Controllers\Api\CampaignController::class, 'store'],
            'update_campaign' => [\App\Http\Controllers\Api\CampaignController::class, 'update', 'campaign_id' => 'campaign'],
            'delete_campaign' => [\App\Http\Controllers\Api\CampaignController::class, 'destroy', 'campaign_id' => 'campaign'],
            'get_campaign_report' => [\App\Http\Controllers\Api\CampaignController::class, 'report', 'campaign_id' => 'campaign'],

            'list_campaign_items' => [\App\Http\Controllers\Api\CampaignItemController::class, 'index'],
            'get_campaign_item' => [\App\Http\Controllers\Api\CampaignItemController::class, 'show', 'campaign_item_id' => 'campaignItem'],
            'create_campaign_item' => [\App\Http\Controllers\Api\CampaignItemController::class, 'store'],
            'update_campaign_item' => [\App\Http\Controllers\Api\CampaignItemController::class, 'update', 'campaign_item_id' => 'campaignItem'],
            'delete_campaign_item' => [\App\Http\Controllers\Api\CampaignItemController::class, 'destroy', 'campaign_item_id' => 'campaignItem'],
            'generate_test_send' => [\App\Http\Controllers\Api\CampaignItemController::class, 'generateTest', 'campaign_item_id' => 'campaignItem'],
            'launch_campaign' => [\App\Http\Controllers\Api\CampaignItemController::class, 'generateAll', 'campaign_item_id' => 'campaignItem'],

            'list_send_jobs' => [\App\Http\Controllers\Api\WhatsappJobController::class, 'index', 'campaign_item_id' => 'campaignItemId'],
            'retry_send_job' => [\App\Http\Controllers\Api\WhatsappJobController::class, 'retry', 'job_id' => 'id'],
            'bulk_retry_send_jobs' => [\App\Http\Controllers\Api\WhatsappJobController::class, 'bulkRetry'],
            'bulk_delete_send_jobs' => [\App\Http\Controllers\Api\WhatsappJobController::class, 'bulkDelete'],

            'list_instances' => [\App\Http\Controllers\Api\InstanceController::class, 'index'],
            'get_instance' => [\App\Http\Controllers\Api\InstanceController::class, 'show', 'instance_id' => 'instance'],
            'create_instance' => [\App\Http\Controllers\Api\InstanceController::class, 'store'],
            'delete_instance' => [\App\Http\Controllers\Api\InstanceController::class, 'destroy', 'instance_id' => 'instance'],
            'get_instance_qr' => [\App\Http\Controllers\Api\InstanceController::class, 'qr', 'instance_id' => 'instance'],
            'check_instance_connection' => [\App\Http\Controllers\Api\InstanceController::class, 'connection', 'instance_id' => 'instance'],
            'toggle_instance_warmup' => [\App\Http\Controllers\Api\InstanceController::class, 'toggleWarmup', 'instance_id' => 'instance'],
            'sync_instance_contacts' => [\App\Http\Controllers\Api\InstanceController::class, 'sync', 'instance_id' => 'instance'],

            'list_notifications' => [\App\Http\Controllers\Api\NotificationController::class, 'index'],
            'mark_notifications_read' => [\App\Http\Controllers\Api\NotificationController::class, 'markRead'],

            // Admin
            'admin_list_users' => [\App\Http\Controllers\Api\Admin\UserController::class, 'index'],
            'admin_get_user' => [\App\Http\Controllers\Api\Admin\UserController::class, 'show', 'user_id' => 'user'],
            'admin_update_user' => [\App\Http\Controllers\Api\Admin\UserController::class, 'update', 'user_id' => 'user'],
            'admin_delete_user' => [\App\Http\Controllers\Api\Admin\UserController::class, 'destroy', 'user_id' => 'user'],
            'admin_toggle_user_active' => [\App\Http\Controllers\Api\Admin\UserController::class, 'toggleActive', 'user_id' => 'user'],
            'admin_toggle_user_admin' => [\App\Http\Controllers\Api\Admin\UserController::class, 'toggleAdmin', 'user_id' => 'user'],
            'admin_panic_status' => [\App\Http\Controllers\Api\Admin\PanicController::class, 'status'],
            'admin_get_revenue_report' => [\App\Http\Controllers\Api\Admin\RevenueController::class, 'report'],
            'admin_toggle_panic' => [\App\Http\Controllers\Api\Admin\PanicController::class, 'toggle'],
            'admin_clear_send_queue' => [\App\Http\Controllers\Api\Admin\PanicController::class, 'clearQueue'],
            'admin_clear_warmup_queue' => [\App\Http\Controllers\Api\Admin\PanicController::class, 'clearWarmupQueue'],
        ];
    }

    private static function adminTools(): array
    {
        return [
            self::tool('admin_list_users', 'List all users (admin only).', [
                'search' => ['type' => 'string'],
                'page' => ['type' => 'integer'],
                'per_page' => ['type' => 'integer'],
            ]),
            self::tool('admin_get_user', 'Get user details (admin only).', [
                'user_id' => ['type' => 'integer'],
            ], ['user_id']),
            self::tool('admin_update_user', 'Update a user (admin only).', [
                'user_id' => ['type' => 'integer'],
                'name' => ['type' => 'string'],
                'email' => ['type' => 'string'],
                'username' => ['type' => 'string'],
                'password' => ['type' => 'string'],
                'password_confirmation' => ['type' => 'string'],
            ], ['user_id']),
            self::tool('admin_delete_user', 'Delete a user (admin only).', [
                'user_id' => ['type' => 'integer'],
            ], ['user_id']),
            self::tool('admin_toggle_user_active', 'Toggle user active status (admin only).', [
                'user_id' => ['type' => 'integer'],
            ], ['user_id']),
            self::tool('admin_toggle_user_admin', 'Toggle user admin role (admin only).', [
                'user_id' => ['type' => 'integer'],
            ], ['user_id']),
            self::tool('admin_panic_status', 'Get system panic mode status (admin only).'),
            self::tool('admin_get_revenue_report', 'Platform revenue and billing health (admin only): recurring revenue, revenue per month and change, new and canceled subscriptions, overdue invoices by gateway. months=2..24.', ['months' => ['type' => 'integer']]),
            self::tool('admin_toggle_panic', 'Toggle system panic mode - pause/resume sending (admin only).'),
            self::tool('admin_clear_send_queue', 'Clear the send queue (admin only).'),
            self::tool('admin_clear_warmup_queue', 'Clear the warmup queue (admin only).'),
        ];
    }

    private static function tool(string $name, string $description, array $properties = [], array $required = []): array
    {
        $parameters = [
            'type' => 'object',
            'properties' => (object) $properties,
        ];

        if (!empty($required)) {
            $parameters['required'] = $required;
        }

        return [
            'type' => 'function',
            'function' => [
                'name' => $name,
                'description' => $description,
                'parameters' => $parameters,
            ],
        ];
    }
}
