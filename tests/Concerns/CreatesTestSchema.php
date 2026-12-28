<?php

namespace Tests\Concerns;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Minimal in-memory schema for the features under test.
 * The legacy migrations are not used on purpose: several rely on MySQL-only SQL and seed data.
 * The chat migrations are the real ones.
 */
trait CreatesTestSchema
{
    protected function createTestSchema(): void
    {
        Schema::create('password_resets', function (Blueprint $t) {
            $t->string('email')->index();
            $t->string('token');
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('email')->nullable();
            $t->string('username')->nullable();
            $t->string('password')->nullable();
            $t->string('role')->nullable();
            $t->unsignedBigInteger('parent_user_id')->nullable();
            $t->string('team_role', 20)->nullable();
            $t->boolean('active')->default(true);
            $t->boolean('ai_enabled')->default(false);
            $t->string('ai_mode')->default('off');
            $t->string('ai_model')->nullable();
            $t->decimal('ai_temperature', 3, 2)->nullable();
            $t->unsignedInteger('ai_max_tokens')->nullable();
            $t->text('ai_system_prompt')->nullable();
            $t->boolean('ai_business_hours_only')->default(false);
            $t->string('locale', 10)->nullable();
            $t->rememberToken();
            $t->timestamps();
        });

        Schema::create('instances', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('name')->nullable();
            $t->string('instance_name')->unique();
            $t->string('status')->default('disconnected');
            $t->boolean('warmup')->default(false);
            $t->string('channel', 20)->default('whatsapp');
            $t->text('ext_token')->nullable();
            $t->string('ext_secret', 80)->nullable();
            $t->string('ext_id', 120)->nullable();
            $t->string('ext_username', 120)->nullable();
            $t->text('ext_extra')->nullable();
            $t->text('telegram_token')->nullable();
            $t->string('telegram_username', 64)->nullable();
            $t->string('telegram_secret', 64)->nullable();
            $t->text('instagram_token')->nullable();
            $t->string('instagram_id', 40)->nullable();
            $t->string('instagram_username', 64)->nullable();
            $t->text('facebook_token')->nullable();
            $t->string('facebook_page_id', 40)->nullable();
            $t->string('facebook_page_name', 120)->nullable();
            $t->text('tiktok_token')->nullable();
            $t->text('tiktok_refresh_token')->nullable();
            $t->string('tiktok_open_id', 80)->nullable();
            $t->string('tiktok_username', 80)->nullable();
            $t->timestamp('tiktok_token_expires_at')->nullable();
            $t->timestamp('tiktok_refresh_expires_at')->nullable();
            $t->timestamps();
        });

