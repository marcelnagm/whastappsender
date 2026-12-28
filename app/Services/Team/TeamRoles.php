<?php

namespace App\Services\Team;

use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Roles of the people who work for an account (sub-users). The roles follow the model of Meta / Instagram account roles
 * (admin, content creator, moderator, advertiser, analyst) plus the "attendant" of helpdesks such as Chatwoot:
 *
 *   admin     everything except billing and the owner's own profile
 *   approver  reviews campaign messages, chooses the audience (score + channels) and approves / rejects   (~ moderator)
 *   creator   writes campaigns and messages and submits them for approval                                (~ content creator)
 *   sender    launches approved campaigns                                                                (~ advertiser)
 *   agent     answers conversations only                                                                 (helpdesk agent)
 *   analyst   read-only: statistics, ranking, campaign reports                                           (~ analyst)
 *
 * Members are denied by default: a route or tool that is not listed here is closed to them.
 */
final class TeamRoles
{
    public const ADMIN = 'admin';
    public const APPROVER = 'approver';
    public const CREATOR = 'creator';
    public const SENDER = 'sender';
    public const AGENT = 'agent';
    public const ANALYST = 'analyst';

    /** @return array<string,string[]> role => permissions */
    public static function matrix(): array
    {
        return [
            self::ADMIN => ['chat', 'contacts.view', 'contacts.manage', 'campaigns.view', 'campaigns.manage', 'campaigns.approve', 'campaigns.send', 'reports', 'channels', 'ai', 'forms', 'deals', 'tasks', 'automations', 'team'],
            self::APPROVER => ['contacts.view', 'campaigns.view', 'campaigns.approve', 'reports'],
            self::CREATOR => ['contacts.view', 'contacts.manage', 'campaigns.view', 'campaigns.manage', 'forms'],
            self::SENDER => ['contacts.view', 'campaigns.view', 'campaigns.send'],
            self::AGENT => ['chat', 'contacts.view', 'deals', 'tasks'],
            self::ANALYST => ['contacts.view', 'campaigns.view', 'reports'],
        ];
    }

    /** @return string[] */
    public static function roles(): array
    {
        return array_keys(self::matrix());
    }

    public static function valid(?string $role): bool
    {
        if ($role !== null && ($id = self::profileId($role))) {
            return \App\Models\AccessProfile::permsFor($id) !== null;
        }

        return $role !== null && isset(self::matrix()[$role]);
    }

    /** Custom access profiles are stored as team_role "profile:<id>". */
    public static function profileId(?string $role): ?int
    {
        return $role !== null && preg_match('/^profile:(\d{1,9})$/', $role, $m) ? (int) $m[1] : null;
    }

    /** Permissions an account owner may give to a custom profile ("team" is left out so a profile cannot make admins). */
    public static function assignable(): array
    {
        return array_values(array_diff(self::matrix()[self::ADMIN], ['team']));
    }

    /** Label of a role or custom profile. */
    public static function label(?string $role): string
    {
        if ($id = self::profileId($role)) {
            return (string) optional(\App\Models\AccessProfile::find($id))->name ?: (string) $role;
        }

        return self::labels()[$role] ?? (string) $role;
    }

    /** @return array<string,string> role => label (translated) */
    public static function labels(): array
    {
        return [
            self::ADMIN => __('Administrator'),
            self::APPROVER => __('Approver'),
            self::CREATOR => __('Campaign creator'),
            self::SENDER => __('Sender'),
            self::AGENT => __('Attendant'),
            self::ANALYST => __('Analyst'),
        ];
    }

    /** @return array<string,string> role => what it can do (translated) */
    public static function descriptions(): array
    {
        return [
            self::ADMIN => __('Everything except plan, billing and the account owner profile.'),
            self::APPROVER => __('Reviews campaign messages, chooses the audience (score and channels) and approves or rejects.'),
            self::CREATOR => __('Writes campaigns and messages and submits them for approval.'),
            self::SENDER => __('Launches approved campaigns.'),
            self::AGENT => __('Answers conversations only.'),
            self::ANALYST => __('Read-only access to statistics, ranking and reports.'),
        ];
    }

