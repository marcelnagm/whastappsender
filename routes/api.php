<?php

use App\Http\Controllers\Api\Admin\PanicController as AdminPanicController;
use App\Http\Controllers\Api\Admin\UserController as AdminUserController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ApprovalController as ApiApprovalController;
use App\Http\Controllers\Api\CampaignController;
use App\Http\Controllers\Api\TeamController as ApiTeamController;
use App\Http\Controllers\Api\ChannelController;
use App\Http\Controllers\Api\ConversationController;
use App\Http\Controllers\Api\CampaignItemController;
use App\Http\Controllers\Api\ContactController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\InstanceController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\ToolsController;
use App\Http\Controllers\Api\WhatsappJobController;
use App\Http\Controllers\WebhookController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| REST API + Tool Call Chain for AI agents.
| Authenticate with: POST /api/v1/auth/login → Bearer token
|
*/

Route::post('/webhook/whatsapp', [WebhookController::class, 'receive']);
Route::get('/webhooks/facebook', [\App\Http\Controllers\FacebookWebhookController::class, 'verify'])->name('webhooks.facebook.verify');
Route::post('/webhooks/facebook', [\App\Http\Controllers\FacebookWebhookController::class, 'receive'])->name('webhooks.facebook');
Route::match(['get', 'post'], '/webhooks/ads/meta/{key}', [\App\Http\Controllers\AdsWebhookController::class, 'meta'])->middleware('throttle:payment-webhooks')->name('webhooks.ads.meta');
Route::post('/webhooks/ads/google/{key}', [\App\Http\Controllers\AdsWebhookController::class, 'google'])->middleware('throttle:payment-webhooks')->name('webhooks.ads.google');
Route::post('/webhooks/tiktok', [\App\Http\Controllers\TikTokWebhookController::class, 'receive'])->name('webhooks.tiktok');
Route::get('/webhooks/instagram', [\App\Http\Controllers\InstagramWebhookController::class, 'verify'])->name('webhooks.instagram.verify');
Route::post('/webhooks/instagram', [\App\Http\Controllers\InstagramWebhookController::class, 'receive'])->name('webhooks.instagram');
Route::match(['get', 'post'], '/webhooks/messenger/{driver}/{instance}', [\App\Http\Controllers\MessengerWebhookController::class, 'receive'])->whereIn('driver', \App\Services\Messengers\Messengers::KEYS)->whereNumber('instance')->name('webhooks.messenger');
Route::post('/webhooks/telegram/{instance}', [\App\Http\Controllers\TelegramWebhookController::class, 'receive'])->whereNumber('instance')->name('webhooks.telegram');
Route::post('/webhooks/receivables/{user}', [\App\Http\Controllers\ReceivablesWebhookController::class, 'receive'])->whereNumber('user')->middleware('throttle:payment-webhooks')->name('webhooks.receivables');
Route::post('/webhooks/telephony/{user}', [\App\Http\Controllers\TelephonyWebhookController::class, 'receive'])->whereNumber('user')->middleware('throttle:payment-webhooks')->name('webhooks.telephony');
Route::post('/webhooks/mercadopago', [\App\Http\Controllers\MercadoPagoWebhookController::class, 'receive'])->middleware('throttle:payment-webhooks')->name('webhooks.mercadopago');
// Asaas / Efí (appends /pix to the registered URL) / AbacatePay
Route::match(['get', 'post'], '/webhooks/{provider}/{path?}', [\App\Http\Controllers\GatewayWebhookController::class, 'receive'])
    ->where('provider', implode('|', array_diff(\App\Models\PaymentGateway::PROVIDERS, [\App\Models\PaymentGateway::MERCADOPAGO])))->where('path', '.*')->middleware('throttle:payment-webhooks')->name('webhooks.gateway');

// Public contact form endpoints (used by the embeddable script on the owner's website; no login)
Route::prefix('public/forms')->group(function () {
    $pf = \App\Http\Controllers\PublicFormController::class;
    Route::get('/{key}', [$pf, 'definition'])->where('key', '[a-z0-9]+');
    Route::post('/{key}', [$pf, 'submit'])->where('key', '[a-z0-9]+')->middleware('throttle:forms');
});

// Website chat widget (the embeddable script on the owner's site talks to these; the widget key is the address)
Route::prefix('public/webchat')->group(function () {
    $pw = \App\Http\Controllers\PublicWebchatController::class;
    Route::get('/{key}', [$pw, 'definition'])->where('key', '[a-z0-9-]+');
    Route::get('/{key}/messages', [$pw, 'messages'])->where('key', '[a-z0-9-]+')->middleware('throttle:120,1');
    Route::post('/{key}/messages', [$pw, 'send'])->where('key', '[a-z0-9-]+')->middleware('throttle:webchat');
});

// Typebot flows call this (HTTP Request block) to hand the conversation to a person; the signed address is the credential
Route::post('/public/typebot/handoff/{chat}/{sig}', [\App\Http\Controllers\TypebotController::class, 'handoff'])->whereNumber('chat')->where('sig', '[a-f0-9]{32}')->middleware('throttle:30,1')->name('typebot.handoff');

Route::post('/public/partner/registrations', [\App\Http\Controllers\Api\PartnersController::class, 'registerPublic'])->middleware('throttle:30,1');

