<?php

use App\Http\Controllers\CampaignController;
use Illuminate\Support\Facades\Route;

Route::get('/manifest.webmanifest', [\App\Http\Controllers\PwaController::class, 'manifest'])->name('pwa.manifest');
use App\Http\Controllers\UserController;
use App\Http\Controllers\InstanceController;
use App\Http\Controllers\PanicController;
use Illuminate\Support\Facades\Mail;
use App\Http\Controllers\WhatsappController;
use Illuminate\Support\Facades\Auth;
use App\Http\Controllers\WhatsappJobController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\AdminBillingController;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

// Tracked link redirect (public, no session)
Route::get('/l/{code}', [\App\Http\Controllers\LinkRedirectController::class, 'go'])->where('code', '[A-Za-z0-9]{4,12}')->middleware('throttle:120,1')->name('link.go');

Route::group(['namespace' => 'App\Http\Controllers', 'middleware' => ['guest']], function () {
    /**
     * Register Routes
     */
    Route::get('/register', 'RegisterController@show')->name('register.show');
    Route::post('/register', 'RegisterController@register')->middleware('throttle:register')->name('register.perform');

    /**
     * Login Routes
     */
    Route::get('/login', 'LoginController@show')->name('login');
    Route::post('/login', 'LoginController@login')->middleware('throttle:login')->name('login.perform');

    // Forgot password (Laravel's password broker; the link in the e-mail is the named route `password.reset`)
    Route::get('/forgot-password', 'PasswordResetController@request')->name('password.request');
    Route::post('/forgot-password', 'PasswordResetController@email')->middleware('throttle:password-reset')->name('password.email');
    Route::get('/reset-password/{token}', 'PasswordResetController@form')->name('password.reset');
    Route::post('/reset-password', 'PasswordResetController@reset')->middleware('throttle:password-reset')->name('password.store');
});

Route::get('/', 'App\Http\Controllers\HomeController@index')->name('home.index');

// Language selector (public: guests can choose too)
Route::get('/language/{locale}', [\App\Http\Controllers\LanguageController::class, 'switch'])->name('language.switch');

// Public JS import of an embeddable contact form (CORS open; the form itself checks allowed sites)
Route::get('/lp/{slug}', [\App\Http\Controllers\PublicLandingController::class, 'show'])->where('slug', '[a-z0-9-]+')->middleware('throttle:120,1')->name('landing.public');
Route::get('/f/{key}.js', [\App\Http\Controllers\PublicFormController::class, 'script'])->where('key', '[a-z0-9]+')->name('forms.script');

Route::get('/w/{key}.js', [\App\Http\Controllers\PublicWebchatController::class, 'script'])->where('key', '[a-z0-9-]+')->name('webchat.script');

// Links of marketing e-mails (open pixel, click, unsubscribe)
Route::prefix('e')->name('email.track.')->middleware('throttle:300,1')->group(function () {
    $t = \App\Http\Controllers\EmailTrackingController::class;
    Route::get('/o/{token}', [$t, 'open'])->name('open');
    Route::get('/c/{token}/{link}', [$t, 'click'])->whereNumber('link')->name('click');
    Route::get('/u/{token}', [$t, 'confirm'])->name('unsubscribe');
    Route::post('/u/{token}', [$t, 'unsubscribe']);
});

// Website tracker (public script and collection)
Route::get('/t/{key}.js', [\App\Http\Controllers\WebTrackingController::class, 'script'])->middleware('throttle:600,1')->name('track.script');
Route::post('/t/{key}', [\App\Http\Controllers\WebTrackingController::class, 'collect'])->middleware('throttle:120,1')->name('track.collect');

// Event sign-up, survey and shared document pages
$pp = \App\Http\Controllers\PublicPagesController::class;
Route::get('/ev/{token}', [$pp, 'event'])->middleware('throttle:120,1')->name('events.public');
Route::post('/ev/{token}', [$pp, 'register'])->middleware('throttle:10,1');
Route::get('/sv/{token}', [$pp, 'survey'])->middleware('throttle:120,1')->name('surveys.public');
Route::post('/sv/{token}', [$pp, 'answer'])->middleware('throttle:10,1');
Route::get('/d/{token}', [$pp, 'document'])->middleware('throttle:60,1')->name('documents.public');

// Deal room and meeting poll pages
Route::get('/room/{token}', [\App\Http\Controllers\PublicPagesController::class, 'room'])->middleware('throttle:120,1')->name('rooms.public');
Route::post('/room/{token}/steps/{index}', [\App\Http\Controllers\PublicPagesController::class, 'roomStep'])->whereNumber('index')->middleware('throttle:30,1')->name('rooms.step');
Route::get('/mp/{token}', [\App\Http\Controllers\PublicPagesController::class, 'poll'])->middleware('throttle:120,1')->name('polls.public');
Route::post('/mp/{token}', [\App\Http\Controllers\PublicPagesController::class, 'vote'])->middleware('throttle:10,1');

// Public help center (only active articles marked public)
Route::prefix('help')->name('help.')->middleware('throttle:120,1')->group(function () {
    Route::get('/{slug}', [\App\Http\Controllers\PublicHelpController::class, 'index'])->where('slug', '[a-z0-9-]+')->name('index');
    Route::get('/{slug}/{article}', [\App\Http\Controllers\PublicHelpController::class, 'show'])->where('slug', '[a-z0-9-]+')->whereNumber('article')->name('show');
});

// Public proposal (quote) page: the token is the access; answers are throttled
Route::prefix('p')->name('proposals.public.')->group(function () {
    $pp = \App\Http\Controllers\PublicProposalController::class;
    Route::get('/{token}', [$pp, 'show'])->name('show');
    Route::post('/{token}/accept', [$pp, 'accept'])->middleware('throttle:10,1')->name('accept');
    Route::post('/{token}/decline', [$pp, 'decline'])->middleware('throttle:10,1')->name('decline');
});

// Referral program: the personal code is the access
Route::get('/r/{code}', [\App\Http\Controllers\PublicReferralController::class, 'show'])->middleware('throttle:60,1')->name('referral.show');
Route::post('/r/{code}', [\App\Http\Controllers\PublicReferralController::class, 'submit'])->middleware('throttle:10,1')->name('referral.submit');

// Customer portal (magic link): the 48-character token is the access
Route::prefix('portal')->name('portal.')->group(function () {
    $pp = \App\Http\Controllers\PublicPortalController::class;
    Route::get('/{token}', [$pp, 'show'])->middleware('throttle:60,1')->name('show');
    Route::post('/{token}/ticket', [$pp, 'ticket'])->middleware('throttle:10,1')->name('ticket');
    Route::post('/{token}/ticket/{ticket}/reply', [$pp, 'reply'])->whereNumber('ticket')->middleware('throttle:20,1')->name('reply');
});

// Public contract page (online signature) and the calendar feed: the long random token is the access
Route::prefix('c')->name('contracts.public.')->group(function () {
    $pc = \App\Http\Controllers\PublicContractController::class;
    Route::get('/{token}', [$pc, 'show'])->name('show');
    Route::post('/{token}/sign', [$pc, 'sign'])->middleware('throttle:10,1')->name('sign');
    Route::post('/{token}/decline', [$pc, 'decline'])->middleware('throttle:10,1')->name('decline');
});
Route::get('/ical/{token}.ics', function (string $token) {
    abort_unless(preg_match('/^[a-z0-9]{40}$/', $token), 404);
    $user = \App\Models\User::whereIn('id', \App\Models\CalendarFeed::where('token', $token)->select('user_id'))->firstOrFail();

    return response(app(\App\Services\Calendar\CalendarFeed::class)->build($user), 200, ['Content-Type' => 'text/calendar; charset=utf-8', 'X-Robots-Tag' => 'noindex']);
})->middleware('throttle:60,1')->name('ical');

// Public "stop receiving messages" page (signed per contact, no login; opening it changes nothing, the button does)
Route::prefix('optout')->name('optout.')->group(function () {
    $oo = \App\Http\Controllers\OptOutController::class;
    Route::get('/{contact}/{signature}', [$oo, 'show'])->whereNumber('contact')->name('show');
    Route::post('/{contact}/{signature}', [$oo, 'confirm'])->whereNumber('contact')->middleware('throttle:10,1')->name('confirm');
    Route::post('/{contact}/{signature}/undo', [$oo, 'undo'])->whereNumber('contact')->middleware('throttle:10,1')->name('undo');
});