    public static function allows(?string $role, string $permission): bool
    {
        if ($role === null) {
            return false;
        }

        return in_array($permission, self::permissionsFor($role), true);
    }

    // ---- what a request / tool needs ------------------------------------------------------------------------------------

    /** Web route names, first match wins. A list = any of those permissions is enough. */
    private const WEB = [
        ['automations', ['lead-sla.update']],
        ['deals', ['deals.desk', 'deals.comments.store', 'deals.room.save', 'lead-sla.index']],
        ['tasks', ['polls.*']],
        ['contacts.view', ['data-quality.index']],
        ['automations', ['playbooks.store', 'playbooks.destroy']],
        ['team', ['announcements.store', 'announcements.destroy']],
        ['tasks', ['work-orders.*', 'time.*', 'announcements.index', 'announcements.read']],
        ['deals', ['purchasing.*', 'playbooks.index']],
        ['automations', ['projects.templates.store']],
        ['tasks', ['visits.*', 'projects.*']],
        ['forms', ['events.index', 'events.store', 'events.attend', 'surveys.index', 'surveys.store']],
        ['deals', ['documents.index', 'documents.store', 'documents.link', 'documents.destroy']],
        ['automations', ['pipeline.stages.required', 'loyalty.update']],
        ['team', ['expenses.decide']],
        ['deals', ['stock.*', 'expenses.*']],
        ['contacts.view', ['assets.index', 'loyalty.index']],
        ['contacts.manage', ['assets.*', 'loyalty.redeem']],
        ['any', ['dashboard.layout', 'logout.perform', 'logout.legacy', 'notifications.clear', 'pwa.*', 'home.index', 'language.switch', 'saved-views.*', 'account.password.*']],
        ['chat', ['chat.*', 'replies.*', 'kb.search', 'kb.used']],
        ['automations', ['kb.*', 'typebot.*', 'flows.*']],
        ['contacts.view', ['contacts.index', 'contacts.show', 'contacts.photo', 'companies.index', 'companies.show']],
        ['team', ['contacts.clear']],
        ['contacts.manage', ['contacts.*', 'consent.*', 'audience.*', 'companies.*']],
        ['campaigns.view', ['campaigns.index', 'campaigns.show', 'campaigns.report', 'campaign-items.index', 'campaign-items.show', 'campaign-items.logs', 'whatsapp-jobs.index']],
        ['campaigns.send', ['campaign-items.generate', 'campaign-items.generateAll', 'campaign-items.send', 'whatsapp-jobs.*']],
        ['campaigns.manage', ['campaigns.*', 'campaign-items.*']],
        [['campaigns.approve', 'campaigns.send', 'campaigns.manage'], ['approvals.preview']],
        ['campaigns.approve', ['approvals.*']],
        ['deals', ['salesops.*']],
        ['contacts.manage', ['crm-suggestions.*']],
        ['campaigns.view', ['email-campaigns.index']],
        ['campaigns.send', ['email-campaigns.send', 'email-campaigns.cancel']],
        ['campaigns.manage', ['email-campaigns.*']],
        ['automations', ['ads.*', 'ai-visibility.*', 'visitors.update']],
        ['contacts.view', ['visitors.index']],
        ['campaigns.view', ['social.index']],
        ['campaigns.send', ['social.*']],
        ['automations', ['reports.schedules.*', 'cold-leads.draft', 'summary-settings.update']],
        ['reports', ['custom-reports.*', 'stats.*', 'team-report.index', 'reports.*', 'weekly-review.*']],
        ['forms', ['forms.*']],
        ['deals', ['pipeline.*', 'proposals.*']],
        ['tasks', ['tasks.*']],
        ['automations', ['automations.*', 'sequences.*', 'copilot.index', 'copilot.update', 'copilot.tools*', 'copilot.approve', 'copilot.reject']],
        ['channels', ['telegram.*', 'messengers.*', 'tiktok.*', 'facebook.*', 'email.*', 'webchat.*', 'instagram.*', 'instances.*', 'whatsapp.*']],
        ['ai', ['ai.*']],
        ['team', ['team.*', 'team-report.*', 'hours.*', 'sla.*', 'csat.*', 'webhooks-out.*', 'bookings.*', 'audit.*', 'exports.*', 'export.*']],
    ];