Route::prefix('v1')->group(function () {
    Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:login');

    Route::middleware(['auth:sanctum', 'api.active', 'subscription.writable', 'plan.feature:api_access'])->group(function () {
        // Auth
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::get('/auth/permissions', [AuthController::class, 'permissions']);
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::get('/auth/tokens', [AuthController::class, 'tokens']);
        Route::post('/auth/tokens', [AuthController::class, 'createToken']);
        Route::delete('/auth/tokens/{tokenId}', [AuthController::class, 'revokeToken']);

        // Dashboard & Profile
        Route::get('/dashboard', [DashboardController::class, 'index']);
        Route::get('/dashboard/overview', [DashboardController::class, 'overview']);
        Route::get('/dashboard/layout', [DashboardController::class, 'layout']);
        Route::put('/dashboard/layout', [DashboardController::class, 'setLayout']);
        Route::get('/copilot/summary-settings', [DashboardController::class, 'summarySettings']);
        Route::put('/copilot/summary-settings', [DashboardController::class, 'updateSummarySettings']);
        Route::post('/copilot/summary-settings/send-now', [DashboardController::class, 'sendSummaryNow']);
        Route::get('/profile', [ProfileController::class, 'show']);
        Route::put('/profile', [ProfileController::class, 'update']);

        // Contacts
        Route::get('/contacts', [ContactController::class, 'index']);
        Route::post('/contacts', [ContactController::class, 'store']);
        Route::get('/contacts/ranking', [ContactController::class, 'ranking']);
        Route::post('/contacts/import', [ContactController::class, 'import']);
        Route::delete('/contacts', [ContactController::class, 'clean']);
        Route::post('/contacts/bulk-delete', [ContactController::class, 'bulkDelete']);
        Route::post('/contacts/bulk-status', [ContactController::class, 'bulkStatus']);
        Route::post('/contacts/check-unresponsive', [ContactController::class, 'checkUnresponsive']);
        Route::get('/contacts/{contact}', [ContactController::class, 'show']);
        Route::put('/contacts/{contact}', [ContactController::class, 'update']);
        Route::delete('/contacts/{contact}', [ContactController::class, 'destroy']);
        Route::get('/contacts/{contact}/channels', [ContactController::class, 'channels']);
        Route::get('/contacts/{contact}/consent', [\App\Http\Controllers\Api\PrivacyController::class, 'consent'])->whereNumber('contact');
        Route::post('/contacts/{contact}/consent', [\App\Http\Controllers\Api\PrivacyController::class, 'recordConsent'])->whereNumber('contact');
        Route::get('/contacts/{contact}/data', [\App\Http\Controllers\Api\PrivacyController::class, 'export'])->whereNumber('contact');
        Route::post('/contacts/{contact}/erase', [\App\Http\Controllers\Api\PrivacyController::class, 'erase'])->whereNumber('contact');
        Route::get('/landing-pages', [\App\Http\Controllers\Api\LandingPagesController::class, 'index']);
        Route::post('/landing-pages', [\App\Http\Controllers\Api\LandingPagesController::class, 'store']);
        Route::get('/landing-pages/{id}', [\App\Http\Controllers\Api\LandingPagesController::class, 'show'])->whereNumber('id');
        Route::put('/landing-pages/{id}', [\App\Http\Controllers\Api\LandingPagesController::class, 'update'])->whereNumber('id');
        Route::delete('/landing-pages/{id}', [\App\Http\Controllers\Api\LandingPagesController::class, 'destroy'])->whereNumber('id');
        Route::get('/landing-pages/{id}/stats', [\App\Http\Controllers\Api\LandingPagesController::class, 'stats'])->whereNumber('id');
        Route::get('/quotas', [\App\Http\Controllers\Api\QuotasController::class, 'index']);
        Route::get('/quotas/attainment', [\App\Http\Controllers\Api\QuotasController::class, 'attainment']);
        Route::put('/quotas', [\App\Http\Controllers\Api\QuotasController::class, 'set']);
        Route::delete('/quotas/{id}', [\App\Http\Controllers\Api\QuotasController::class, 'destroy'])->whereNumber('id');
        Route::get('/ab-tests', [\App\Http\Controllers\Api\AbTestsController::class, 'index']);
        Route::post('/ab-tests', [\App\Http\Controllers\Api\AbTestsController::class, 'store']);
        Route::get('/ab-tests/{id}', [\App\Http\Controllers\Api\AbTestsController::class, 'show'])->whereNumber('id');
        Route::post('/ab-tests/{id}/start', [\App\Http\Controllers\Api\AbTestsController::class, 'start'])->whereNumber('id');
        Route::post('/ab-tests/{id}/winner', [\App\Http\Controllers\Api\AbTestsController::class, 'winner'])->whereNumber('id');
        Route::post('/ab-tests/{id}/cancel', [\App\Http\Controllers\Api\AbTestsController::class, 'cancel'])->whereNumber('id');
        Route::get('/currencies', [\App\Http\Controllers\Api\CurrencyController::class, 'show']);
        Route::put('/currencies/base', [\App\Http\Controllers\Api\CurrencyController::class, 'setBase']);
        Route::post('/currencies/rates', [\App\Http\Controllers\Api\CurrencyController::class, 'setRate']);
        Route::get('/currencies/rates/{currency}', [\App\Http\Controllers\Api\CurrencyController::class, 'history'])->where('currency', '[A-Za-z]{3}');
        Route::get('/currencies/convert', [\App\Http\Controllers\Api\CurrencyController::class, 'convert']);
        Route::post('/currencies/revalue', [\App\Http\Controllers\Api\CurrencyController::class, 'revalue']);
        Route::put('/deals/{deal}/currency', [\App\Http\Controllers\Api\CurrencyController::class, 'dealCurrency'])->whereNumber('deal');
        Route::get('/telephony', [\App\Http\Controllers\Api\CallsController::class, 'settings']);
        Route::put('/telephony', [\App\Http\Controllers\Api\CallsController::class, 'updateSettings']);
        Route::get('/calls', [\App\Http\Controllers\Api\CallsController::class, 'index']);
        Route::post('/calls', [\App\Http\Controllers\Api\CallsController::class, 'store']);
        Route::get('/calls/dial/{contact}', [\App\Http\Controllers\Api\CallsController::class, 'dial'])->whereNumber('contact');
        Route::get('/coupons', [\App\Http\Controllers\Api\CouponController::class, 'index']);
        Route::post('/coupons', [\App\Http\Controllers\Api\CouponController::class, 'store']);
        Route::post('/coupons/check', [\App\Http\Controllers\Api\CouponController::class, 'check']);
        Route::put('/coupons/{coupon}', [\App\Http\Controllers\Api\CouponController::class, 'update'])->whereNumber('coupon');
        Route::delete('/coupons/{coupon}', [\App\Http\Controllers\Api\CouponController::class, 'destroy'])->whereNumber('coupon');
        Route::post('/deals/{deal}/coupon', [\App\Http\Controllers\Api\CouponController::class, 'apply'])->whereNumber('deal');
        Route::get('/referrals/settings', [\App\Http\Controllers\Api\ReferralController::class, 'settings']);
        Route::put('/referrals/settings', [\App\Http\Controllers\Api\ReferralController::class, 'updateSettings']);
        Route::post('/referrals/links', [\App\Http\Controllers\Api\ReferralController::class, 'link']);
        Route::get('/referrals/ranking', [\App\Http\Controllers\Api\ReferralController::class, 'ranking']);
        Route::get('/referrals', [\App\Http\Controllers\Api\ReferralController::class, 'index']);
        Route::put('/referrals/{referral}', [\App\Http\Controllers\Api\ReferralController::class, 'update'])->whereNumber('referral');
        Route::get('/custom-reports', [\App\Http\Controllers\Api\CustomReportsController::class, 'index']);
        Route::post('/custom-reports/preview', [\App\Http\Controllers\Api\CustomReportsController::class, 'preview']);
        Route::post('/custom-reports', [\App\Http\Controllers\Api\CustomReportsController::class, 'store']);
        Route::put('/custom-reports/{report}', [\App\Http\Controllers\Api\CustomReportsController::class, 'update'])->whereNumber('report');
        Route::delete('/custom-reports/{report}', [\App\Http\Controllers\Api\CustomReportsController::class, 'destroy'])->whereNumber('report');
        Route::get('/custom-reports/{report}/run', [\App\Http\Controllers\Api\CustomReportsController::class, 'run'])->whereNumber('report');
        Route::get('/flows', [\App\Http\Controllers\Api\FlowController::class, 'index']);
        Route::post('/flows', [\App\Http\Controllers\Api\FlowController::class, 'store']);
        Route::get('/flows/{flow}', [\App\Http\Controllers\Api\FlowController::class, 'show'])->whereNumber('flow');
        Route::put('/flows/{flow}', [\App\Http\Controllers\Api\FlowController::class, 'update'])->whereNumber('flow');
        Route::delete('/flows/{flow}', [\App\Http\Controllers\Api\FlowController::class, 'destroy'])->whereNumber('flow');
        Route::post('/flows/{flow}/run/{chat}', [\App\Http\Controllers\Api\FlowController::class, 'run'])->whereNumber('flow')->whereNumber('chat');
        Route::get('/portal', [\App\Http\Controllers\Api\PortalController::class, 'settings']);
        Route::put('/portal', [\App\Http\Controllers\Api\PortalController::class, 'updateSettings']);
        Route::post('/portal/links', [\App\Http\Controllers\Api\PortalController::class, 'createLink']);
        Route::post('/portal/revoke', [\App\Http\Controllers\Api\PortalController::class, 'revoke']);
        Route::get('/survey', [\App\Http\Controllers\Api\SurveyController::class, 'settings']);
        Route::put('/survey', [\App\Http\Controllers\Api\SurveyController::class, 'update']);
        Route::get('/survey/stats', [\App\Http\Controllers\Api\SurveyController::class, 'stats']);
        Route::get('/survey/responses', [\App\Http\Controllers\Api\SurveyController::class, 'responses']);
        Route::post('/survey/send/{chat}', [\App\Http\Controllers\Api\SurveyController::class, 'send'])->whereNumber('chat');
        Route::get('/audit-log', [\App\Http\Controllers\Api\PrivacyController::class, 'audit']);
        Route::post('/contacts/{contact}/link', [ContactController::class, 'link']);
        Route::post('/contacts/{contact}/unlink', [ContactController::class, 'unlink']);
        Route::post('/contacts/{contact}/rescore', [ContactController::class, 'rescore']);
        Route::post('/contacts/{contact}/sync-photo', [ContactController::class, 'syncPhoto']);

        // Campaigns
        Route::get('/campaigns', [CampaignController::class, 'index']);
        Route::post('/campaigns', [CampaignController::class, 'store']);
        Route::get('/campaigns/{campaign}', [CampaignController::class, 'show']);
        Route::put('/campaigns/{campaign}', [CampaignController::class, 'update']);
        Route::delete('/campaigns/{campaign}', [CampaignController::class, 'destroy']);
        Route::get('/campaigns/{campaign}/report', [CampaignController::class, 'report']);

        // Campaign Items
        Route::get('/campaign-items', [CampaignItemController::class, 'index']);
        Route::post('/campaign-items', [CampaignItemController::class, 'store']);
        Route::get('/campaign-items/{campaignItem}', [CampaignItemController::class, 'show']);
        Route::put('/campaign-items/{campaignItem}', [CampaignItemController::class, 'update']);
        Route::delete('/campaign-items/{campaignItem}', [CampaignItemController::class, 'destroy']);
        Route::post('/campaign-items/{campaignItem}/generate-test', [CampaignItemController::class, 'generateTest']);
        Route::post('/campaign-items/{campaignItem}/generate-all', [CampaignItemController::class, 'generateAll']);
        Route::get('/approvals', [ApiApprovalController::class, 'pending']);
        Route::post('/campaign-items/{campaignItem}/audience', [ApiApprovalController::class, 'audience']);
        Route::post('/campaign-items/{campaignItem}/submit', [ApiApprovalController::class, 'submit']);
        Route::post('/campaign-items/{campaignItem}/approve', [ApiApprovalController::class, 'approve']);
        Route::post('/campaign-items/{campaignItem}/reject', [ApiApprovalController::class, 'reject']);
        Route::get('/campaign-items/{campaignItemId}/jobs', [WhatsappJobController::class, 'index']);

        // WhatsApp Jobs
        Route::post('/whatsapp-jobs/{id}/retry', [WhatsappJobController::class, 'retry']);
        Route::post('/whatsapp-jobs/bulk-retry', [WhatsappJobController::class, 'bulkRetry']);
        Route::post('/whatsapp-jobs/bulk-delete', [WhatsappJobController::class, 'bulkDelete']);

        // Instances
        Route::get('/instances', [InstanceController::class, 'index']);
        Route::post('/instances', [InstanceController::class, 'store']);
        Route::get('/instances/{instance}', [InstanceController::class, 'show']);
        Route::delete('/instances/{instance}', [InstanceController::class, 'destroy']);
        Route::get('/instances/{instance}/qr', [InstanceController::class, 'qr']);
        Route::get('/instances/{instance}/connection', [InstanceController::class, 'connection']);
        Route::post('/instances/{instance}/warmup', [InstanceController::class, 'toggleWarmup']);
        Route::post('/instances/{instance}/sync', [InstanceController::class, 'sync']);

        // Channels (Telegram / Instagram / TikTok) and their statistics
        Route::get('/channels', [ChannelController::class, 'index']);
        Route::get('/channels/stats', [ChannelController::class, 'stats']);
        Route::post('/channels/telegram', [ChannelController::class, 'connectTelegram']);
        Route::post('/channels/messenger/{channel}', [ChannelController::class, 'connectMessenger'])->whereIn('channel', \App\Services\Messengers\Messengers::KEYS);
        Route::post('/channels/messenger/{channel}/connect-url', [ChannelController::class, 'messengerConnectUrl'])->whereIn('channel', ['allegro', 'zalo'])->middleware('throttle:10,1');
        Route::post('/channels/instagram', [ChannelController::class, 'connectInstagram']);
        Route::post('/channels/facebook', [ChannelController::class, 'connectFacebook']);
        Route::post('/channels/email', [ChannelController::class, 'connectEmail']);
        Route::get('/channels/tiktok/url', [ChannelController::class, 'tiktokUrl']);
        Route::post('/channels/{instance}/sync', [ChannelController::class, 'sync']);
        Route::post('/channels/{instance}/renew', [ChannelController::class, 'renew']);
        Route::delete('/channels/{instance}', [ChannelController::class, 'destroy']);

        // Sales copilot (also MCP tools): guard-rails, drafts to approve, hottest leads, churn risk, conversation summary
        Route::get('/copilot/settings', [\App\Http\Controllers\Api\CopilotController::class, 'settings']);
        Route::put('/copilot/settings', [\App\Http\Controllers\Api\CopilotController::class, 'updateSettings']);
        Route::get('/copilot/drafts', [\App\Http\Controllers\Api\CopilotController::class, 'drafts']);
        Route::post('/copilot/drafts/{action}/approve', [\App\Http\Controllers\Api\CopilotController::class, 'approve'])->whereNumber('action');
        Route::post('/copilot/drafts/{action}/reject', [\App\Http\Controllers\Api\CopilotController::class, 'reject'])->whereNumber('action');
        Route::post('/copilot/run', [\App\Http\Controllers\Api\CopilotController::class, 'run']);
        Route::get('/copilot/leads', [\App\Http\Controllers\Api\CopilotController::class, 'leads']);
        Route::get('/copilot/churn', [\App\Http\Controllers\Api\CopilotController::class, 'churn']);
        Route::post('/copilot/churn/{contact}/refresh', [\App\Http\Controllers\Api\CopilotController::class, 'refreshChurn']);
        Route::get('/copilot/conversations/{chat}/summary', [\App\Http\Controllers\Api\CopilotController::class, 'summary']);

        // Copilot, phase two (also MCP tools): reminders, checkout in the chat, identities, privacy, return, coaching, packs, outcomes
        Route::get('/copilot/payments/settings', [\App\Http\Controllers\Api\GrowthController::class, 'paymentSettings']);
        Route::put('/copilot/payments/settings', [\App\Http\Controllers\Api\GrowthController::class, 'updatePaymentSettings']);
        Route::get('/copilot/payments/reminders', [\App\Http\Controllers\Api\GrowthController::class, 'reminders']);
        Route::post('/copilot/payments/reminders/run', [\App\Http\Controllers\Api\GrowthController::class, 'runReminders']);
        Route::post('/copilot/payments/{deal}/paid', [\App\Http\Controllers\Api\GrowthController::class, 'markPaid'])->whereNumber('deal');
        Route::post('/copilot/conversations/{chat}/catalog', [\App\Http\Controllers\Api\GrowthController::class, 'sendCatalog']);
        Route::post('/copilot/conversations/{chat}/cart', [\App\Http\Controllers\Api\GrowthController::class, 'cart']);
        Route::post('/copilot/orders/{deal}/confirm', [\App\Http\Controllers\Api\GrowthController::class, 'confirmOrder'])->whereNumber('deal');
        Route::get('/copilot/identity/suggestions', [\App\Http\Controllers\Api\GrowthController::class, 'identitySuggestions']);
        Route::post('/copilot/identity/link', [\App\Http\Controllers\Api\GrowthController::class, 'linkIdentities']);
        Route::post('/copilot/identity/auto', [\App\Http\Controllers\Api\GrowthController::class, 'autoLinkIdentities']);
        Route::get('/copilot/privacy/settings', [\App\Http\Controllers\Api\GrowthController::class, 'privacySettings']);
        Route::put('/copilot/privacy/settings', [\App\Http\Controllers\Api\GrowthController::class, 'updatePrivacySettings']);
        Route::get('/copilot/privacy/ai-log', [\App\Http\Controllers\Api\GrowthController::class, 'aiDisclosure']);
        Route::post('/copilot/privacy/retention', [\App\Http\Controllers\Api\GrowthController::class, 'retention']);
        Route::get('/copilot/roi', [\App\Http\Controllers\Api\GrowthController::class, 'roi']);
        Route::get('/copilot/coaching', [\App\Http\Controllers\Api\GrowthController::class, 'coaching']);
        Route::post('/copilot/coaching/{agent}', [\App\Http\Controllers\Api\GrowthController::class, 'coach'])->whereNumber('agent');
        Route::get('/copilot/packs', [\App\Http\Controllers\Api\GrowthController::class, 'packs']);
        Route::post('/copilot/packs/{key}', [\App\Http\Controllers\Api\GrowthController::class, 'applyPack'])->where('key', '[a-z]+');
        Route::post('/copilot/conversations/{chat}/messages/{message}/voice-summary', [\App\Http\Controllers\Api\GrowthController::class, 'voiceSummary'])->whereNumber('message');
        Route::post('/copilot/conversations/{chat}/voice-reply', [\App\Http\Controllers\Api\GrowthController::class, 'voiceReply']);
        Route::post('/copilot/conversations/{chat}/messages/{message}/transcribe', [\App\Http\Controllers\Api\GrowthController::class, 'transcribe'])->whereNumber('message');
        Route::post('/copilot/links', [\App\Http\Controllers\Api\GrowthController::class, 'createLink']);
        Route::get('/copilot/links/stats', [\App\Http\Controllers\Api\GrowthController::class, 'linkStats']);
        Route::post('/copilot/conversations/{chat}/messages/{message}/translate', [\App\Http\Controllers\Api\GrowthController::class, 'translate'])->whereNumber('message');
        Route::post('/copilot/translate', [\App\Http\Controllers\Api\GrowthController::class, 'translateText']);
        Route::get('/copilot/send-time', [\App\Http\Controllers\Api\GrowthController::class, 'sendTime']);
        Route::post('/copilot/conversations/{chat}/qa', [\App\Http\Controllers\Api\GrowthController::class, 'qaScore']);
        Route::get('/copilot/qa', [\App\Http\Controllers\Api\GrowthController::class, 'qaReport']);
        Route::get('/copilot/briefing', [\App\Http\Controllers\Api\GrowthController::class, 'briefing']);
        Route::post('/copilot/conversations/{chat}/sentiment', [\App\Http\Controllers\Api\GrowthController::class, 'sentiment']);
        Route::get('/copilot/sentiment', [\App\Http\Controllers\Api\GrowthController::class, 'sentimentReport']);
        Route::get('/copilot/competitors', [\App\Http\Controllers\Api\GrowthController::class, 'competitors']);
        Route::get('/copilot/digest', [\App\Http\Controllers\Api\GrowthController::class, 'digest']);
        Route::post('/copilot/digest', [\App\Http\Controllers\Api\GrowthController::class, 'digest']);
        Route::get('/copilot/next-offer', [\App\Http\Controllers\Api\GrowthController::class, 'nextOffer']);
        Route::post('/copilot/conversations/{chat}/suggest-reply', [\App\Http\Controllers\Api\GrowthController::class, 'suggestReply']);
        Route::get('/copilot/conversations/{chat}/assignee', [\App\Http\Controllers\Api\GrowthController::class, 'suggestAssignee']);
        Route::post('/copilot/conversations/{chat}/assign-smart', [\App\Http\Controllers\Api\GrowthController::class, 'assignSmart']);
        Route::get('/copilot/inactive', [\App\Http\Controllers\Api\GrowthController::class, 'inactive']);
        Route::post('/copilot/cold-leads/draft', [\App\Http\Controllers\Api\GrowthController::class, 'draftColdReplies']);
        Route::post('/copilot/reengage', [\App\Http\Controllers\Api\GrowthController::class, 'reengage']);
        Route::get('/copilot/objections', [\App\Http\Controllers\Api\GrowthController::class, 'objections']);
        Route::post('/copilot/conversations/{chat}/objection-reply', [\App\Http\Controllers\Api\GrowthController::class, 'objectionReply']);
        Route::get('/copilot/deals/forecast', [\App\Http\Controllers\Api\GrowthController::class, 'closeForecast']);
        Route::get('/analytics/velocity', [\App\Http\Controllers\Api\AnalyticsController::class, 'velocity']);
        Route::get('/analytics/funnel', [\App\Http\Controllers\Api\AnalyticsController::class, 'funnel']);
        Route::get('/analytics/ltv', [\App\Http\Controllers\Api\AnalyticsController::class, 'ltv']);
        Route::get('/analytics/sources', [\App\Http\Controllers\Api\AnalyticsController::class, 'sources']);
        Route::get('/analytics/peak-hours', [\App\Http\Controllers\Api\AnalyticsController::class, 'peakHours']);
        Route::get('/analytics/response-times', [\App\Http\Controllers\Api\AnalyticsController::class, 'responseTimes']);
        Route::get('/analytics/workload', [\App\Http\Controllers\Api\AnalyticsController::class, 'workload']);
        Route::get('/analytics/proposals/followups', [\App\Http\Controllers\Api\AnalyticsController::class, 'proposalFollowups']);
        Route::get('/analytics/cohorts', [\App\Http\Controllers\Api\AnalyticsController::class, 'cohorts']);
        Route::get('/analytics/concentration', [\App\Http\Controllers\Api\AnalyticsController::class, 'concentration']);
        Route::get('/analytics/ai-resolution', [\App\Http\Controllers\Api\AnalyticsController::class, 'aiResolution']);
        Route::get('/analytics/sellers', [\App\Http\Controllers\Api\AnalyticsController::class, 'sellerRanking']);
        Route::get('/analytics/sales-cycle', [\App\Http\Controllers\Api\AnalyticsController::class, 'salesCycle']);
        Route::get('/analytics/lost-reasons', [\App\Http\Controllers\Api\AnalyticsController::class, 'lostReasons']);
        Route::get('/analytics/cold-leads', [\App\Http\Controllers\Api\AnalyticsController::class, 'coldLeads']);
        Route::get('/analytics/contact-base', [\App\Http\Controllers\Api\AnalyticsController::class, 'contactBase']);
        Route::get('/analytics/send-window', [\App\Http\Controllers\Api\AnalyticsController::class, 'sendWindow']);
        Route::get('/analytics/send-health', [\App\Http\Controllers\Api\AnalyticsController::class, 'sendHealth']);
        Route::get('/analytics/campaigns', [\App\Http\Controllers\Api\AnalyticsController::class, 'campaignPerformance']);
        Route::get('/analytics/compare', [\App\Http\Controllers\Api\AnalyticsController::class, 'compare']);
        Route::get('/analytics/export', [\App\Http\Controllers\Api\AnalyticsController::class, 'exportFile']);
        Route::get('/analytics/export/json', [\App\Http\Controllers\Api\AnalyticsController::class, 'exportJson']);
        // sales operations: assignment rules, price lists, discount approvals, tickets
        Route::get('/salesops/assignment-rules', [\App\Http\Controllers\Api\SalesOpsController::class, 'rules']);
        Route::post('/salesops/assignment-rules', [\App\Http\Controllers\Api\SalesOpsController::class, 'createRule']);
        Route::put('/salesops/assignment-rules/{rule}', [\App\Http\Controllers\Api\SalesOpsController::class, 'updateRule'])->whereNumber('rule');
        Route::delete('/salesops/assignment-rules/{rule}', [\App\Http\Controllers\Api\SalesOpsController::class, 'deleteRule'])->whereNumber('rule');
        Route::get('/salesops/assignment-rules/coverage', [\App\Http\Controllers\Api\SalesOpsController::class, 'territoryCoverage']);
        Route::post('/salesops/assignment-rules/apply', [\App\Http\Controllers\Api\SalesOpsController::class, 'applyRules']);
        Route::post('/salesops/assignment-rules/run', [\App\Http\Controllers\Api\SalesOpsController::class, 'reassignNow']);
        Route::get('/salesops/price-lists', [\App\Http\Controllers\Api\SalesOpsController::class, 'priceLists']);
        Route::post('/salesops/price-lists', [\App\Http\Controllers\Api\SalesOpsController::class, 'createPriceList']);
        Route::put('/salesops/price-lists/{list}/items', [\App\Http\Controllers\Api\SalesOpsController::class, 'setPriceItem'])->whereNumber('list');
        Route::delete('/salesops/price-lists/{list}', [\App\Http\Controllers\Api\SalesOpsController::class, 'deletePriceList'])->whereNumber('list');
        Route::put('/salesops/contacts/{contact}/price-list', [\App\Http\Controllers\Api\SalesOpsController::class, 'assignPriceList'])->whereNumber('contact');
        Route::get('/salesops/price', [\App\Http\Controllers\Api\SalesOpsController::class, 'price']);
        Route::get('/salesops/discount-policy', [\App\Http\Controllers\Api\SalesOpsController::class, 'discountPolicy']);
        Route::put('/salesops/discount-policy', [\App\Http\Controllers\Api\SalesOpsController::class, 'setDiscountPolicy']);
        Route::get('/salesops/discount-approvals', [\App\Http\Controllers\Api\SalesOpsController::class, 'approvals']);
        Route::post('/salesops/discount-approvals', [\App\Http\Controllers\Api\SalesOpsController::class, 'requestApproval']);
        Route::post('/salesops/discount-approvals/{approval}/decide', [\App\Http\Controllers\Api\SalesOpsController::class, 'decideApproval'])->whereNumber('approval');
        Route::get('/salesops/tickets', [\App\Http\Controllers\Api\SalesOpsController::class, 'tickets']);
        Route::post('/salesops/tickets', [\App\Http\Controllers\Api\SalesOpsController::class, 'createTicket']);
        Route::get('/salesops/tickets/stats', [\App\Http\Controllers\Api\SalesOpsController::class, 'ticketStats']);
        Route::get('/salesops/tickets/{ticket}', [\App\Http\Controllers\Api\SalesOpsController::class, 'ticket'])->whereNumber('ticket');
        Route::put('/salesops/tickets/{ticket}', [\App\Http\Controllers\Api\SalesOpsController::class, 'updateTicket'])->whereNumber('ticket');
        Route::post('/salesops/tickets/{ticket}/comments', [\App\Http\Controllers\Api\SalesOpsController::class, 'commentTicket'])->whereNumber('ticket');
        // accounts, contracts, custom objects, calendar, partners and commissions
        Route::get('/salesops/companies/{company}/tree', [\App\Http\Controllers\Api\AccountsController::class, 'companyTree'])->whereNumber('company');
        Route::put('/salesops/companies/{company}/parent', [\App\Http\Controllers\Api\AccountsController::class, 'setCompanyParent'])->whereNumber('company');
        Route::put('/salesops/contacts/{contact}/buying-role', [\App\Http\Controllers\Api\AccountsController::class, 'setBuyingRole'])->whereNumber('contact');
        Route::get('/salesops/contracts', [\App\Http\Controllers\Api\AccountsController::class, 'contracts']);
        Route::post('/salesops/contracts', [\App\Http\Controllers\Api\AccountsController::class, 'createContract']);
        Route::get('/salesops/contracts/{contract}', [\App\Http\Controllers\Api\AccountsController::class, 'contract'])->whereNumber('contract');
        Route::post('/salesops/contracts/{contract}/send', [\App\Http\Controllers\Api\AccountsController::class, 'sendContract'])->whereNumber('contract');
        Route::post('/salesops/contracts/{contract}/cancel', [\App\Http\Controllers\Api\AccountsController::class, 'cancelContract'])->whereNumber('contract');
        Route::get('/salesops/objects', [\App\Http\Controllers\Api\AccountsController::class, 'objects']);
        Route::put('/salesops/objects', [\App\Http\Controllers\Api\AccountsController::class, 'defineObject']);
        Route::delete('/salesops/objects/{key}', [\App\Http\Controllers\Api\AccountsController::class, 'deleteObject']);
        Route::get('/salesops/objects/{key}/records', [\App\Http\Controllers\Api\AccountsController::class, 'records']);
        Route::post('/salesops/objects/{key}/records', [\App\Http\Controllers\Api\AccountsController::class, 'createRecord']);
        Route::put('/salesops/records/{record}', [\App\Http\Controllers\Api\AccountsController::class, 'updateRecord'])->whereNumber('record');
        Route::delete('/salesops/records/{record}', [\App\Http\Controllers\Api\AccountsController::class, 'deleteRecord'])->whereNumber('record');
        Route::get('/salesops/field-permissions', [\App\Http\Controllers\Api\AccountsController::class, 'fieldPermissions']);
        Route::put('/salesops/field-permissions', [\App\Http\Controllers\Api\AccountsController::class, 'setFieldPermission']);
        Route::get('/salesops/calendar', [\App\Http\Controllers\Api\AccountsController::class, 'calendarFeed']);
        Route::get('/payments/account', [\App\Http\Controllers\Api\ReceivablesController::class, 'account']);
        Route::post('/payments/account', [\App\Http\Controllers\Api\ReceivablesController::class, 'connect']);
        Route::delete('/payments/account', [\App\Http\Controllers\Api\ReceivablesController::class, 'disconnect']);
        Route::get('/payments/charges', [\App\Http\Controllers\Api\ReceivablesController::class, 'charges']);
        Route::post('/payments/charges', [\App\Http\Controllers\Api\ReceivablesController::class, 'create']);
        Route::get('/payments/charges/{charge}', [\App\Http\Controllers\Api\ReceivablesController::class, 'show'])->whereNumber('charge');
        Route::post('/payments/charges/{charge}/send', [\App\Http\Controllers\Api\ReceivablesController::class, 'send'])->whereNumber('charge');
        Route::post('/payments/charges/{charge}/cancel', [\App\Http\Controllers\Api\ReceivablesController::class, 'cancel'])->whereNumber('charge');
        Route::get('/catalog', [\App\Http\Controllers\Api\CatalogController::class, 'settings']);
        Route::put('/catalog', [\App\Http\Controllers\Api\CatalogController::class, 'updateSettings']);
        Route::post('/catalog/link', [\App\Http\Controllers\Api\CatalogController::class, 'link']);
        Route::get('/catalog/orders', [\App\Http\Controllers\Api\CatalogController::class, 'orders']);
        Route::put('/catalog/orders/{order}', [\App\Http\Controllers\Api\CatalogController::class, 'updateOrder'])->whereNumber('order');
        Route::get('/push', [\App\Http\Controllers\Api\PushController::class, 'status']);
        Route::post('/push/subscriptions', [\App\Http\Controllers\Api\PushController::class, 'subscribe']);
        Route::delete('/push/subscriptions', [\App\Http\Controllers\Api\PushController::class, 'unsubscribe']);
        Route::post('/push/test', [\App\Http\Controllers\Api\PushController::class, 'test']);
        Route::get('/webhooks', [\App\Http\Controllers\Api\WebhooksController::class, 'index']);
        Route::get('/webhooks/events', [\App\Http\Controllers\Api\WebhooksController::class, 'events']);
        Route::post('/webhooks', [\App\Http\Controllers\Api\WebhooksController::class, 'store']);
        Route::post('/webhooks/deliveries/{delivery}/redeliver', [\App\Http\Controllers\Api\WebhooksController::class, 'redeliver'])->whereNumber('delivery');
        Route::get('/webhooks/{webhook}', [\App\Http\Controllers\Api\WebhooksController::class, 'show'])->whereNumber('webhook');
        Route::put('/webhooks/{webhook}', [\App\Http\Controllers\Api\WebhooksController::class, 'update'])->whereNumber('webhook');
        Route::delete('/webhooks/{webhook}', [\App\Http\Controllers\Api\WebhooksController::class, 'destroy'])->whereNumber('webhook');
        Route::post('/webhooks/{webhook}/test', [\App\Http\Controllers\Api\WebhooksController::class, 'test'])->whereNumber('webhook');
        Route::get('/webhooks/{webhook}/deliveries', [\App\Http\Controllers\Api\WebhooksController::class, 'deliveries'])->whereNumber('webhook');
        Route::get('/salesops/calendar-sync', [\App\Http\Controllers\Api\CalendarSyncController::class, 'connections']);
        Route::get('/salesops/calendar-sync/{provider}/connect', [\App\Http\Controllers\Api\CalendarSyncController::class, 'connectUrl'])->where('provider', 'google|microsoft');
        Route::put('/salesops/calendar-sync/{provider}', [\App\Http\Controllers\Api\CalendarSyncController::class, 'update'])->where('provider', 'google|microsoft');
        Route::delete('/salesops/calendar-sync/{provider}', [\App\Http\Controllers\Api\CalendarSyncController::class, 'disconnect'])->where('provider', 'google|microsoft');
        Route::post('/salesops/calendar-sync/run', [\App\Http\Controllers\Api\CalendarSyncController::class, 'sync']);
        Route::get('/erp', [\App\Http\Controllers\Api\ErpController::class, 'show']);
        Route::post('/erp/connect', [\App\Http\Controllers\Api\ErpController::class, 'connect']);
        Route::delete('/erp', [\App\Http\Controllers\Api\ErpController::class, 'disconnect']);
        Route::post('/erp/sync', [\App\Http\Controllers\Api\ErpController::class, 'sync']);
        Route::post('/erp/deals/{deal}/push', [\App\Http\Controllers\Api\ErpController::class, 'pushDeal'])->whereNumber('deal');
        Route::get('/salesops/partners', [\App\Http\Controllers\Api\PartnersController::class, 'partners']);
        Route::post('/salesops/partners', [\App\Http\Controllers\Api\PartnersController::class, 'createPartner']);
        Route::put('/salesops/partners/{partner}', [\App\Http\Controllers\Api\PartnersController::class, 'updatePartner'])->whereNumber('partner');
        Route::get('/salesops/partner-registrations', [\App\Http\Controllers\Api\PartnersController::class, 'registrations']);
        Route::post('/salesops/partner-registrations/{registration}/approve', [\App\Http\Controllers\Api\PartnersController::class, 'approveRegistration'])->whereNumber('registration');
        Route::post('/salesops/partner-registrations/{registration}/reject', [\App\Http\Controllers\Api\PartnersController::class, 'rejectRegistration'])->whereNumber('registration');
        Route::get('/salesops/commissions', [\App\Http\Controllers\Api\PartnersController::class, 'commissions']);
        Route::post('/salesops/commissions/{commission}/pay', [\App\Http\Controllers\Api\PartnersController::class, 'payCommission'])->whereNumber('commission');
        Route::get('/salesops/commission-settings', [\App\Http\Controllers\Api\PartnersController::class, 'commissionSettings']);
        Route::put('/salesops/commission-settings', [\App\Http\Controllers\Api\PartnersController::class, 'setCommissionSettings']);
        Route::get('/analytics/schedules', [\App\Http\Controllers\Api\AnalyticsController::class, 'schedules']);
        Route::post('/analytics/schedules', [\App\Http\Controllers\Api\AnalyticsController::class, 'createSchedule']);
        Route::delete('/analytics/schedules/{schedule}', [\App\Http\Controllers\Api\AnalyticsController::class, 'deleteSchedule']);
        Route::get('/analytics/weekly-review', [\App\Http\Controllers\Api\AnalyticsController::class, 'weeklyReview']);
        Route::get('/analytics/messages', [\App\Http\Controllers\Api\AnalyticsController::class, 'messageEffectiveness']);
        Route::get('/analytics/products', [\App\Http\Controllers\Api\AnalyticsController::class, 'topProducts']);
        Route::get('/analytics/bottlenecks', [\App\Http\Controllers\Api\AnalyticsController::class, 'stageBottlenecks']);
        Route::get('/analytics/source-roi', [\App\Http\Controllers\Api\AnalyticsController::class, 'sourceRoi']);
        Route::get('/analytics/source-costs', [\App\Http\Controllers\Api\AnalyticsController::class, 'sourceCosts']);
        Route::put('/analytics/source-costs', [\App\Http\Controllers\Api\AnalyticsController::class, 'setSourceCost']);
        Route::get('/analytics/topics', [\App\Http\Controllers\Api\AnalyticsController::class, 'topics']);
        Route::get('/analytics/stage-forecast', [\App\Http\Controllers\Api\AnalyticsController::class, 'stageForecast']);
        Route::get('/analytics/repurchase', [\App\Http\Controllers\Api\AnalyticsController::class, 'repurchase']);
        Route::get('/analytics/service-quality', [\App\Http\Controllers\Api\AnalyticsController::class, 'serviceQuality']);
        Route::get('/copilot/forecast', [\App\Http\Controllers\Api\GrowthController::class, 'forecast']);
        Route::get('/copilot/goals', [\App\Http\Controllers\Api\GrowthController::class, 'goals']);
        Route::post('/copilot/goals', [\App\Http\Controllers\Api\GrowthController::class, 'setGoal']);
        Route::delete('/copilot/goals/{goal}', [\App\Http\Controllers\Api\GrowthController::class, 'deleteGoal'])->whereNumber('goal');
        Route::get('/copilot/urgent', [\App\Http\Controllers\Api\GrowthController::class, 'urgent']);
        Route::post('/copilot/urgent/{alert}/handle', [\App\Http\Controllers\Api\GrowthController::class, 'handleUrgent'])->whereNumber('alert');
        Route::post('/copilot/ask', [\App\Http\Controllers\Api\GrowthController::class, 'ask'])->middleware('throttle:20,1');
        Route::post('/copilot/conversations/{chat}/messages/{message}/proof', [\App\Http\Controllers\Api\GrowthController::class, 'readProof'])->whereNumber('message');
        Route::get('/copilot/proofs', [\App\Http\Controllers\Api\GrowthController::class, 'proofs']);
        Route::post('/copilot/proofs/{proof}/review', [\App\Http\Controllers\Api\GrowthController::class, 'reviewProof'])->whereNumber('proof');
        Route::post('/copilot/calls', [\App\Http\Controllers\Api\GrowthController::class, 'summarizeCall'])->middleware('throttle:20,1');
        Route::get('/copilot/calls', [\App\Http\Controllers\Api\GrowthController::class, 'calls']);
        Route::get('/copilot/outcomes', [\App\Http\Controllers\Api\GrowthController::class, 'outcomes']);

        // Website visitors, social posts, enrichment and AI visibility
        $gt = \App\Http\Controllers\Api\GrowthToolsController::class;
        Route::get('/web-tracking', [$gt, 'tracker']);
        Route::put('/web-tracking', [$gt, 'updateTracker']);
        Route::get('/web-visitors', [$gt, 'visitors']);
        Route::get('/web-visitors/{visitor}', [$gt, 'visitor'])->whereNumber('visitor');
        Route::get('/social-posts', [$gt, 'posts']);
        Route::post('/social-posts', [$gt, 'schedulePost']);
        Route::post('/social-posts/{post}/cancel', [$gt, 'cancelPost'])->whereNumber('post');
        Route::post('/companies/{company}/enrich', [$gt, 'enrich'])->whereNumber('company')->middleware('throttle:20,1');
        Route::get('/ai-visibility', [$gt, 'visibility']);
        Route::put('/ai-visibility', [$gt, 'updateVisibility']);
        Route::post('/ai-visibility/run', [$gt, 'runVisibility'])->middleware('throttle:6,1');

        // Required stage fields, stock, customer assets, loyalty and expenses
        $op = \App\Http\Controllers\Api\OperationsController::class;
        Route::put('/pipeline-stages/{stage}/required-fields', [$op, 'stageFields'])->whereNumber('stage');
        Route::get('/stock', [$op, 'stock']);
        Route::post('/stock/{product}', [$op, 'adjustStock'])->whereNumber('product');
        Route::get('/assets', [$op, 'assets']);
        Route::post('/assets', [$op, 'saveAsset']);
        Route::put('/assets/{asset}', [$op, 'saveAsset'])->whereNumber('asset');
        Route::delete('/assets/{asset}', [$op, 'deleteAsset'])->whereNumber('asset');
        Route::get('/loyalty', [$op, 'loyalty']);
        Route::put('/loyalty', [$op, 'updateLoyalty']);
        Route::post('/loyalty/redeem', [$op, 'redeem']);
        Route::get('/expenses', [$op, 'expenses']);
        Route::post('/expenses', [$op, 'addExpense']);
        Route::post('/expenses/{expense}/decide', [$op, 'decideExpense'])->whereNumber('expense');

        // Visits, projects, events, surveys and documents
        $en = \App\Http\Controllers\Api\EngagementController::class;
        Route::get('/visits', [$en, 'visits']);
        Route::post('/visits', [$en, 'planVisit']);
        Route::post('/visits/{visit}/check-in', [$en, 'checkIn'])->whereNumber('visit');
        Route::post('/visits/{visit}/check-out', [$en, 'checkOut'])->whereNumber('visit');
        Route::get('/projects', [$en, 'projects']);
        Route::post('/projects', [$en, 'startProject']);
        Route::post('/project-templates', [$en, 'saveTemplate']);
        Route::put('/project-templates/{template}', [$en, 'saveTemplate'])->whereNumber('template');
        Route::post('/project-steps/{task}/toggle', [$en, 'toggleStep'])->whereNumber('task');
        Route::get('/events', [$en, 'events']);
        Route::post('/events', [$en, 'saveEvent']);
        Route::put('/events/{event}', [$en, 'saveEvent'])->whereNumber('event');
        Route::post('/event-registrations/{registration}/attendance', [$en, 'attend'])->whereNumber('registration');
        Route::get('/surveys', [$en, 'surveys']);
        Route::post('/surveys', [$en, 'saveSurvey']);
        Route::put('/surveys/{survey}', [$en, 'saveSurvey'])->whereNumber('survey');
        Route::get('/shared-documents', [$en, 'documents']);
        Route::post('/shared-documents', [$en, 'upload'])->middleware('throttle:30,1');
        Route::post('/shared-documents/{document}/links', [$en, 'documentLink'])->whereNumber('document');
        Route::delete('/shared-documents/{document}', [$en, 'deleteDocument'])->whereNumber('document');

        // Work orders, time tracking, purchasing, playbooks and announcements
        $tw = \App\Http\Controllers\Api\TeamWorkController::class;
        Route::get('/work-orders', [$tw, 'workOrders']);
        Route::post('/work-orders', [$tw, 'saveWorkOrder']);
        Route::put('/work-orders/{order}', [$tw, 'saveWorkOrder'])->whereNumber('order');
        Route::get('/time-entries', [$tw, 'time']);
        Route::post('/time-entries', [$tw, 'addTime']);
        Route::get('/purchasing', [$tw, 'purchasing']);
        Route::post('/suppliers', [$tw, 'addSupplier']);
        Route::post('/purchase-orders', [$tw, 'order']);
        Route::post('/purchase-orders/{order}/receive', [$tw, 'receive'])->whereNumber('order');
        Route::post('/purchase-orders/{order}/cancel', [$tw, 'cancelOrder'])->whereNumber('order');
        Route::get('/playbooks', [$tw, 'playbooks']);
        Route::post('/playbooks', [$tw, 'savePlaybook']);
        Route::put('/playbooks/{playbook}', [$tw, 'savePlaybook'])->whereNumber('playbook');
        Route::delete('/playbooks/{playbook}', [$tw, 'deletePlaybook'])->whereNumber('playbook');
        Route::get('/announcements', [$tw, 'announcements']);
        Route::post('/announcements', [$tw, 'publish']);
        Route::post('/announcements/{announcement}/read', [$tw, 'markRead'])->whereNumber('announcement');
        Route::delete('/announcements/{announcement}', [$tw, 'deleteAnnouncement'])->whereNumber('announcement');

        // Lead response, deal rooms, meeting polls, data quality and deal comments
        $dd = \App\Http\Controllers\Api\DealDeskController::class;
        Route::get('/lead-sla', [$dd, 'sla']);
        Route::put('/lead-sla', [$dd, 'updateSla']);
        Route::get('/deals/{deal}/room', [$dd, 'room'])->whereNumber('deal');
        Route::put('/deals/{deal}/room', [$dd, 'saveRoom'])->whereNumber('deal');
        Route::get('/meeting-polls', [$dd, 'polls']);
        Route::post('/meeting-polls', [$dd, 'createPoll']);
        Route::post('/meeting-polls/{poll}/choose', [$dd, 'choose'])->whereNumber('poll');
        Route::get('/data-quality', [$dd, 'quality']);
        Route::get('/deals/{deal}/comments', [$dd, 'comments'])->whereNumber('deal');
        Route::post('/deals/{deal}/comments', [$dd, 'comment'])->whereNumber('deal');

        // E-mail marketing and ad-platform leads
        $mk = \App\Http\Controllers\Api\MarketingController::class;
        Route::get('/email-campaigns', [$mk, 'campaigns']);
        Route::post('/email-campaigns', [$mk, 'createCampaign']);
        Route::get('/email-campaigns/{campaign}', [$mk, 'showCampaign'])->whereNumber('campaign');
        Route::post('/email-campaigns/{campaign}/send', [$mk, 'sendCampaign'])->whereNumber('campaign')->middleware('throttle:10,1');
        Route::post('/email-campaigns/{campaign}/cancel', [$mk, 'cancelCampaign'])->whereNumber('campaign');
        Route::get('/ads', [$mk, 'ads']);
        Route::put('/ads', [$mk, 'updateAds']);
        Route::get('/ads/leads', [$mk, 'leads']);
        Route::post('/ads/conversions/send', [$mk, 'sendConversions'])->middleware('throttle:6,1');
        Route::get('/ads/conversions/google', [$mk, 'googleConversions']);

        // CRM suggestions, knowledge base and public help center
        $hc = \App\Http\Controllers\Api\HelpController::class;
        Route::get('/crm-suggestions', [$hc, 'suggestions']);
        Route::post('/crm-suggestions', [$hc, 'suggest'])->middleware('throttle:20,1');
        Route::post('/crm-suggestions/{suggestion}/apply', [$hc, 'apply'])->whereNumber('suggestion');
        Route::post('/crm-suggestions/{suggestion}/reject', [$hc, 'reject'])->whereNumber('suggestion');
        Route::get('/kb/articles', [$hc, 'articles']);
        Route::post('/kb/articles', [$hc, 'createArticle']);
        Route::put('/kb/articles/{article}', [$hc, 'updateArticle'])->whereNumber('article');
        Route::delete('/kb/articles/{article}', [$hc, 'deleteArticle'])->whereNumber('article');
        Route::get('/help-center', [$hc, 'helpCenter']);
        Route::put('/help-center', [$hc, 'updateHelpCenter']);
        Route::post('/salesops/tickets/{ticket}/article', [$hc, 'draftFromTicket'])->whereNumber('ticket')->middleware('throttle:20,1');

        // Omnichannel inbox
        Route::middleware('plan.feature:chat')->group(function () {
            Route::get('/conversations', [ConversationController::class, 'index']);
            Route::get('/conversations/{chat}/messages', [ConversationController::class, 'messages']);
            Route::post('/conversations/{chat}/messages', [ConversationController::class, 'send']);
            Route::post('/conversations/{chat}/read', [ConversationController::class, 'markRead']);
            Route::post('/conversations/{chat}/ai-pause', [ConversationController::class, 'aiPause']);
        });

        // Team (sub-users with roles)
        Route::get('/access-profiles', [\App\Http\Controllers\Api\AccessProfilesController::class, 'index']);
        Route::post('/access-profiles', [\App\Http\Controllers\Api\AccessProfilesController::class, 'store']);
        Route::put('/access-profiles/{id}', [\App\Http\Controllers\Api\AccessProfilesController::class, 'update'])->whereNumber('id');
        Route::delete('/access-profiles/{id}', [\App\Http\Controllers\Api\AccessProfilesController::class, 'destroy'])->whereNumber('id');
        Route::get('/team', [ApiTeamController::class, 'index']);
        Route::post('/team', [ApiTeamController::class, 'store']);
        Route::put('/team/{member}', [ApiTeamController::class, 'update'])->whereNumber('member');
        Route::delete('/team/{member}', [ApiTeamController::class, 'destroy'])->whereNumber('member');

        // Notifications
        Route::get('/notifications', [NotificationController::class, 'index']);
        Route::post('/notifications/read', [NotificationController::class, 'markRead']);

        // Tool Call Chain (AI agents)
        // Highest plan only (feature mcp_access); the rest of the API stays on api_access
        Route::middleware('plan.feature:mcp_access')->group(function () {
            Route::get('/tools', [ToolsController::class, 'index']);
            Route::post('/tools/call', [ToolsController::class, 'call']);
            Route::post('/tools/chain', [ToolsController::class, 'chain']);
        });

        // Admin
        Route::middleware('admin.api')->prefix('admin')->group(function () {
            Route::get('/revenue', [\App\Http\Controllers\Api\Admin\RevenueController::class, 'report']);
            Route::get('/integrations/status', [\App\Http\Controllers\Api\Admin\IntegrationStatusController::class, 'index'])->middleware('throttle:6,1');
            Route::get('/payment-gateways', [\App\Http\Controllers\Api\Admin\PaymentGatewaysController::class, 'index']);
            Route::get('/users', [AdminUserController::class, 'index']);
            Route::get('/users/{user}', [AdminUserController::class, 'show']);
            Route::put('/users/{user}', [AdminUserController::class, 'update']);
            Route::delete('/users/{user}', [AdminUserController::class, 'destroy']);
            Route::patch('/users/{user}/toggle-active', [AdminUserController::class, 'toggleActive']);
            Route::patch('/users/{user}/toggle-admin', [AdminUserController::class, 'toggleAdmin']);

            Route::get('/panic', [AdminPanicController::class, 'status']);
            Route::post('/panic/toggle', [AdminPanicController::class, 'toggle']);
            Route::post('/panic/clear-queue', [AdminPanicController::class, 'clearQueue']);
            Route::post('/panic/clear-warmup-queue', [AdminPanicController::class, 'clearWarmupQueue']);
        });
    });
});

// Legacy Sanctum route
Route::middleware('auth:sanctum')->get('/user', function (\Illuminate\Http\Request $request) {
    return $request->user();
});