        Schema::create('contacts', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('contact')->nullable();
            $t->string('email')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedInteger('ignore_me')->nullable(); // as in production: null = may be messaged, 1 = opted out
            $t->string('lid')->nullable();
            $t->string('status')->nullable();
            $t->integer('score')->nullable();
            $t->string('profile_url')->nullable();
            $t->unsignedBigInteger('linked_contact_id')->nullable();
            $t->string('deactivated_reason', 40)->nullable();
            $t->timestamp('deactivated_at')->nullable();
            $t->json('score_breakdown')->nullable();
            $t->timestamp('score_updated_at')->nullable();
            $t->boolean('score_locked')->default(false);
            $t->timestamps();
        });

        Schema::create('whatsapp_job', function (Blueprint $t) {
            $t->id();
            $t->string('endpoint')->default('');
            $t->string('status')->default('pendente');
            $t->json('payload')->nullable();
            $t->json('resposta')->nullable();
            $t->string('message_id')->nullable();
            $t->string('evolution_status')->nullable();
            $t->text('erro_mensagem')->nullable();
            $t->unsignedInteger('tentativas')->default(0);
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('contact_id')->nullable();
            $t->unsignedBigInteger('instance_id')->nullable();
            $t->unsignedBigInteger('campaign_id')->nullable();
            $t->unsignedBigInteger('campaign_item_id')->nullable();
            $t->timestamps();
        });

        Schema::create('campaign_item', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->text('text')->nullable();
            $t->string('image')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('campaign_id')->nullable();
            $t->boolean('welcome_enabled')->default(false);
            $t->string('approval_status', 20)->nullable();
            $t->unsignedBigInteger('submitted_by')->nullable();
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->timestamp('approved_at')->nullable();
            $t->text('approval_note')->nullable();
            $t->json('audience')->nullable();
            $t->unsignedInteger('audience_count')->nullable();
            $t->timestamp('launched_at')->nullable();
            $t->timestamps();
        });

        Schema::create('app_settings', function (Blueprint $t) {
            $t->id();
            $t->string('key', 100)->unique();
            $t->text('value')->nullable();
            $t->timestamps();
        });

        Schema::create('campaign', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->timestamps();
        });

        Schema::create('personal_access_tokens', function (Blueprint $t) {
            $t->id();
            $t->morphs('tokenable');
            $t->string('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });

        Schema::create('notifications', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('type');
            $t->morphs('notifiable');
            $t->text('data');
            $t->timestamp('read_at')->nullable();
            $t->timestamps();
        });

        foreach ([
            '2026_10_24_100000_create_chat_tables.php',
            '2026_10_24_120000_add_avatar_cache_to_chats_table.php',
            '2026_10_25_100000_create_billing_tables.php',
            '2026_10_26_100000_create_payment_gateway_tables.php',
            '2026_10_27_100000_add_health_columns_to_instances_table.php',
            '2026_10_28_100000_create_lid_mappings_table.php',
            '2026_10_29_100000_add_chat_signature_to_users_table.php',
            '2026_04_23_100100_create_ai_sessions_table.php',
            '2026_04_23_100200_create_ai_messages_table.php',
            '2026_10_30_100000_create_ai_profiles_table.php',
            '2026_11_02_130000_create_contact_forms_tables.php',
            '2026_11_02_140000_add_email_channel.php',
            '2026_11_04_100000_create_sales_pipeline_tables.php',
            '2026_11_04_120000_create_team_inbox_and_deal_automation.php',
            '2026_11_04_140000_create_tasks_table.php',
            '2026_11_04_160000_add_consent.php',
            '2026_11_05_100000_create_quick_replies_table.php',
            '2026_11_05_120000_create_contact_fields_and_segments.php',
            '2026_11_05_140000_create_automations_tables.php',
            '2026_11_06_100000_create_service_hours.php',
            '2026_11_06_120000_create_products_and_deal_items.php',
            '2026_11_06_140000_create_proposals_table.php',
            '2026_11_06_160000_add_lead_origin.php',
            '2026_11_06_180000_create_duplicate_tools.php',
            '2026_11_07_100000_create_scheduled_messages_table.php',
            '2026_11_07_120000_create_sla_tables.php',
            '2026_11_07_140000_create_csat_tables.php',
            '2026_12_20_100000_csat_triggers_and_alerts.php',
            '2026_12_20_110000_create_portal.php',
            '2026_12_20_120000_create_bot_flows.php',
            '2026_12_20_130000_create_custom_reports.php',
            '2026_12_20_140000_create_referrals.php',
            '2026_11_07_160000_create_follow_up_sequences.php',
            '2026_11_07_180000_create_outbound_webhooks.php',
            '2026_11_07_200000_create_companies.php',
            '2026_11_07_220000_create_stale_deals.php',
            '2026_11_08_100000_add_task_recurrence.php',
            '2026_11_08_120000_create_kb_articles.php',
            '2026_11_08_140000_create_bookings.php',
            '2026_11_09_100000_create_audit_logs.php',
            '2026_11_09_120000_create_typebot_tables.php',
            '2026_11_10_100000_create_lost_reasons.php',
            '2026_11_10_120000_add_contact_lifecycle.php',
            '2026_11_10_140000_add_chat_snooze.php',
            '2026_11_10_160000_create_stage_checklists.php',
            '2026_11_10_180000_create_deal_stage_entries.php',
            '2026_12_12_100000_create_lead_source_costs.php',
            '2026_12_12_110000_create_report_schedules.php',
            '2026_12_14_100000_create_sales_ops_tables.php',
            '2026_12_14_110000_create_accounts_contracts_partners_tables.php',
            '2026_12_14_120000_create_erp_connections.php',
            '2026_12_15_100000_create_calendar_sync_tables.php',
            '2026_12_19_100000_create_push_subscriptions.php',
            '2026_12_19_110000_create_catalog_orders.php',
            '2026_12_20_150000_create_coupons.php',
            '2026_12_20_160000_create_telephony.php',
            '2026_12_21_100000_create_access_profiles.php',
            '2026_12_21_110000_create_multicurrency.php',
            '2026_12_21_120000_create_ab_tests.php',
            '2026_12_21_130000_create_sales_quotas.php',
            '2026_12_21_140000_territories_on_assignment_rules.php',
            '2026_12_22_100000_create_landing_pages.php',
            '2026_12_19_120000_create_receivables.php',
            '2026_12_13_100000_create_summary_and_layout_tables.php',
            '2026_11_10_200000_create_activities.php',
            '2026_11_10_220000_add_contact_birthday.php',
            '2026_11_10_240000_add_deal_renewals.php',
            '2026_11_10_260000_create_deal_followers.php',
            '2026_11_11_100000_create_knowledge_tables.php',
            '2026_11_11_120000_create_insight_reports.php',
            '2026_11_12_100000_create_ai_usage_feedback_schedules.php',
            '2026_11_12_200000_add_whatsapp_to_insight_schedules.php',
            '2026_11_14_100000_add_shared_inbox_to_instances.php',
            '2026_11_15_100000_add_pending_and_human_request_to_chats.php',
            '2026_11_16_100000_add_optout_footer_to_users.php',
            '2026_11_17_100000_add_optout_confirm_to_users.php',
            '2026_11_18_100000_add_billing_currency_to_users.php',
            '2026_11_19_100000_create_copilot_tables.php',
            '2026_11_20_100000_create_copilot_phase_two_tables.php',
            '2026_11_21_100000_add_audio_transcription_and_link_tracking.php',
            '2026_12_03_100000_add_translation_send_time_and_qa.php',
            '2026_12_04_100000_add_urgency_alerts_and_crm_ask.php',
            '2026_12_06_100000_add_sentiment_competitors_digest_and_goals.php',
            '2026_12_07_100000_add_objections.php',
            '2026_12_05_100000_add_payment_proofs_and_call_notes.php',
            '2026_12_19_130000_add_voice_summary.php',
            '2026_11_13_100000_add_webchat_and_saved_views.php',
            '2026_11_05_160000_add_message_sender_and_team_goals.php',
            '2026_12_25_100000_add_crm_suggestions_and_help_center.php',
            '2026_12_26_100000_add_email_marketing_and_ads.php',
            '2026_12_27_100000_add_web_tracking_social_enrichment_ai_visibility.php',
            '2026_12_28_100000_add_stage_fields_stock_assets_loyalty_expenses.php',
            '2026_12_29_100000_add_visits_projects_events_surveys_documents.php',
            '2026_12_30_100000_add_work_orders_time_purchases_playbooks_announcements.php',
            '2026_12_31_100000_add_lead_sla_deal_rooms_polls_comments.php',
        ] as $file) {
            (require database_path('migrations/' . $file))->up();
        }
    }
}