    /** API paths (after "api/v1/"), by method kind: R = read, W = write. First match wins. */
    private const API = [
        ['deals', ['lead-sla'], 'R'],
        ['automations', ['lead-sla']],
        ['deals', ['deals/*/room', 'deals/*/comments']],
        ['tasks', ['meeting-polls', 'meeting-polls/*']],
        ['contacts.view', ['data-quality'], 'R'],
        ['tasks', ['announcements'], 'R'],
        ['tasks', ['announcements/*/read']],
        ['team', ['announcements', 'announcements/*']],
        ['deals', ['playbooks'], 'R'],
        ['automations', ['playbooks', 'playbooks/*']],
        ['tasks', ['work-orders', 'work-orders/*', 'time-entries']],
        ['deals', ['purchasing', 'suppliers', 'purchase-orders', 'purchase-orders/*']],
        ['automations', ['project-templates', 'project-templates/*']],
        ['tasks', ['visits', 'visits/*', 'projects', 'project-steps/*']],
        ['forms', ['events', 'events/*', 'event-registrations/*', 'surveys', 'surveys/*']],
        ['deals', ['shared-documents', 'shared-documents/*']],
        ['automations', ['pipeline-stages/*/required-fields']],
        ['team', ['expenses/*/decide']],
        ['deals', ['stock', 'stock/*', 'expenses']],
        ['contacts.view', ['assets', 'loyalty'], 'R'],
        ['automations', ['loyalty']],
        ['contacts.manage', ['assets', 'assets/*', 'loyalty/redeem']],
        ['any', ['push', 'push/*', 'auth/me', 'auth/permissions', 'auth/logout', 'notifications*', 'dashboard/overview', 'dashboard/layout']],
        ['chat', ['conversations*']],
        ['contacts.manage', ['crm-suggestions', 'crm-suggestions/*']],
        ['campaigns.view', ['email-campaigns', 'email-campaigns/*'], 'R'],
        ['campaigns.send', ['email-campaigns/*/send', 'email-campaigns/*/cancel']],
        ['campaigns.manage', ['email-campaigns']],
        ['automations', ['ads', 'ads/*', 'ai-visibility', 'ai-visibility/*']],
        ['automations', ['web-tracking']],
        ['contacts.view', ['web-visitors', 'web-visitors/*'], 'R'],
        ['campaigns.view', ['social-posts'], 'R'],
        ['campaigns.send', ['social-posts', 'social-posts/*']],
        ['contacts.manage', ['companies/*/enrich']],
        ['automations', ['kb/*', 'help-center', 'salesops/tickets/*/article']],
        ['forms', ['landing-pages', 'landing-pages/*']],
        ['chat', ['copilot/conversations*', 'copilot/translate', 'copilot/briefing', 'copilot/next-offer', 'copilot/urgent*', 'copilot/calls']],
        ['any', ['salesops/calendar']],
        ['contacts.view', ['salesops/companies/*/tree', 'salesops/objects', 'salesops/objects/*/records'], 'R'],
        ['contacts.manage', ['salesops/contacts/*/buying-role', 'salesops/objects/*/records', 'salesops/records/*']],
        ['deals', ['salesops/tickets', 'salesops/tickets/*', 'salesops/price', 'salesops/discount-policy'], 'R'],
        ['deals', ['salesops/tickets', 'salesops/tickets/*', 'salesops/discount-approvals']],
        ['automations', ['salesops*', 'erp', 'erp/*']],
        ['reports', ['quotas', 'quotas/attainment'], 'R'],
        ['automations', ['quotas', 'quotas/*']],
        ['automations', ['copilot/goals', 'copilot/goals/*', 'copilot/digest', 'analytics/source-costs', 'analytics/schedules', 'analytics/schedules/*'], 'W'],
        ['reports', ['copilot/roi*', 'copilot/coaching', 'copilot/outcomes*', 'copilot/links/stats', 'copilot/qa', 'copilot/send-time', 'copilot/ask', 'copilot/sentiment', 'copilot/competitors', 'copilot/objections', 'copilot/deals/forecast', 'copilot/digest', 'copilot/forecast', 'copilot/goals', 'analytics/*']],
        ['automations', ['copilot*']],
        ['contacts.manage', ['contacts/*/consent', 'contacts/*/data', 'contacts/*/erase']],
        ['reports', ['custom-reports', 'custom-reports/*']],
        ['automations', ['telephony']],
        ['contacts.view', ['calls', 'calls/dial/*'], 'R'],
        ['contacts.manage', ['calls']],
        ['deals', ['coupons/check', 'deals/*/coupon']],
        ['automations', ['coupons', 'coupons/*']],
        ['deals', ['referrals', 'referrals/*'], 'R'],
        ['deals', ['referrals/links', 'referrals/*']],
        ['automations', ['referrals/settings']],
        ['team', ['audit-log', 'survey', 'survey/*']],
        ['contacts.manage', ['portal/links', 'portal/revoke']],
        ['automations', ['portal', 'flows', 'flows/*']],
        ['contacts.view', ['contacts/ranking', 'contacts/*/channels'], 'R'],
        ['contacts.view', ['contacts', 'contacts/*'], 'R'],
        ['contacts.manage', ['contacts*']],
        ['campaigns.send', ['ab-tests/*/start', 'ab-tests/*/winner', 'ab-tests/*/cancel']],
        ['campaigns.view', ['ab-tests', 'ab-tests/*'], 'R'],
        ['campaigns.manage', ['ab-tests']],
        ['campaigns.send', ['campaign-items/*/generate-all', 'campaign-items/*/generate-test', 'whatsapp-jobs*']],
        [['campaigns.approve', 'campaigns.send', 'campaigns.manage'], ['campaign-items/*/audience']],
        ['campaigns.approve', ['campaign-items/*/approve', 'campaign-items/*/reject', 'approvals*']],
        ['campaigns.manage', ['campaign-items/*/submit']],
        ['campaigns.view', ['campaigns*', 'campaign-items*'], 'R'],
        ['campaigns.manage', ['campaigns*', 'campaign-items*']],
        ['reports', ['dashboard', 'channels/stats'], 'R'],
        ['channels', ['channels*', 'instances*']],
        ['deals', ['payments/charges', 'payments/charges/*']],
        ['deals', ['currencies', 'currencies/convert', 'currencies/rates/*'], 'R'],
        ['deals', ['deals/*/currency']],
        ['automations', ['currencies', 'currencies/*']],
        ['automations', ['payments', 'payments/*']],
        ['deals', ['catalog/orders', 'catalog/orders/*', 'catalog/link']],
        ['automations', ['catalog', 'catalog/*']],
        ['team', ['team*', 'access-profiles*', 'webhooks', 'webhooks/*']],
        ['any', ['tools*']], // each tool is checked against the role by ToolDispatcher
    ];