// Public online catalog (no login)
Route::prefix('s')->name('catalog.')->group(function () {
    $cp = \App\Http\Controllers\PublicCatalogController::class;
    Route::get('/{slug}/thanks/{token}', [$cp, 'thanks'])->name('thanks');
    Route::post('/{slug}/thanks/{token}/pay', [$cp, 'pay'])->middleware('throttle:10,1')->name('pay');
    Route::get('/{slug}', [$cp, 'show'])->name('show');
    Route::post('/{slug}', [$cp, 'checkout'])->middleware('throttle:10,1')->name('checkout');
});

// Public meeting booking (no login)
Route::prefix('b')->name('booking-public.')->group(function () {
    $bp = \App\Http\Controllers\PublicBookingController::class;
    Route::get('/c/{token}', [$bp, 'confirmation'])->name('confirmation');
    Route::post('/c/{token}/cancel', [$bp, 'cancel'])->middleware('throttle:10,1')->name('cancel');
    Route::get('/{slug}', [$bp, 'show'])->name('show');
    Route::post('/{slug}', [$bp, 'store'])->middleware('throttle:10,1')->name('store');
});

// WhatsApp Web-style chat (CRM). The browser only talks to Laravel; Laravel talks to the Evolution API.
Route::middleware(['auth', 'subscription.writable', 'plan.feature:chat'])->prefix('chat')->name('chat.')->group(function () {
    $chat = \App\Http\Controllers\ChatController::class;

    Route::get('/', [$chat, 'index'])->name('index');
    Route::get('/media/{message}', [$chat, 'media'])->name('media');
    Route::get('/avatar/{chat}', [$chat, 'avatar'])->name('avatar');

    Route::prefix('api')->name('api.')->group(function () use ($chat) {
        Route::get('/chats', [$chat, 'chats'])->name('chats');
        Route::post('/chats', [$chat, 'openChat'])->name('open');
        Route::get('/contacts', [$chat, 'searchContacts'])->name('contacts');
        Route::put('/signature', [$chat, 'saveSignature'])->name('signature');
        Route::post('/instances/{instance}/sync', [$chat, 'syncHistory'])->name('sync');
        Route::get('/instances/{instance}/sync', [$chat, 'syncStatus'])->name('sync-status');

        Route::get('/chats/{chat}/messages', [$chat, 'messages'])->name('messages');
        Route::post('/chats/{chat}/send', [$chat, 'send'])->name('send');
        Route::post('/chats/{chat}/scheduled', [\App\Http\Controllers\ScheduledMessagesController::class, 'store'])->name('scheduled.store');
        Route::delete('/chats/{chat}/scheduled/{scheduled}', [\App\Http\Controllers\ScheduledMessagesController::class, 'destroy'])->whereNumber('scheduled')->name('scheduled.destroy');
        Route::post('/chats/{chat}/read', [$chat, 'markRead'])->name('read');
        Route::post('/chats/{chat}/presence', [$chat, 'presence'])->name('presence');
        Route::get('/chats/{chat}/contact', [$chat, 'contactInfo'])->name('contact');
        Route::get('/chats/{chat}/links', [$chat, 'links'])->name('links');
        Route::get('/chats/{chat}/links/search', [$chat, 'linkSearch'])->name('links.search');
        Route::post('/chats/{chat}/links', [$chat, 'linkStore'])->name('links.store');
        Route::delete('/chats/{chat}/links/{contact}', [$chat, 'linkDestroy'])->name('links.destroy');
        Route::post('/chats/{chat}/link-phone', [$chat, 'linkPhone'])->name('link-phone');
        Route::post('/chats/{chat}/contact', [$chat, 'saveContact'])->name('contact.save');
        Route::post('/chats/{chat}/ai-pause', [$chat, 'aiPause'])->name('ai-pause');

        // team side: assignment, labels, internal notes, deal, inbox settings
        $crm = \App\Http\Controllers\ChatCrmController::class;
        Route::get('/chats/{chat}/crm', [$crm, 'show'])->name('crm');
        Route::post('/chats/{chat}/assign', [$crm, 'assign'])->name('assign');
        Route::get('/chats/{chat}/copilot', [\App\Http\Controllers\CopilotController::class, 'show'])->name('copilot.show');
        Route::get('/chats/{chat}/briefing', [\App\Http\Controllers\CopilotController::class, 'briefing'])->name('copilot.briefing');
        Route::post('/chats/{chat}/copilot', [\App\Http\Controllers\CopilotController::class, 'summarize'])->middleware('throttle:20,1')->name('copilot.summarize');
        Route::post('/chats/{chat}/copilot/catalog', [\App\Http\Controllers\CopilotController::class, 'catalog'])->middleware('throttle:20,1')->name('copilot.catalog');
        Route::post('/chats/{chat}/sequences', [\App\Http\Controllers\SequencesController::class, 'enroll'])->name('sequence.enroll');
        Route::delete('/chats/{chat}/sequences/{enrollment}', [\App\Http\Controllers\SequencesController::class, 'stop'])->whereNumber('enrollment')->name('sequence.stop');
        Route::post('/chats/{chat}/close', [$crm, 'close'])->name('close');
        Route::post('/chats/{chat}/reopen', [$crm, 'reopen'])->name('reopen');
        Route::post('/chats/{chat}/optout', [$crm, 'optout'])->name('optout');
        Route::post('/chats/{chat}/pending', [$crm, 'pending'])->name('pending');
        Route::delete('/chats/{chat}/pending', [$crm, 'unpending'])->name('unpending');
        Route::delete('/chats/{chat}/human', [$crm, 'dismissHuman'])->name('human.dismiss');
        Route::post('/chats/{chat}/snooze', [$crm, 'snooze'])->name('snooze');
        Route::delete('/chats/{chat}/snooze', [$crm, 'unsnooze'])->name('unsnooze');
        Route::put('/chats/{chat}/tags', [$crm, 'syncTags'])->name('tags.sync');
        Route::post('/tags', [$crm, 'storeTag'])->name('tags.store');
        Route::delete('/tags/{tag}', [$crm, 'destroyTag'])->name('tags.destroy');
        Route::post('/chats/{chat}/notes', [$crm, 'storeNote'])->name('notes.store');
        Route::delete('/notes/{note}', [$crm, 'destroyNote'])->name('notes.destroy');
        Route::post('/chats/{chat}/deal', [$crm, 'createDeal'])->name('deal');
        Route::put('/settings', [$crm, 'settings'])->name('settings');

        Route::post('/messages/{message}/retry', [$chat, 'retry'])->name('retry');
        Route::post('/messages/{message}/react', [$chat, 'react'])->name('react');
        Route::post('/messages/{message}/ai-feedback', [$chat, 'aiFeedback'])->name('ai-feedback');
        Route::post('/messages/{message}/transcribe', [\App\Http\Controllers\CopilotController::class, 'transcribe'])->middleware('throttle:30,1')->name('transcribe');
        Route::post('/messages/{message}/proof', [\App\Http\Controllers\CopilotController::class, 'proof'])->middleware('throttle:30,1')->name('proof');
        Route::post('/messages/{message}/translate', [\App\Http\Controllers\CopilotController::class, 'translate'])->middleware('throttle:60,1')->name('translate');
        Route::delete('/messages/{message}', [$chat, 'destroy'])->name('destroy');
    });
});