    /** MCP tool => permission. Not listed = denied for members. */
    private const TOOLS = [
        'tasks' => ['list_meeting_polls', 'create_meeting_poll', 'choose_meeting_time', 'list_work_orders', 'create_work_order', 'update_work_order', 'get_time_report', 'add_time_entry', 'list_announcements', 'mark_announcement_read', 'list_visits', 'plan_visit', 'check_in_visit', 'check_out_visit', 'list_projects', 'start_project', 'toggle_project_step', ],
        'forms' => ['list_events', 'create_event', 'mark_event_attendance', 'list_surveys', 'create_survey', 'list_landing_pages', 'create_landing_page', 'update_landing_page', 'delete_landing_page', 'get_landing_stats'],
        'any' => ['get_push_status', 'register_push_subscription', 'remove_push_subscription', 'send_test_push', 'get_calendar_feed', 'get_dashboard_overview', 'get_dashboard_layout', 'set_dashboard_layout', 'list_notifications', 'mark_notifications_read', 'get_my_permissions'],
        'chat' => ['list_conversations', 'get_conversation_messages', 'send_conversation_message', 'mark_conversation_read', 'pause_conversation_ai', 'summarize_conversation', 'send_catalog', 'create_chat_cart', 'transcribe_audio', 'summarize_voice_note', 'send_voice_reply', 'translate_message', 'translate_text', 'score_conversation', 'get_customer_briefing', 'list_urgent_conversations', 'resolve_urgent_alert', 'read_payment_proof', 'summarize_call', 'list_call_notes', 'analyze_sentiment', 'suggest_objection_reply', 'get_next_offer', 'suggest_reply', 'suggest_assignee', 'assign_chat_smart'],
        'contacts.view' => ['get_data_quality', 'list_assets', 'get_loyalty', 'list_calls', 'get_call_link', 'get_account_tree', 'list_custom_objects', 'list_custom_records', 'list_contacts', 'get_contact', 'get_contact_ranking', 'get_contact_channels'],
        'contacts.manage' => ['save_asset', 'delete_asset', 'redeem_points', 'enrich_company', 'list_web_visitors', 'get_web_visitor', 'suggest_crm_updates', 'list_crm_suggestions', 'apply_crm_suggestion', 'reject_crm_suggestion', 'log_call', 'create_portal_link', 'revoke_portal_links', 'get_contact_consent', 'record_contact_consent', 'export_contact_data', 'erase_contact_data', 'set_buying_role', 'create_custom_record', 'update_custom_record', 'delete_custom_record', 'create_contact', 'update_contact', 'delete_contact', 'bulk_delete_contacts', 'bulk_update_contact_status', 'sync_contact_photo', 'rescore_contact', 'link_contacts', 'unlink_contact', 'check_unresponsive_contacts'],
        'team' => ['publish_announcement', 'delete_announcement', 'decide_expense', 'list_audit_log', 'get_survey_settings', 'update_survey_settings', 'get_survey_stats', 'list_survey_responses', 'send_survey', 'list_webhooks', 'list_webhook_events', 'create_webhook', 'update_webhook', 'delete_webhook', 'test_webhook', 'list_webhook_deliveries', 'redeliver_webhook', 'clear_contacts', 'list_access_profiles', 'create_access_profile', 'update_access_profile', 'delete_access_profile', 'list_team_members', 'add_team_member', 'update_team_member', 'remove_team_member'],
        'deals' => ['get_lead_response', 'get_deal_room', 'save_deal_room', 'list_deal_comments', 'add_deal_comment', 'get_purchasing', 'add_supplier', 'create_purchase_order', 'receive_purchase_order', 'cancel_purchase_order', 'list_playbooks', 'list_shared_documents', 'create_document_link', 'delete_shared_document', 'list_stock', 'adjust_stock', 'list_expenses', 'add_expense', 'get_currency_settings', 'convert_currency', 'set_deal_currency', 'check_coupon', 'apply_coupon_to_deal', 'list_referrals', 'update_referral', 'get_referral_ranking', 'create_referral_link', 'create_charge', 'list_charges', 'get_charge', 'send_charge', 'cancel_charge', 'list_orders', 'update_order', 'create_catalog_link', 'list_tickets', 'create_ticket', 'get_ticket', 'update_ticket', 'add_ticket_comment', 'get_ticket_stats', 'get_price', 'get_discount_policy', 'request_discount_approval', 'list_discount_approvals'],
        'automations' => ['update_lead_response', 'save_playbook', 'delete_playbook', 'save_project_template', 'set_stage_required_fields', 'update_loyalty_settings', 'get_web_tracking', 'update_web_tracking', 'get_ai_visibility', 'update_ai_visibility', 'run_ai_visibility', 'get_ads_settings', 'update_ads_settings', 'list_ad_leads', 'send_ad_conversions', 'export_google_conversions', 'list_kb_articles', 'create_kb_article', 'update_kb_article', 'delete_kb_article', 'get_help_center', 'update_help_center', 'draft_article_from_ticket', 'get_territory_coverage', 'apply_assignment_rules', 'set_sales_quota', 'delete_sales_quota', 'set_base_currency', 'set_exchange_rate', 'revalue_open_deals', 'get_telephony_settings', 'update_telephony_settings', 'list_coupons', 'create_coupon', 'update_coupon', 'delete_coupon', 'get_referral_settings', 'update_referral_settings', 'list_flows', 'get_flow', 'create_flow', 'update_flow', 'delete_flow', 'run_flow', 'get_portal_settings', 'update_portal_settings', 'get_payment_account', 'connect_payment_account', 'disconnect_payment_account', 'get_catalog_settings', 'update_catalog_settings', 'list_calendar_connections', 'get_calendar_connect_url', 'update_calendar_connection', 'disconnect_calendar', 'sync_calendar', 'get_erp_connection', 'connect_erp', 'disconnect_erp', 'sync_erp', 'push_deal_to_erp', 'set_company_parent', 'list_contracts', 'create_contract', 'get_contract', 'send_contract', 'cancel_contract', 'define_custom_object', 'delete_custom_object', 'list_field_permissions', 'set_field_permission', 'list_partners', 'create_partner', 'update_partner', 'list_partner_registrations', 'approve_partner_registration', 'reject_partner_registration', 'list_commissions', 'pay_commission', 'get_commission_settings', 'set_commission_settings', 'list_assignment_rules', 'create_assignment_rule', 'update_assignment_rule', 'delete_assignment_rule', 'run_lead_reassignment', 'list_price_lists', 'create_price_list', 'set_price_list_item', 'delete_price_list', 'assign_price_list', 'set_discount_policy', 'decide_discount_approval', 'get_copilot_settings', 'update_copilot_settings', 'list_copilot_drafts', 'approve_copilot_draft', 'reject_copilot_draft', 'run_copilot_followup', 'get_lead_scores', 'get_churn_risk', 'refresh_churn_risk',
            'get_payment_settings', 'update_payment_settings', 'list_payment_reminders', 'run_payment_reminders', 'mark_renewal_paid', 'confirm_order_payment',
            'get_identity_suggestions', 'link_identities', 'auto_link_identities', 'get_privacy_settings', 'update_privacy_settings', 'get_ai_disclosure_log', 'run_data_retention',
            'coach_agent', 'list_industry_packs', 'apply_industry_pack', 'create_tracked_link', 'list_payment_proofs', 'review_payment_proof', 'generate_digest', 'draft_cold_lead_replies', 'get_summary_settings', 'update_summary_settings', 'send_daily_summary_now', 'set_source_cost', 'create_report_schedule', 'delete_report_schedule', 'set_sales_goal', 'delete_sales_goal', 'list_inactive_customers', 'draft_reengagement'],
        'campaigns.view' => ['list_social_posts', 'list_email_campaigns', 'get_email_campaign', 'list_ab_tests', 'get_ab_test', 'list_campaigns', 'get_campaign', 'get_campaign_report', 'list_campaign_items', 'get_campaign_item', 'list_send_jobs'],
        'campaigns.manage' => ['create_email_campaign', 'create_ab_test', 'create_campaign', 'update_campaign', 'delete_campaign', 'create_campaign_item', 'update_campaign_item', 'delete_campaign_item', 'submit_campaign_item_for_approval'],
        'campaigns.send' => ['schedule_social_post', 'cancel_social_post', 'send_email_campaign', 'cancel_email_campaign', 'start_ab_test', 'send_ab_winner', 'cancel_ab_test', 'generate_test_send', 'launch_campaign', 'retry_send_job', 'bulk_retry_send_jobs', 'bulk_delete_send_jobs'],
        'campaigns.approve' => ['approve_campaign_item', 'reject_campaign_item', 'list_pending_approvals'],
        'any-audience' => ['preview_campaign_audience'],
        'reports' => ['get_quota_attainment', 'list_sales_quotas', 'list_custom_reports', 'run_custom_report', 'save_custom_report', 'run_saved_report', 'delete_custom_report', 'get_dashboard', 'get_channel_stats', 'get_campaign_roi', 'get_coaching', 'get_outcome_usage', 'get_link_stats', 'get_quality_report', 'get_best_send_time', 'ask_crm', 'get_sentiment_report', 'get_competitor_report', 'get_digest', 'get_revenue_forecast', 'get_sales_goals', 'get_objection_report', 'get_deal_close_forecast', 'get_pipeline_velocity', 'get_stage_funnel', 'get_customer_ltv', 'get_lead_sources', 'get_peak_hours', 'get_response_leaderboard', 'get_agent_workload', 'list_proposal_followups', 'get_cohort_retention', 'get_revenue_concentration', 'get_ai_resolution', 'get_seller_ranking', 'get_sales_cycle', 'get_lost_reasons', 'list_cold_leads', 'get_contact_base_health', 'get_best_send_window', 'get_send_health', 'get_campaign_performance', 'compare_report', 'get_weekly_review', 'export_report', 'list_report_schedules', 'get_message_effectiveness', 'get_top_products', 'get_stage_bottlenecks', 'get_source_roi', 'list_source_costs', 'get_conversation_topics', 'get_stage_forecast', 'get_repurchase_report', 'get_service_quality'],
        'channels' => ['list_instances', 'get_instance', 'create_instance', 'delete_instance', 'get_instance_qr', 'check_instance_connection', 'toggle_instance_warmup', 'sync_instance_contacts',
            'list_channels', 'connect_telegram_bot', 'connect_messenger_channel', 'sync_messenger_channel', 'get_messenger_connect_url', 'connect_instagram_account', 'connect_facebook_page', 'connect_email_account', 'get_tiktok_connect_url', 'renew_channel_connection', 'remove_channel_account'],
    ];

    /** @return string|string[]|null  'any' | permission | any-of list | null (denied) */
    public static function requiredFor(Request $request): string|array|null
    {
        $route = $request->route();
        $name = $route ? $route->getName() : null;

        if ($name) {
            foreach (self::WEB as [$perm, $patterns]) {
                if (Str::is($patterns, $name)) {
                    return $perm;
                }
            }
        }

        $path = trim($request->path(), '/');
        if (str_starts_with($path, 'api/v1/')) {
            return self::requiredForApiPath(substr($path, 7), $request->isMethodSafe());
        }

        return null;
    }

    /** What an API path (after "api/v1/") needs; $safe = a read (GET/HEAD) rather than a write. */
    public static function requiredForApiPath(string $path, bool $safe = true): string|array|null
    {
        $path = trim($path, '/');
        $kind = $safe ? 'R' : 'W';
        foreach (self::API as $row) {
            [$perm, $patterns] = $row;
            if (isset($row[2]) && $row[2] !== $kind) {
                continue;
            }
            if (Str::is($patterns, $path)) {
                return $perm;
            }
        }

        return null;
    }

    /** What a web route (by name) needs. */
    public static function requiredForRouteName(string $name): string|array|null
    {
        foreach (self::WEB as [$perm, $patterns]) {
            if (Str::is($patterns, $name)) {
                return $perm;
            }
        }

        return null;
    }