Route::group(['namespace' => 'App\Http\Controllers', 'middleware' => ['auth', 'subscription.writable']], function () {

    // Plans & billing (kept reachable for blocked accounts so they can pay)
    Route::get('/billing', [BillingController::class, 'index'])->name('billing.index');
    Route::post('/billing/subscribe', [BillingController::class, 'subscribe'])->name('billing.subscribe');
    Route::post('/billing/cancel', [BillingController::class, 'cancel'])->name('billing.cancel');
    Route::post('/billing/resume', [BillingController::class, 'resume'])->name('billing.resume');
    Route::get('/billing/invoices/{invoice}', [BillingController::class, 'invoice'])->name('billing.invoice');
    Route::post('/billing/invoices/{invoice}/pay', [BillingController::class, 'pay'])->name('billing.pay');
    Route::get('/billing/invoices/{invoice}/status', [BillingController::class, 'status'])->name('billing.status');
    Route::post('/billing/currency', [BillingController::class, 'setCurrency'])->name('billing.currency');
    Route::get('/billing/portal', [BillingController::class, 'portal'])->name('billing.portal');
    Route::post('/billing/auto-renew/stop', [BillingController::class, 'stopAutoRenew'])->name('billing.autorenew.stop');

    // Telegram bots (channel = telegram instances)
    Route::prefix('telegram')->name('telegram.')->group(function () {
        $tg = \App\Http\Controllers\TelegramController::class;
        Route::get('/', [$tg, 'index'])->name('index');
        Route::post('/', [$tg, 'store'])->name('store')->middleware('throttle:10,1');
        Route::post('/{instance}/reconnect', [$tg, 'reconnect'])->name('reconnect');
        Route::delete('/{instance}', [$tg, 'destroy'])->name('destroy');
    });

    Route::prefix('messengers')->name('messengers.')->group(function () {
        $mc = \App\Http\Controllers\MessengerController::class;
        Route::get('/', [$mc, 'index'])->name('index');
        Route::post('/oauth/{channel}', [$mc, 'oauthStart'])->name('oauth.start')->where('channel', 'allegro|zalo')->middleware('throttle:10,1');
        Route::get('/oauth/{channel}/callback', [$mc, 'oauthCallback'])->name('oauth.callback')->where('channel', 'allegro|zalo')->middleware('throttle:20,1');
        Route::post('/{channel}', [$mc, 'store'])->name('store')->whereIn('channel', \App\Services\Messengers\Messengers::KEYS)->middleware('throttle:10,1');
        Route::post('/{instance}/sync', [$mc, 'sync'])->name('sync')->whereNumber('instance')->middleware('throttle:10,1');
        Route::post('/{instance}/reconnect', [$mc, 'reconnect'])->name('reconnect')->whereNumber('instance');
        Route::delete('/{instance}', [$mc, 'destroy'])->name('destroy')->whereNumber('instance');
    });

    Route::get('/reports', [\App\Http\Controllers\ReportsController::class, 'index'])->name('reports.index');
    Route::get('/reports/data/{key}', [\App\Http\Controllers\ReportsController::class, 'data'])->name('reports.data');
    Route::post('/dashboard/layout', [\App\Http\Controllers\HomeController::class, 'saveLayout'])->name('dashboard.layout');
    Route::post('/summary-settings', [\App\Http\Controllers\HomeController::class, 'saveSummary'])->name('summary-settings.update');
    Route::post('/cold-leads/draft', [\App\Http\Controllers\HomeController::class, 'draftColdReplies'])->name('cold-leads.draft')->middleware('throttle:10,1');
    Route::get('/weekly-review', [\App\Http\Controllers\ReportsController::class, 'weekly'])->name('weekly-review.index');
    Route::get('/reports/export/{key}', [\App\Http\Controllers\ReportsController::class, 'export'])->name('reports.export');
    Route::post('/reports/schedules', [\App\Http\Controllers\ReportsController::class, 'storeSchedule'])->name('reports.schedules.store');
    Route::delete('/reports/schedules/{schedule}', [\App\Http\Controllers\ReportsController::class, 'destroySchedule'])->name('reports.schedules.destroy');
    Route::get('/stats', [\App\Http\Controllers\ChannelStatsController::class, 'index'])->name('stats.index');

    // TikTok Business accounts (channel = tiktok instances, OAuth)
    Route::prefix('tiktok')->name('tiktok.')->group(function () {
        $tt = \App\Http\Controllers\TikTokController::class;
        Route::get('/', [$tt, 'index'])->name('index');
        Route::get('/connect', [$tt, 'connect'])->name('connect');
        Route::get('/callback', [$tt, 'callback'])->name('callback');
        Route::post('/{instance}/refresh', [$tt, 'refresh'])->name('refresh');
        Route::delete('/{instance}', [$tt, 'destroy'])->name('destroy');
    });

    // Saved views: named filters of the contact, follow-up and funnel lists
    Route::post('/saved-views', [\App\Http\Controllers\SavedViewsController::class, 'store'])->name('saved-views.store');
    Route::delete('/saved-views/{view}', [\App\Http\Controllers\SavedViewsController::class, 'destroy'])->whereNumber('view')->name('saved-views.destroy');

    // E-mail mailboxes (channel = email instances): SMTP credentials to send, IMAP to receive
    Route::prefix('email')->name('email.')->group(function () {
        $em = \App\Http\Controllers\EmailController::class;
        Route::get('/', [$em, 'index'])->name('index');
        Route::post('/', [$em, 'store'])->name('store')->middleware('throttle:10,1');
        Route::post('/{instance}/refresh', [$em, 'refresh'])->name('refresh')->middleware('throttle:10,1');
        Route::put('/{instance}/settings', [$em, 'settings'])->whereNumber('instance')->name('settings');
        Route::delete('/{instance}', [$em, 'destroy'])->name('destroy');
    });

    // Website chat widget (channel = webchat instances): settings and the one-line snippet for the site
    Route::prefix('webchat')->name('webchat.')->group(function () {
        $wc = \App\Http\Controllers\WebchatController::class;
        Route::get('/', [$wc, 'index'])->name('index');
        Route::post('/', [$wc, 'store'])->name('store')->middleware('throttle:10,1');
        Route::put('/{instance}', [$wc, 'update'])->whereNumber('instance')->name('update');
        Route::delete('/{instance}', [$wc, 'destroy'])->whereNumber('instance')->name('destroy');
    });

    // Facebook Pages (channel = facebook instances)
    Route::prefix('facebook')->name('facebook.')->group(function () {
        $fb = \App\Http\Controllers\FacebookController::class;
        Route::get('/', [$fb, 'index'])->name('index');
        Route::post('/', [$fb, 'store'])->name('store')->middleware('throttle:10,1');
        Route::post('/{instance}/refresh', [$fb, 'refresh'])->name('refresh');
        Route::delete('/{instance}', [$fb, 'destroy'])->name('destroy');
    });

    // Instagram accounts (channel = instagram instances)
    Route::prefix('instagram')->name('instagram.')->group(function () {
        $ig = \App\Http\Controllers\InstagramController::class;
        Route::get('/', [$ig, 'index'])->name('index');
        Route::post('/', [$ig, 'store'])->name('store')->middleware('throttle:10,1');
        Route::post('/{instance}/refresh', [$ig, 'refresh'])->name('refresh');
        Route::delete('/{instance}', [$ig, 'destroy'])->name('destroy');
    });

    // AI agents: provider/model/prompt and which WhatsApp number each one answers for
    Route::prefix('approvals')->name('approvals.')->group(function () {
        $ap = \App\Http\Controllers\ApprovalController::class;
        Route::get('/', [$ap, 'index'])->name('index');
        Route::get('/{item}', [$ap, 'show'])->whereNumber('item')->name('show');
        Route::post('/{item}/preview', [$ap, 'preview'])->whereNumber('item')->name('preview');
        Route::post('/{item}/approve', [$ap, 'approve'])->whereNumber('item')->name('approve');
        Route::post('/{item}/reject', [$ap, 'reject'])->whereNumber('item')->name('reject');
    });
    Route::post('/campaign-items/{item}/submit', [\App\Http\Controllers\ApprovalController::class, 'submit'])->whereNumber('item')->name('campaign-items.submit');

    // Embeddable contact forms: the owner builds them here, visitors submit through the public script (routes/api.php)
    Route::prefix('forms')->name('forms.')->group(function () {
        $fm = \App\Http\Controllers\ContactFormController::class;
        Route::get('/', [$fm, 'index'])->name('index');
        Route::get('/create', [$fm, 'create'])->name('create');
        Route::post('/', [$fm, 'store'])->name('store');
        Route::get('/{form}/edit', [$fm, 'edit'])->whereNumber('form')->name('edit');
        Route::put('/{form}', [$fm, 'update'])->whereNumber('form')->name('update');
        Route::delete('/{form}', [$fm, 'destroy'])->whereNumber('form')->name('destroy');
        Route::get('/{form}/submissions', [$fm, 'submissions'])->whereNumber('form')->name('submissions');
    });

    // Sales funnel (Kanban of deals)
    Route::prefix('pipeline')->name('pipeline.')->group(function () {
        $pl = \App\Http\Controllers\PipelineController::class;
        Route::get('/', [$pl, 'index'])->name('index');
        Route::get('/priorities', [$pl, 'priorities'])->name('priorities');
        Route::get('/sources', [$pl, 'sources'])->name('sources');
        Route::get('/renewals', [\App\Http\Controllers\RenewalsController::class, 'index'])->name('renewals');
        Route::post('/renewals/{deal}/renew', [\App\Http\Controllers\RenewalsController::class, 'renew'])->whereNumber('deal')->name('renewals.renew');
        Route::post('/renewals/{deal}/cancel', [\App\Http\Controllers\RenewalsController::class, 'cancel'])->whereNumber('deal')->name('renewals.cancel');
        Route::get('/conversion', [$pl, 'funnel'])->name('funnel');
        Route::get('/win-loss', [$pl, 'winLoss'])->name('winloss');
        Route::post('/lost-reasons', [$pl, 'storeLostReason'])->name('lost-reasons.store');
        Route::delete('/lost-reasons/{reason}', [$pl, 'destroyLostReason'])->whereNumber('reason')->name('lost-reasons.destroy');
        Route::get('/stale', [$pl, 'stale'])->name('stale');
        Route::put('/stale', [$pl, 'staleSettings'])->name('stale.update');
        Route::post('/deals/{deal}/advice', [$pl, 'advice'])->whereNumber('deal')->middleware('throttle:20,1')->name('deals.advice');
        Route::post('/pipelines', [$pl, 'storePipeline'])->name('pipelines.store');
        Route::delete('/pipelines/{pipeline}', [$pl, 'destroyPipeline'])->whereNumber('pipeline')->name('pipelines.destroy');
        Route::post('/pipelines/{pipeline}/stages', [$pl, 'storeStage'])->whereNumber('pipeline')->name('stages.store');
        Route::put('/stages/{stage}', [$pl, 'updateStage'])->whereNumber('stage')->name('stages.update');
        Route::delete('/stages/{stage}', [$pl, 'destroyStage'])->whereNumber('stage')->name('stages.destroy');
        Route::post('/pipelines/{pipeline}/deals', [$pl, 'storeDeal'])->whereNumber('pipeline')->name('deals.store');
        Route::put('/deals/{deal}', [$pl, 'updateDeal'])->whereNumber('deal')->name('deals.update');
        Route::post('/deals/{deal}/move', [$pl, 'moveDeal'])->whereNumber('deal')->name('deals.move');
        Route::delete('/deals/{deal}', [$pl, 'destroyDeal'])->whereNumber('deal')->name('deals.destroy');
        // what a deal sells, and the catalog
        $di = \App\Http\Controllers\DealItemsController::class;
        Route::get('/deals/{deal}/followers', [\App\Http\Controllers\DealFollowersController::class, 'index'])->whereNumber('deal')->name('deals.followers.index');
        Route::put('/deals/{deal}/followers', [\App\Http\Controllers\DealFollowersController::class, 'toggle'])->whereNumber('deal')->name('deals.followers.toggle');
        Route::get('/deals/{deal}/checklist', [\App\Http\Controllers\DealChecklistController::class, 'index'])->whereNumber('deal')->name('deals.checklist.index');
        Route::put('/deals/{deal}/checklist/{hash}', [\App\Http\Controllers\DealChecklistController::class, 'toggle'])->whereNumber('deal')->where('hash', '[0-9a-f]{32}')->name('deals.checklist.toggle');
        Route::get('/deals/{deal}/items', [$di, 'index'])->whereNumber('deal')->name('deals.items.index');
        Route::post('/deals/{deal}/items', [$di, 'store'])->whereNumber('deal')->name('deals.items.store');
        Route::put('/deals/{deal}/items/{item}', [$di, 'update'])->whereNumber(['deal', 'item'])->name('deals.items.update');
        Route::delete('/deals/{deal}/items/{item}', [$di, 'destroy'])->whereNumber(['deal', 'item'])->name('deals.items.destroy');
        $pr = \App\Http\Controllers\ProductsController::class;
        Route::get('/products', [$pr, 'index'])->name('products.index');
        Route::post('/products', [$pr, 'store'])->name('products.store');
        Route::put('/products/{product}', [$pr, 'update'])->whereNumber('product')->name('products.update');
        Route::delete('/products/{product}', [$pr, 'destroy'])->whereNumber('product')->name('products.destroy');
    });

    // Sales operations hub: tickets, prices, lead rules, contracts, objects, partners, ERP, calendar
    Route::prefix('sales-ops')->name('salesops.')->group(function () {
        $c = \App\Http\Controllers\SalesOpsPageController::class;
        Route::get('/{tab?}', [$c, 'index'])->where('tab', '[a-z]+')->name('index');
        Route::get('/calendar/connect/{provider}', [$c, 'calendarConnect'])->where('provider', 'google|microsoft')->name('cal.connect');
        Route::get('/calendar/callback/{provider}', [$c, 'calendarCallback'])->where('provider', 'google|microsoft')->name('cal.callback');
        Route::post('/do/{op}', [$c, 'act'])->where('op', '[a-z.]+')->name('act');
    });

    // Website visitors, social posts and AI visibility
    $gt = \App\Http\Controllers\GrowthToolsPageController::class;
    Route::get('visitors', [$gt, 'visitors'])->name('visitors.index');
    Route::put('visitors', [$gt, 'updateTracker'])->name('visitors.update');
    Route::get('social', [$gt, 'social'])->name('social.index');
    Route::post('social', [$gt, 'schedulePost'])->name('social.store');
    Route::post('social/{post}/cancel', [$gt, 'cancelPost'])->whereNumber('post')->name('social.cancel');
    Route::get('ai-visibility', [$gt, 'visibility'])->name('ai-visibility.index');
    Route::put('ai-visibility', [$gt, 'updateVisibility'])->name('ai-visibility.update');
    Route::post('ai-visibility/run', [$gt, 'runVisibility'])->middleware('throttle:6,1')->name('ai-visibility.run');

    // Required stage fields, stock, customer assets, loyalty and expenses
    $op = \App\Http\Controllers\OperationsPageController::class;
    Route::post('pipeline/stages/{stage}/required', [$op, 'stageFields'])->whereNumber('stage')->name('pipeline.stages.required');
    Route::get('stock', [$op, 'stock'])->name('stock.index');
    Route::post('stock/{product}', [$op, 'adjustStock'])->whereNumber('product')->name('stock.adjust');
    Route::get('assets', [$op, 'assets'])->name('assets.index');
    Route::post('assets', [$op, 'storeAsset'])->name('assets.store');
    Route::delete('assets/{asset}', [$op, 'deleteAsset'])->whereNumber('asset')->name('assets.destroy');
    Route::get('loyalty', [$op, 'loyalty'])->name('loyalty.index');
    Route::put('loyalty', [$op, 'updateLoyalty'])->name('loyalty.update');
    Route::post('loyalty/redeem', [$op, 'redeem'])->name('loyalty.redeem');
    Route::get('expenses', [$op, 'expenses'])->name('expenses.index');
    Route::post('expenses', [$op, 'storeExpense'])->name('expenses.store');
    Route::post('expenses/{expense}/decide', [$op, 'decideExpense'])->whereNumber('expense')->name('expenses.decide');

    // Visits, projects, events, surveys and documents
    $en = \App\Http\Controllers\EngagementPageController::class;
    Route::get('visits', [$en, 'visits'])->name('visits.index');
    Route::post('visits', [$en, 'planVisit'])->name('visits.store');
    Route::post('visits/{visit}/check-in', [$en, 'checkIn'])->whereNumber('visit')->name('visits.checkin');
    Route::post('visits/{visit}/check-out', [$en, 'checkOut'])->whereNumber('visit')->name('visits.checkout');
    Route::get('projects', [$en, 'projects'])->name('projects.index');
    Route::post('projects', [$en, 'startProject'])->name('projects.store');
    Route::post('projects/templates', [$en, 'saveTemplate'])->name('projects.templates.store');
    Route::post('projects/steps/{task}', [$en, 'toggleStep'])->whereNumber('task')->name('projects.steps.toggle');
    Route::get('events', [$en, 'events'])->name('events.index');
    Route::post('events', [$en, 'saveEvent'])->name('events.store');
    Route::post('events/attendance/{registration}', [$en, 'attend'])->whereNumber('registration')->name('events.attend');
    Route::get('surveys', [$en, 'surveys'])->name('surveys.index');
    Route::post('surveys', [$en, 'saveSurvey'])->name('surveys.store');
    Route::get('documents', [$en, 'documents'])->name('documents.index');
    Route::post('documents', [$en, 'upload'])->name('documents.store');
    Route::post('documents/{document}/links', [$en, 'documentLink'])->whereNumber('document')->name('documents.link');
    Route::delete('documents/{document}', [$en, 'deleteDocument'])->whereNumber('document')->name('documents.destroy');

    // Work orders, time tracking, purchasing, playbooks and announcements
    $tw = \App\Http\Controllers\TeamWorkPageController::class;
    Route::get('work-orders', [$tw, 'workOrders'])->name('work-orders.index');
    Route::post('work-orders', [$tw, 'saveWorkOrder'])->name('work-orders.store');
    Route::put('work-orders/{order}', [$tw, 'saveWorkOrder'])->whereNumber('order')->name('work-orders.update');
    Route::get('time', [$tw, 'time'])->name('time.index');
    Route::post('time', [$tw, 'addTime'])->name('time.store');
    Route::get('purchasing', [$tw, 'purchasing'])->name('purchasing.index');
    Route::post('purchasing/suppliers', [$tw, 'addSupplier'])->name('purchasing.suppliers');
    Route::post('purchasing/orders', [$tw, 'order'])->name('purchasing.orders');
    Route::post('purchasing/orders/{order}/receive', [$tw, 'receive'])->whereNumber('order')->name('purchasing.receive');
    Route::post('purchasing/orders/{order}/cancel', [$tw, 'cancelOrder'])->whereNumber('order')->name('purchasing.cancel');
    Route::get('playbooks', [$tw, 'playbooks'])->name('playbooks.index');
    Route::post('playbooks', [$tw, 'savePlaybook'])->name('playbooks.store');
    Route::delete('playbooks/{playbook}', [$tw, 'deletePlaybook'])->whereNumber('playbook')->name('playbooks.destroy');
    Route::get('announcements', [$tw, 'announcements'])->name('announcements.index');
    Route::post('announcements', [$tw, 'publish'])->name('announcements.store');
    Route::post('announcements/{announcement}/read', [$tw, 'markRead'])->whereNumber('announcement')->name('announcements.read');
    Route::delete('announcements/{announcement}', [$tw, 'deleteAnnouncement'])->whereNumber('announcement')->name('announcements.destroy');

    // Lead response, deal page, meeting polls and data quality
    $dd = \App\Http\Controllers\DealDeskPageController::class;
    Route::get('lead-sla', [$dd, 'sla'])->name('lead-sla.index');
    Route::put('lead-sla', [$dd, 'updateSla'])->name('lead-sla.update');
    Route::get('deals/{deal}/desk', [$dd, 'deal'])->whereNumber('deal')->name('deals.desk');
    Route::post('deals/{deal}/comments', [$dd, 'comment'])->whereNumber('deal')->name('deals.comments.store');
    Route::put('deals/{deal}/room', [$dd, 'saveRoom'])->whereNumber('deal')->name('deals.room.save');
    Route::get('meeting-polls', [$dd, 'polls'])->name('polls.index');
    Route::post('meeting-polls', [$dd, 'createPoll'])->name('polls.store');
    Route::post('meeting-polls/{poll}/choose', [$dd, 'choose'])->whereNumber('poll')->name('polls.choose');
    Route::get('data-quality', [$dd, 'quality'])->name('data-quality.index');

    // E-mail marketing and ad-platform leads
    $mk = \App\Http\Controllers\MarketingPageController::class;
    Route::get('email-campaigns', [$mk, 'emails'])->name('email-campaigns.index');
    Route::post('email-campaigns', [$mk, 'createEmail'])->name('email-campaigns.store');
    Route::post('email-campaigns/{campaign}/send', [$mk, 'sendEmail'])->whereNumber('campaign')->middleware('throttle:10,1')->name('email-campaigns.send');
    Route::post('email-campaigns/{campaign}/cancel', [$mk, 'cancelEmail'])->whereNumber('campaign')->name('email-campaigns.cancel');
    Route::get('ads', [$mk, 'ads'])->name('ads.index');
    Route::put('ads', [$mk, 'updateAds'])->name('ads.update');
    Route::get('ads/google-conversions.csv', [$mk, 'googleCsv'])->name('ads.google-csv');

    // CRM updates proposed by the AI from a conversation
    Route::prefix('crm-suggestions')->name('crm-suggestions.')->group(function () {
        $cs = \App\Http\Controllers\CrmSuggestionsController::class;
        Route::get('/', [$cs, 'index'])->name('index');
        Route::post('/', [$cs, 'store'])->middleware('throttle:20,1')->name('store');
        Route::post('/{suggestion}', [$cs, 'decide'])->whereNumber('suggestion')->name('decide');
    });

    // Proposals (quotes) built from the items of a deal
    Route::prefix('proposals')->name('proposals.')->group(function () {
        $pr = \App\Http\Controllers\ProposalsController::class;
        Route::get('/', [$pr, 'index'])->name('index');
        Route::post('/deal/{deal}', [$pr, 'store'])->whereNumber('deal')->name('store');
        Route::get('/{proposal}', [$pr, 'show'])->whereNumber('proposal')->name('show');
        Route::put('/{proposal}', [$pr, 'update'])->whereNumber('proposal')->name('update');
        Route::post('/{proposal}/refresh', [$pr, 'refresh'])->whereNumber('proposal')->name('refresh');
        Route::post('/{proposal}/sent', [$pr, 'sent'])->whereNumber('proposal')->name('sent');
        Route::delete('/{proposal}', [$pr, 'destroy'])->whereNumber('proposal')->name('destroy');
    });

    // Knowledge base (articles found with "?term" in the chat)
    Route::prefix('kb')->name('kb.')->group(function () {
        $kb = \App\Http\Controllers\KbController::class;
        Route::get('/', [$kb, 'index'])->name('index');
        Route::get('/search', [$kb, 'search'])->name('search');
        Route::put('/help-center', [$kb, 'helpCenter'])->name('help-center');
        Route::post('/', [$kb, 'store'])->name('store');
        Route::put('/{article}', [$kb, 'update'])->whereNumber('article')->name('update');
        Route::post('/{article}/used', [$kb, 'used'])->whereNumber('article')->name('used');
        Route::delete('/{article}', [$kb, 'destroy'])->whereNumber('article')->name('destroy');
    });

    // Quick replies (canned answers typed with "/")
    Route::prefix('replies')->name('replies.')->group(function () {
        $qr = \App\Http\Controllers\QuickRepliesController::class;
        Route::get('/', [$qr, 'index'])->name('index');
        Route::get('/search', [$qr, 'search'])->name('search');
        Route::post('/', [$qr, 'store'])->name('store');
        Route::put('/{reply}', [$qr, 'update'])->whereNumber('reply')->name('update');
        Route::post('/{reply}/used', [$qr, 'used'])->whereNumber('reply')->name('used');
        Route::delete('/{reply}', [$qr, 'destroy'])->whereNumber('reply')->name('destroy');
    });

    // Consent register (opt-in / opt-out proof)
    Route::prefix('consent')->name('consent.')->group(function () {
        $cs = \App\Http\Controllers\ConsentController::class;
        Route::get('/', [$cs, 'index'])->name('index');
        Route::post('/settings', [$cs, 'settings'])->name('settings');
        Route::post('/optout', [$cs, 'optout'])->name('optout');
        Route::get('/export', [$cs, 'export'])->name('export');
        Route::post('/contacts/{contact}', [$cs, 'contact'])->whereNumber('contact')->name('contact');
    });

    // Custom contact fields + saved segments
    Route::prefix('audience')->name('audience.')->group(function () {
        $au = \App\Http\Controllers\AudienceController::class;
        Route::get('/', [$au, 'index'])->name('index');
        Route::post('/fields', [$au, 'storeField'])->name('fields.store');
        Route::delete('/fields/{field}', [$au, 'destroyField'])->whereNumber('field')->name('fields.destroy');
        Route::post('/preview', [$au, 'preview'])->name('preview');
        Route::post('/segments', [$au, 'storeSegment'])->name('segments.store');
        Route::delete('/segments/{segment}', [$au, 'destroySegment'])->whereNumber('segment')->name('segments.destroy');
        Route::get('/segments/{segment}/export', [$au, 'export'])->whereNumber('segment')->name('segments.export');
    });

    // Automations: when X happens, do Y
    Route::prefix('automations')->name('automations.')->group(function () {
        $am = \App\Http\Controllers\AutomationsController::class;
        Route::get('/', [$am, 'index'])->name('index');
        Route::post('/', [$am, 'store'])->name('store');
        Route::post('/{automation}/toggle', [$am, 'toggle'])->whereNumber('automation')->name('toggle');
        Route::delete('/{automation}', [$am, 'destroy'])->whereNumber('automation')->name('destroy');
    });

    // Companies (B2B accounts)
    Route::prefix('companies')->name('companies.')->group(function () {
        $co = \App\Http\Controllers\CompaniesController::class;
        Route::get('/', [$co, 'index'])->name('index');
        Route::post('/', [$co, 'store'])->name('store');
        Route::get('/{company}', [$co, 'show'])->whereNumber('company')->name('show');
        Route::put('/{company}', [$co, 'update'])->whereNumber('company')->name('update');
        Route::delete('/{company}', [$co, 'destroy'])->whereNumber('company')->name('destroy');
        Route::post('/{company}/enrich', [\App\Http\Controllers\GrowthToolsPageController::class, 'enrich'])->whereNumber('company')->middleware('throttle:20,1')->name('enrich');
        Route::post('/{company}/contacts', [$co, 'attach'])->whereNumber('company')->name('attach');
        Route::delete('/{company}/contacts/{contact}', [$co, 'detach'])->whereNumber('company')->whereNumber('contact')->name('detach');
    });

    // Data export (CSV backup)
    Route::get('exports', [\App\Http\Controllers\ExportController::class, 'index'])->name('exports.index');
    Route::get('exports/{type}', [\App\Http\Controllers\ExportController::class, 'download'])->name('export.download');

    // Typebot (conversation flows)
    Route::get('custom-reports', [\App\Http\Controllers\CustomReportsPageController::class, 'index'])->name('custom-reports.index');
    Route::post('custom-reports/preview', [\App\Http\Controllers\CustomReportsPageController::class, 'preview'])->name('custom-reports.preview');
    Route::post('custom-reports', [\App\Http\Controllers\CustomReportsPageController::class, 'store'])->name('custom-reports.store');
    Route::delete('custom-reports/{report}', [\App\Http\Controllers\CustomReportsPageController::class, 'destroy'])->whereNumber('report')->name('custom-reports.destroy');
    Route::get('custom-reports/{report}/csv', [\App\Http\Controllers\CustomReportsPageController::class, 'csv'])->whereNumber('report')->name('custom-reports.csv');
    Route::get('flows', [\App\Http\Controllers\FlowPageController::class, 'index'])->name('flows.index');
    Route::get('flows/new', [\App\Http\Controllers\FlowPageController::class, 'edit'])->name('flows.new');
    Route::get('flows/{flow}', [\App\Http\Controllers\FlowPageController::class, 'edit'])->whereNumber('flow')->name('flows.edit');
    Route::post('flows', [\App\Http\Controllers\FlowPageController::class, 'save'])->name('flows.store');
    Route::put('flows/{flow}', [\App\Http\Controllers\FlowPageController::class, 'save'])->whereNumber('flow')->name('flows.update');
    Route::delete('flows/{flow}', [\App\Http\Controllers\FlowPageController::class, 'destroy'])->whereNumber('flow')->name('flows.destroy');
    Route::get('typebot', [\App\Http\Controllers\TypebotController::class, 'index'])->name('typebot.index');
    Route::put('typebot', [\App\Http\Controllers\TypebotController::class, 'update'])->name('typebot.update');
    Route::post('typebot/test', [\App\Http\Controllers\TypebotController::class, 'test'])->middleware('throttle:10,1')->name('typebot.test');

    // Audit log
    Route::get('audit', [\App\Http\Controllers\AuditController::class, 'index'])->name('audit.index');

    // Meeting booking (admin side)
    Route::get('bookings', [\App\Http\Controllers\BookingsController::class, 'index'])->name('bookings.index');
    Route::put('bookings', [\App\Http\Controllers\BookingsController::class, 'update'])->name('bookings.update');
    Route::post('bookings/{booking}/cancel', [\App\Http\Controllers\BookingsController::class, 'cancel'])->whereNumber('booking')->name('bookings.cancel');

    // Outbound webhooks (Zapier, n8n, Make...)
    Route::prefix('webhooks-out')->name('webhooks-out.')->group(function () {
        $wh = \App\Http\Controllers\OutboundWebhooksController::class;
        Route::get('/', [$wh, 'index'])->name('index');
        Route::post('/', [$wh, 'store'])->name('store');
        Route::post('/{webhook}/toggle', [$wh, 'toggle'])->whereNumber('webhook')->name('toggle');
        Route::post('/{webhook}/test', [$wh, 'test'])->whereNumber('webhook')->middleware('throttle:10,1')->name('test');
        Route::post('/deliveries/{delivery}/redeliver', [$wh, 'redeliver'])->whereNumber('delivery')->name('redeliver');
        Route::delete('/{webhook}', [$wh, 'destroy'])->whereNumber('webhook')->name('destroy');
    });

    // Follow-up sequences
    Route::prefix('sequences')->name('sequences.')->group(function () {
        $sq = \App\Http\Controllers\SequencesController::class;
        Route::get('/', [$sq, 'index'])->name('index');
        Route::post('/', [$sq, 'store'])->name('store');
        Route::put('/{sequence}', [$sq, 'update'])->whereNumber('sequence')->name('update');
        Route::delete('/{sequence}', [$sq, 'destroy'])->whereNumber('sequence')->name('destroy');
    });

    // Team performance: first response, answered conversations, deals, goals
    Route::prefix('team-report')->name('team-report.')->group(function () {
        $tr = \App\Http\Controllers\TeamReportController::class;
        Route::get('/', [$tr, 'index'])->name('index');
        Route::post('/goals', [$tr, 'storeGoal'])->name('goals.store');
        Route::delete('/goals/{goal}', [$tr, 'destroyGoal'])->whereNumber('goal')->name('goals.destroy');
    });

    // Opening hours + automatic greeting / away message
    Route::get('hours', [\App\Http\Controllers\ServiceHoursController::class, 'edit'])->name('hours.edit');
    Route::put('hours', [\App\Http\Controllers\ServiceHoursController::class, 'update'])->name('hours.update');

    // Satisfaction survey
    Route::get('csat', [\App\Http\Controllers\CsatController::class, 'index'])->name('csat.index');
    Route::put('csat', [\App\Http\Controllers\CsatController::class, 'update'])->name('csat.update');

    // First-response SLA
    Route::get('sla', [\App\Http\Controllers\SlaController::class, 'index'])->name('sla.index');
    Route::put('sla', [\App\Http\Controllers\SlaController::class, 'update'])->name('sla.update');

    // Sales copilot: autonomous follow-up, lead score, churn risk
    Route::get('copilot', [\App\Http\Controllers\CopilotController::class, 'index'])->name('copilot.index');
    Route::put('copilot', [\App\Http\Controllers\CopilotController::class, 'update'])->name('copilot.update');
    Route::post('copilot/actions/{action}/approve', [\App\Http\Controllers\CopilotController::class, 'approve'])->whereNumber('action')->name('copilot.approve');
    Route::get('copilot/tools', [\App\Http\Controllers\CopilotToolsController::class, 'index'])->name('copilot.tools');
    Route::post('copilot/tools/ask', [\App\Http\Controllers\CopilotToolsController::class, 'ask'])->middleware('throttle:20,1')->name('copilot.tools.ask');
    Route::post('copilot/tools/urgent/{alert}', [\App\Http\Controllers\CopilotToolsController::class, 'handleUrgent'])->whereNumber('alert')->name('copilot.tools.urgent');
    Route::post('copilot/tools/proofs/{proof}', [\App\Http\Controllers\CopilotToolsController::class, 'reviewProof'])->whereNumber('proof')->name('copilot.tools.proof');
    Route::post('copilot/tools/calls', [\App\Http\Controllers\CopilotToolsController::class, 'call'])->middleware('throttle:20,1')->name('copilot.tools.call');
    Route::post('copilot/tools/payments', [\App\Http\Controllers\CopilotToolsController::class, 'payments'])->name('copilot.tools.payments');
    Route::post('copilot/tools/privacy', [\App\Http\Controllers\CopilotToolsController::class, 'privacy'])->name('copilot.tools.privacy');
    Route::post('copilot/tools/retention', [\App\Http\Controllers\CopilotToolsController::class, 'retentionPreview'])->name('copilot.tools.retention');
    Route::post('copilot/tools/packs/{key}', [\App\Http\Controllers\CopilotToolsController::class, 'pack'])->where('key', '[a-z]+')->name('copilot.tools.pack');
    Route::post('copilot/tools/link', [\App\Http\Controllers\CopilotToolsController::class, 'link'])->name('copilot.tools.link');
    Route::post('copilot/actions/{action}/reject', [\App\Http\Controllers\CopilotController::class, 'reject'])->whereNumber('action')->name('copilot.reject');

    // Follow-up tasks
    Route::prefix('tasks')->name('tasks.')->group(function () {
        Route::post('/activities', [\App\Http\Controllers\ActivitiesController::class, 'store'])->name('activities.store');
        Route::delete('/activities/{activity}', [\App\Http\Controllers\ActivitiesController::class, 'destroy'])->whereNumber('activity')->name('activities.destroy');
        $tk = \App\Http\Controllers\TasksController::class;
        Route::get('/', [$tk, 'index'])->name('index');
        Route::post('/', [$tk, 'store'])->name('store');
        Route::put('/{task}', [$tk, 'update'])->whereNumber('task')->name('update');
        Route::post('/{task}/done', [$tk, 'done'])->whereNumber('task')->name('done');
        Route::delete('/{task}', [$tk, 'destroy'])->whereNumber('task')->name('destroy');
    });

    Route::prefix('team')->name('team.')->group(function () {
        $team = \App\Http\Controllers\TeamController::class;
        Route::get('/', [$team, 'index'])->name('index');
        Route::post('/', [$team, 'store'])->name('store');
        Route::post('/profiles', [$team, 'profileSave'])->name('profiles.store');
        Route::put('/profiles/{profile}', [$team, 'profileSave'])->whereNumber('profile')->name('profiles.update');
        Route::delete('/profiles/{profile}', [$team, 'profileDelete'])->whereNumber('profile')->name('profiles.destroy');
        Route::put('/{member}', [$team, 'update'])->whereNumber('member')->name('update');
        Route::delete('/{member}', [$team, 'destroy'])->whereNumber('member')->name('destroy');
    });

    Route::prefix('ai')->name('ai.')->group(function () {
        $ai = \App\Http\Controllers\AiSettingsController::class;
        Route::get('/', [$ai, 'index'])->name('index');
        Route::post('/toggle', [$ai, 'toggle'])->name('toggle');
        Route::get('/agents/create', [$ai, 'create'])->name('create');
        Route::post('/agents', [$ai, 'store'])->name('store');
        Route::post('/agents/test', [$ai, 'test'])->name('test')->middleware('throttle:15,1');
        Route::get('/agents/{profile}/edit', [$ai, 'edit'])->name('edit');
        Route::put('/agents/{profile}', [$ai, 'update'])->name('update');
        Route::delete('/agents/{profile}', [$ai, 'destroy'])->name('destroy');

        $ins = \App\Http\Controllers\InsightsController::class;
        Route::get('/insights', [$ins, 'index'])->name('insights.index');
        Route::post('/insights', [$ins, 'generate'])->name('insights.generate')->middleware('throttle:6,1');
        Route::put('/insights/schedule', [$ins, 'schedule'])->name('insights.schedule');
        Route::delete('/insights/{report}', [$ins, 'destroy'])->whereNumber('report')->name('insights.destroy');

        $kn = \App\Http\Controllers\KnowledgeController::class;
        Route::prefix('knowledge')->name('knowledge.')->group(function () use ($kn) {
            Route::get('/', [$kn, 'index'])->name('index');
            Route::post('/faq', [$kn, 'storeFaq'])->name('faq');
            Route::post('/text', [$kn, 'storeText'])->name('text');
            Route::post('/file', [$kn, 'storeFile'])->name('file');
            Route::post('/site', [$kn, 'storeSite'])->name('site');
            Route::post('/import-products', [$kn, 'importProducts'])->name('import-products');
            Route::post('/import-kb', [$kn, 'importKb'])->name('import-kb');
            Route::post('/reindex', [$kn, 'reindexAll'])->name('reindex-all');
            Route::post('/ask', [$kn, 'ask'])->name('ask')->middleware('throttle:30,1');
            Route::post('/{source}/reindex', [$kn, 'reindex'])->whereNumber('source')->name('reindex');
            Route::delete('/{source}', [$kn, 'destroy'])->whereNumber('source')->name('destroy');
            Route::delete('/questions/{question}', [$kn, 'dismissQuestion'])->whereNumber('question')->name('question.dismiss');
        });
    });

    Route::get('/me/password', [\App\Http\Controllers\AccountPasswordController::class, 'edit'])->name('account.password.edit');
    Route::post('/me/password', [\App\Http\Controllers\AccountPasswordController::class, 'update'])->name('account.password.update');
    Route::get('/me/profile', [UserController::class, 'editProfile'])->name('profile.edit');
    Route::post('/me/profile', [UserController::class, 'updateProfile'])->name('profile.update');
    Route::post('/me/api-tokens', [UserController::class, 'createApiToken'])->name('profile.api-tokens.create')->middleware('plan.feature:api_access');
    Route::delete('/me/api-tokens/{tokenId}', [UserController::class, 'revokeApiToken'])->name('profile.api-tokens.revoke');

    Route::prefix('whatsapp')->middleware(['auth'])->name('whatsapp.')->group(function () {
        Route::get('/{id}', 'App\Http\Controllers\WhatsappController@index')->name('index');
        Route::get('/{id}/qr', 'App\Http\Controllers\WhatsappController@qr')->name('qr');
        Route::get('/{id}/status', 'App\Http\Controllers\WhatsappController@status')->name('status');
    });

    Route::resource('/campaigns', 'App\Http\Controllers\CampaignController')->middleware(['auth']);
    Route::resource('/contacts', 'App\Http\Controllers\ContactController')->middleware(['auth']);
    Route::resource('/campaign-items', 'App\Http\Controllers\CampaignItemController')->middleware(['auth']);;
    Route::get('/contact/{id}/data', [\App\Http\Controllers\ContactPrivacyController::class, 'export'])->whereNumber('id')->name('contacts.privacy.export')->middleware(['auth']);
    Route::post('/contact/{id}/erase', [\App\Http\Controllers\ContactPrivacyController::class, 'erase'])->whereNumber('id')->name('contacts.privacy.erase')->middleware(['auth']);
    Route::get('/contact/birthdays', [\App\Http\Controllers\BirthdaysController::class, 'index'])->name('contacts.birthdays')->middleware(['auth']);
    Route::get('/contact/duplicates', [\App\Http\Controllers\ContactDuplicatesController::class, 'index'])->name('contacts.duplicates')->middleware(['auth']);
    Route::post('/contact/duplicates/merge', [\App\Http\Controllers\ContactDuplicatesController::class, 'merge'])->name('contacts.duplicates.merge')->middleware(['auth']);
    Route::post('/contact/duplicates/ignore', [\App\Http\Controllers\ContactDuplicatesController::class, 'ignore'])->name('contacts.duplicates.ignore')->middleware(['auth']);
    Route::post('/contact/import', 'App\Http\Controllers\ContactController@import')->name('contacts.import')->middleware(['auth']);;
    // destructive: POST only (CSRF) and the person must type the confirmation word
    Route::post('/contact/clean', 'App\Http\Controllers\ContactController@clean')->name('contacts.clear')->middleware(['auth']);
    Route::get('/contact/photo/{id}', 'App\Http\Controllers\ContactController@photo')->name('contacts.photo')->middleware(['auth']);
    Route::post('/contact/bulk-delete', 'App\Http\Controllers\ContactController@bulkDelete')
        ->name('contacts.bulk-delete')
        ->middleware(['auth']); // Garanta que apenas usuários logados acessem
    Route::post('/contact/bulk-update', 'App\Http\Controllers\ContactController@bulkUpdate')->name('contacts.bulk-update')->middleware(['auth']);
    Route::post('/contact/bulk-status', 'App\Http\Controllers\ContactController@bulkStatus')
        ->name('contacts.bulk-status')
        ->middleware(['auth']); // Garanta que apenas usuários logados acessem

    Route::get('/campaigns/{campaign}/report', [CampaignController::class, 'report'])->name('campaigns.report');
    Route::post('/campaign-items/{id}/send', 'CampaignItemController@send')->name('campaign-items.send');
    Route::post('/campaign-items/{id}/generate', 'CampaignItemController@generate')->name('campaign-items.generate');
    Route::post('/campaign-items/{id}/generateAll', 'CampaignItemController@generateAll')->name('campaign-items.generateAll');
    Route::get('/campaign-items/{id}/logs', 'WhatsappJobController@index')->name('campaign-items.logs');
    Route::get('/campaign-items/{id}/logs', 'WhatsappJobController@index')->name('whatsapp-jobs.index');
    Route::post('/logout', 'LogoutController@perform')->name('logout.perform');
    Route::get('/logout', fn () => redirect('/'))->name('logout.legacy');  // an old bookmark or link: signing out needs a POST (a GET could be fired by any page)


    Route::post('/whatsapp-jobs/{id}/retry', [WhatsappJobController::class, 'retry'])
        ->name('whatsapp-jobs.retry')
        ->middleware(['auth']); // Garanta que apenas usuários logados acessem

    Route::post('/whatsapp-jobs/bulk-delete', [WhatsappJobController::class, 'bulkDelete'])
        ->name('whatsapp-jobs.bulk-delete')
        ->middleware(['auth']); // Garanta que apenas usuários logados acessem

    Route::post('/whatsapp-jobs/bulk-retry', [WhatsappJobController::class, 'bulkRetry'])
        ->name('whatsapp-jobs.bulk-retry')
        ->middleware(['auth']); // Garanta que apenas usuários logados acessem


        // 
    Route::group(['middleware' => ['auth', 'admin'], 'prefix' => 'admin'], function () {

        // Listagem e CRUD básico
        Route::get('/users', 'App\Http\Controllers\UserController@index')->name('users.index');
        Route::get('/users/{user}/edit', 'App\Http\Controllers\UserController@edit')->name('users.edit');
        Route::post('/users/{user}/update', 'App\Http\Controllers\UserController@update')->name('users.update');
        Route::delete('/users/{user}/delete', 'App\Http\Controllers\UserController@destroy')->name('users.destroy');

        // Ações de Controle de Status (As convenientes para sua VPS)
        Route::patch('/users/{user}/toggle-active', 'UserController@toggleActive')->name('users.toggleActive');
        Route::patch('/users/{user}/toggle-admin', 'UserController@toggleAdmin')->name('users.toggleAdmin');


        Route::get('/billing', [AdminBillingController::class, 'index'])->name('admin.billing.index');
        Route::post('/billing/invoices/{invoice}/paid', [AdminBillingController::class, 'markPaid'])->name('admin.billing.paid');
        Route::post('/billing/grant', [AdminBillingController::class, 'grant'])->name('admin.billing.grant');

        Route::get('/signup-welcome', [\App\Http\Controllers\AdminSignupWelcomeController::class, 'edit'])->name('admin.welcome.edit');
        Route::post('/signup-welcome', [\App\Http\Controllers\AdminSignupWelcomeController::class, 'update'])->name('admin.welcome.update');

        Route::get('/payment-gateway', [\App\Http\Controllers\AdminGatewayController::class, 'edit'])->name('admin.gateway.edit');
        Route::post('/payment-gateway', [\App\Http\Controllers\AdminGatewayController::class, 'update'])->name('admin.gateway.update');
        Route::post('/payment-gateway/webhook', [\App\Http\Controllers\AdminGatewayController::class, 'registerWebhook'])->name('admin.gateway.webhook');
        Route::post('/payment-gateway/test', [\App\Http\Controllers\AdminGatewayController::class, 'test'])->name('admin.gateway.test');

        Route::get('/panic/', [PanicController::class, 'index'])->name('panic.index');
        Route::post('/panic/clear', [PanicController::class, 'clear'])->name('admin.panic.clear');
        Route::post('/panic/toggle', [PanicController::class, 'toggle'])->name('admin.panic.toggle');
        Route::post('/panic/warmup', [PanicController::class, 'warmup'])->name('admin.panic.Warmup');
    });

    // Installable app + push (every signed-in person, no extra permission)
    Route::middleware('auth')->group(function () {
        $p = \App\Http\Controllers\PwaController::class;
        Route::get('/pwa', [$p, 'index'])->name('pwa.index');
        Route::get('/pwa/latest', [$p, 'latest'])->name('pwa.latest');
        Route::post('/pwa/subscribe', [$p, 'subscribe'])->name('pwa.subscribe');
        Route::post('/pwa/unsubscribe', [$p, 'unsubscribe'])->name('pwa.unsubscribe');
        Route::post('/pwa/test', [$p, 'test'])->middleware('throttle:10,1')->name('pwa.test');
    });

    Route::post('/notifications/clear', function () {
        auth()->user()->unreadNotifications->markAsRead();
        return back();
    })->name('notifications.clear')->middleware('auth');

    Route::prefix('instances')->group(function () {
        // Listagem de instâncias
        Route::get('/', [InstanceController::class, 'index'])->name('instances.index');

        // Tela de criação
        Route::get('/create', [InstanceController::class, 'create'])->name('instances.create');

        // Processar criação
        Route::post('/store', [InstanceController::class, 'store'])->name('instances.store');

        // Ver detalhes / Escanear QR Code
        Route::get('/{instance}', [InstanceController::class, 'show'])->name('instances.show');
        Route::post('/{instance}/warmup', [InstanceController::class, 'warmup'])->name('instances.warmup');

        // Deletar instância
        Route::delete('/{instance}', [InstanceController::class, 'destroy'])->name('instances.destroy');

        /**
         * Rota Estratégica: Atualizar Status via API
         * (Para quando o usuário clicar em "Atualizar" na tela de listagem)
         */
        Route::post('/{instance}/sync', [InstanceController::class, 'sync'])->name('instances.sync');
    });

    Route::get('/test-email', function () {
        $data = ['name' => 'Teste do Sistema', 'body' => 'O SMTP está funcionando corretamente!'];

        try {

            // Usamos send() aqui (e não queue) para ver o erro na tela imediatamente se falhar
            Mail::raw('Este é um e-mail de teste do seu sistema de WhatsApp.', function ($message) {
                $message->to(Auth::user()->email) // COLOQUE SEU E-MAIL AQUI
                    ->subject('Teste de Conexão SMTP');
            });

            return __('Test e-mail sent. Check your inbox (and spam).');
        } catch (\Exception $e) {
            report($e); // the SMTP error can carry host and user names: it goes to the log, not to the screen

            return response(__('The test e-mail could not be sent. See the application log.'), 500);
        }
    })->middleware('admin');
});

Route::get('/instagram-media/{message}', [\App\Http\Controllers\InstagramMediaController::class, 'show'])->middleware('signed')->name('instagram.media');

// payment providers return the customer here (some with a POST)
Route::match(['get', 'post'], '/billing/return/{invoice}', [\App\Http\Controllers\BillingController::class, 'returnFromProvider'])->whereNumber('invoice')->name('billing.return');