    /** Permissions a role holds; null = the account owner, who holds all of them. */
    public static function permissionsFor(?string $role): array
    {
        if ($role === null) {
            return self::matrix()[self::ADMIN];
        }
        if ($id = self::profileId($role)) {
            return array_values(array_intersect(\App\Models\AccessProfile::permsFor($id) ?? [], self::assignable()));
        }

        return self::matrix()[$role] ?? [];
    }

    /** Whether a role (null = owner) may use a requirement as returned by the requiredFor* methods. null = closed to members. */
    public static function satisfies(?string $role, string|array|null $required): bool
    {
        if ($role === null || $required === 'any') {
            return true;
        }
        foreach ((array) $required as $p) {
            if (self::allows($role, $p)) {
                return true;
            }
        }

        return false;
    }

    /** Routes and tools that only the account owner (or a platform admin) may use, and never a team member: billing, own profile and tokens, user administration. */
    public const OWNER_ONLY_WEB = ['billing.*', 'profile.*', 'users.*', 'admin.*', 'panic.*'];
    public const OWNER_ONLY_API = ['auth/tokens*', 'profile', 'admin/*'];
    public const OWNER_ONLY_TOOLS = ['get_profile', 'update_profile', 'admin_*'];

    /** @return string|string[]|null */
    public static function requiredForTool(string $tool): string|array|null
    {
        foreach (self::TOOLS as $perm => $tools) {
            if (in_array($tool, $tools, true)) {
                return $perm === 'any-audience' ? ['campaigns.approve', 'campaigns.send', 'campaigns.manage'] : $perm;
            }
        }

        return null;
    }
}
