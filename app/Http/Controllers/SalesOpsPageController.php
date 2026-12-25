<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Api\AccountsController as A;
use App\Http\Controllers\Api\CalendarSyncController as CS;
use App\Http\Controllers\Api\CatalogController as CT;
use App\Http\Controllers\Api\PortalController as PO;
use App\Http\Controllers\Api\ReferralController as RF;
use App\Http\Controllers\Api\CouponController as CP;
use App\Http\Controllers\Api\CallsController as CL;
use App\Http\Controllers\Api\LandingPagesController as LP;
use App\Http\Controllers\Api\QuotasController as QU;
use App\Http\Controllers\Api\AbTestsController as AB;
use App\Http\Controllers\Api\CurrencyController as CY;
use App\Http\Controllers\Api\ReceivablesController as RC;
use App\Http\Controllers\Api\ErpController as E;
use App\Http\Controllers\Api\PartnersController as P;
use App\Http\Controllers\Api\SalesOpsController as S;
use App\Models\Contact;
use App\Models\Product;
use App\Models\User;
use App\Services\Team\TeamContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Web screens of the sales operations (tickets, prices, leads, contracts, objects, partners, ERP, calendar).
 * Every action runs the same API controller method the REST API and the MCP tools use, so rules and validation
 * exist once; this class only checks the role of the person, calls it and turns the JSON into a flash message.
 */
class SalesOpsPageController extends Controller
{
    /** tab => [permission, label, icon] */
    public const TABS = [
        'tickets' => ['deals', 'Support tickets', 'bi-life-preserver'],
        'orders' => ['deals', 'Orders and catalog', 'bi-bag'],
        'payments' => ['deals', 'Payments (Pix/boleto)', 'bi-qr-code'],
        'landing' => ['forms', 'Landing pages', 'bi-window'],
        'quotas' => ['reports', 'Sales quotas', 'bi-bullseye'],
        'abtests' => ['campaigns.view', 'A/B tests', 'bi-shuffle'],
        'currencies' => ['deals', 'Currencies', 'bi-currency-exchange'],
        'calls' => ['contacts.view', 'Phone calls', 'bi-telephone'],
        'coupons' => ['automations', 'Discount coupons', 'bi-ticket-perforated'],
        'referrals' => ['deals', 'Referral program', 'bi-people-fill'],
        'portal' => ['automations', 'Customer portal', 'bi-person-badge'],
        'prices' => ['automations', 'Prices and discounts', 'bi-tags'],
        'leads' => ['automations', 'Lead assignment', 'bi-shuffle'],
        'contracts' => ['automations', 'Contracts', 'bi-file-earmark-text'],
        'objects' => ['automations', 'Custom objects', 'bi-boxes'],
        'partners' => ['automations', 'Partners and commissions', 'bi-people'],
        'erp' => ['automations', 'ERP (SAP)', 'bi-hdd-network'],
        'calendar' => ['any', 'Calendar', 'bi-calendar-week'],
    ];

    /** operation => [permission, controller, method, route parameter names taken from the form] */
    private const OPS = [
        'ticket.create' => ['deals', S::class, 'createTicket', []],
        'ticket.update' => ['deals', S::class, 'updateTicket', ['ticket']],
        'ticket.comment' => ['deals', S::class, 'commentTicket', ['ticket']],
        'ticket.article' => ['automations', \App\Http\Controllers\Api\HelpController::class, 'draftFromTicket', ['ticket']],
        'pricelist.create' => ['automations', S::class, 'createPriceList', []],
        'pricelist.item' => ['automations', S::class, 'setPriceItem', ['list']],
        'pricelist.delete' => ['automations', S::class, 'deletePriceList', ['list']],
        'policy.set' => ['automations', S::class, 'setDiscountPolicy', []],
        'approval.decide' => ['automations', S::class, 'decideApproval', ['approval']],
        'rule.create' => ['automations', S::class, 'createRule', []],
        'rule.update' => ['automations', S::class, 'updateRule', ['rule']],
        'rule.delete' => ['automations', S::class, 'deleteRule', ['rule']],
        'rule.run' => ['automations', S::class, 'reassignNow', []],
        'rule.apply' => ['automations', S::class, 'applyRules', []],
        'contract.create' => ['automations', A::class, 'createContract', []],
        'contract.send' => ['automations', A::class, 'sendContract', ['contract']],
        'contract.cancel' => ['automations', A::class, 'cancelContract', ['contract']],
        'object.define' => ['automations', A::class, 'defineObject', []],
        'object.delete' => ['automations', A::class, 'deleteObject', ['key']],
        'record.create' => ['automations', A::class, 'createRecord', ['key']],
        'record.delete' => ['automations', A::class, 'deleteRecord', ['record']],
        'partner.create' => ['automations', P::class, 'createPartner', []],
        'partner.update' => ['automations', P::class, 'updatePartner', ['partner']],
        'registration.approve' => ['automations', P::class, 'approveRegistration', ['registration']],
        'registration.reject' => ['automations', P::class, 'rejectRegistration', ['registration']],
        'commission.pay' => ['automations', P::class, 'payCommission', ['commission']],
        'commission.settings' => ['automations', P::class, 'setCommissionSettings', []],
        'erp.connect' => ['automations', E::class, 'connect', []],
        'erp.sync' => ['automations', E::class, 'sync', []],
        'erp.disconnect' => ['automations', E::class, 'disconnect', []],
        'charge.create' => ['deals', RC::class, 'create', []],
        'charge.send' => ['deals', RC::class, 'send', ['charge']],
        'charge.cancel' => ['deals', RC::class, 'cancel', ['charge']],
        'payacct.connect' => ['automations', RC::class, 'connect', []],
        'payacct.disconnect' => ['automations', RC::class, 'disconnect', []],
        'order.update' => ['deals', CT::class, 'updateOrder', ['order']],
        'catalog.update' => ['automations', CT::class, 'updateSettings', []],
        'landing.create' => ['forms', LP::class, 'store', []],
        'landing.update' => ['forms', LP::class, 'update', ['id']],
        'landing.delete' => ['forms', LP::class, 'destroy', ['id']],
        'quota.set' => ['automations', QU::class, 'set', []],
        'quota.delete' => ['automations', QU::class, 'destroy', ['id']],
        'ab.start' => ['campaigns.send', AB::class, 'start', ['id']],
        'ab.winner' => ['campaigns.send', AB::class, 'winner', ['id']],
        'ab.cancel' => ['campaigns.send', AB::class, 'cancel', ['id']],
        'fx.base' => ['automations', CY::class, 'setBase', []],
        'fx.rate' => ['automations', CY::class, 'setRate', []],
        'fx.revalue' => ['automations', CY::class, 'revalue', []],
        'calls.settings' => ['automations', CL::class, 'updateSettings', []],
        'calls.log' => ['contacts.manage', CL::class, 'store', []],
        'coupon.create' => ['automations', CP::class, 'store', []],
        'coupon.update' => ['automations', CP::class, 'update', ['coupon']],
        'coupon.delete' => ['automations', CP::class, 'destroy', ['coupon']],
        'referral.update' => ['automations', RF::class, 'updateSettings', []],
        'referral.link' => ['deals', RF::class, 'link', []],
        'referral.status' => ['deals', RF::class, 'update', ['referral']],
        'portal.update' => ['automations', PO::class, 'updateSettings', []],
        'portal.link' => ['contacts.manage', PO::class, 'createLink', []],
        'portal.revoke' => ['contacts.manage', PO::class, 'revoke', []],
        'calendar.update' => ['automations', CS::class, 'update', ['provider']],
        'calendar.disconnect' => ['automations', CS::class, 'disconnect', ['provider']],
        'calendar.sync' => ['automations', CS::class, 'sync', []],
    ];

    /** Calls an API controller method and returns [data, message, status]. */
    private function call(string $class, string $method, array $params = []): array
    {
        $res = app()->call([app($class), $method], $params);
        $json = method_exists($res, 'getData') ? (array) $res->getData(true) : [];

        return [$json['data'] ?? null, $json['message'] ?? '', method_exists($res, 'getStatusCode') ? $res->getStatusCode() : 200];
    }

    private function allowed(string $perm): bool
    {
        return $perm === 'any' || app(TeamContext::class)->can($perm);
    }

    public function index(Request $request, string $tab = 'tickets')
    {
        $tabs = collect(self::TABS)->filter(fn ($t) => $this->allowed($t[0]));
        abort_unless($tabs->has($tab), 403);
        $d = ['tab' => $tab, 'tabs' => $tabs, 'uid' => Auth::id()];
        $get = fn (string $c, string $m, array $p = []) => $this->call($c, $m, $p)[0];
        switch ($tab) {
            case 'tickets':
                $d += ['tickets' => $get(S::class, 'tickets')['tickets'] ?? [], 'stats' => $get(S::class, 'ticketStats')];
                break;
            case 'orders':
                $d += ['orders' => $get(CT::class, 'orders', [])['orders'] ?? [], 'catalog' => $this->allowed('automations') ? $get(CT::class, 'settings') : null];
                break;
            case 'landing':
                $svc = app(\App\Services\Landing\LandingPages::class);
                $d += ['pages' => \App\Models\LandingPage::where('user_id', Auth::id())->orderByDesc('id')->limit(100)->get()->map(fn ($p) => $svc->present($p) + ['stats' => $svc->stats($p, 30)])->all(),
                    'forms' => \App\Models\ContactForm::where('user_id', Auth::id())->orderBy('name')->get(['id', 'name'])];
                break;
            case 'quotas':
                $per = preg_match('/^\d{4}-(\d{2}|Q[1-4])$/i', (string) $request->query('period')) ? strtoupper((string) $request->query('period')) : \App\Services\Copilot\SalesQuotas::current();
                $owner = Auth::user();
                $d += ['period' => $per, 'att' => app(\App\Services\Copilot\SalesQuotas::class)->attainment($owner, $per), 'quotaList' => app(\App\Services\Copilot\SalesQuotas::class)->list($owner, $per), 'canConfig' => $this->allowed('automations'),
                    'members' => \App\Models\User::where('parent_user_id', $owner->id)->orderBy('name')->get(['id', 'name'])->prepend($owner)->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->all()];
                break;
            case 'abtests':
                $svc = app(\App\Services\Campaigns\AbTests::class);
                $d += ['tests' => \App\Models\AbTest::where('user_id', \Illuminate\Support\Facades\Auth::id())->orderByDesc('id')->limit(50)->get()->map(fn ($t) => $svc->present($t))->all(), 'canSend' => $this->allowed('campaigns.send')];
                break;
            case 'currencies':
                $d += ['fx' => $get(CY::class, 'show', []), 'canConfig' => $this->allowed('automations')];
                break;
            case 'calls':
                $d += ['calls' => $get(CL::class, 'index')['calls'] ?? [], 'tel' => $this->allowed('automations') ? $get(CL::class, 'settings', []) : null];
                break;
            case 'coupons':
                $d += ['coupons' => $get(CP::class, 'index')['coupons'] ?? []];
                break;
            case 'referrals':
                $d += ['ref' => $get(RF::class, 'settings'), 'referrals' => $get(RF::class, 'index')['referrals'] ?? [], 'ranking' => $get(RF::class, 'ranking')['ranking'] ?? [], 'canConfig' => $this->allowed('automations')];
                break;
            case 'portal':
                $d += ['portal' => $get(PO::class, 'settings')];
                break;
            case 'payments':
                $d += ['acct' => $get(RC::class, 'account'), 'charges' => $get(RC::class, 'charges')['charges'] ?? []];
                if (!$this->allowed('automations')) {
                    $d['acct']['webhook_token'] = null;
                }
                break;
            case 'prices':
                $d += ['lists' => $get(S::class, 'priceLists')['price_lists'] ?? [], 'policy' => $get(S::class, 'discountPolicy'), 'approvals' => $get(S::class, 'approvals')['approvals'] ?? [],
                    'products' => Product::where('user_id', Auth::id())->orderBy('name')->get(['id', 'name', 'sku'])];
                break;
            case 'leads':
                $d += ['rules' => $get(S::class, 'rules')['rules'] ?? [], 'coverage' => $get(S::class, 'territoryCoverage'), 'segments' => \App\Models\ContactSegment::where('user_id', Auth::id())->orderBy('name')->get(['id', 'name'])];
                break;
            case 'contracts':
                $d += ['contracts' => $get(A::class, 'contracts')['contracts'] ?? []];
                break;
            case 'objects':
                $d += ['objects' => $get(A::class, 'objects')['objects'] ?? []];
                break;
            case 'partners':
                $c = $get(P::class, 'commissions');
                $d += ['partners' => $get(P::class, 'partners')['partners'] ?? [], 'registrations' => $get(P::class, 'registrations')['registrations'] ?? [],
                    'commissions' => $c['commissions'] ?? [], 'summary' => $c['summary'] ?? [], 'settings' => $get(P::class, 'commissionSettings')];
                break;
            case 'erp':
                $d += ['erp' => $get(E::class, 'show')['connection'] ?? null];
                break;
            case 'calendar':
                $d += ['feed' => $get(A::class, 'calendarFeed'), 'sync' => $this->allowed('automations') ? ($get(CS::class, 'connections')['providers'] ?? []) : []];
                break;
        }
        $d['team'] = User::where(fn ($q) => $q->where('id', Auth::id())->orWhere('parent_user_id', Auth::id()))->where('active', true)->get(['id', 'name']);

        return view('salesops.index', $d);
    }

    public function act(Request $request, string $op)
    {
        $o = self::OPS[$op] ?? abort(404);
        abort_unless($this->allowed($o[0]), 403);
        $params = [];
        foreach ($o[3] as $name) {
            $params[$name] = in_array($name, ['key', 'provider'], true) ? (string) $request->input($name) : (int) $request->input($name);
        }
        try {
            [, $message, $status] = $this->call($o[1], $o[2], $params);
        } catch (ValidationException $e) {
            throw $e; // Laravel sends the person back with the field errors
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            return back()->withInput()->withErrors(['op' => $e->getMessage() ?: __('Not allowed.')]);
        }
        if ($status >= 400) {
            return back()->withInput()->withErrors(['op' => $message ?: __('Something went wrong.')]);
        }

        return back()->with('success', in_array($op, ['portal.link', 'referral.link'], true) ? __('Link:') . ' ' . $message : __('Saved.'));
    }

    /** Sends the person to Google / Microsoft to authorize the calendar. */
    public function calendarConnect(string $provider, \App\Services\Calendar\CalendarSync $sync)
    {
        abort_unless($this->allowed('automations') && in_array($provider, \App\Services\Calendar\CalendarSync::PROVIDERS, true), 403);
        if (!$sync->configured($provider)) {
            return redirect()->route('salesops.index', 'calendar')->withErrors(['op' => __('This calendar is not configured on the server.')]);
        }

        return redirect()->away($sync->authUrl($provider, CS::state((int) Auth::id(), $provider)));
    }

    /** OAuth return: stores the connection and runs the first sync. */
    public function calendarCallback(Request $request, string $provider, \App\Services\Calendar\CalendarSync $sync)
    {
        abort_unless($this->allowed('automations') && in_array($provider, \App\Services\Calendar\CalendarSync::PROVIDERS, true), 403);
        $back = redirect()->route('salesops.index', 'calendar');
        if ($request->filled('error') || !$request->filled('code') || !CS::stateValid((string) $request->input('state'), (int) Auth::id(), $provider)) {
            return $back->withErrors(['op' => __('The calendar authorization was cancelled or expired. Try again.')]);
        }
        try {
            $c = $sync->connect((int) Auth::id(), $provider, (string) $request->input('code'));
            $sync->sync($c);
        } catch (\Throwable $e) {
            report($e);

            return $back->withErrors(['op' => __('Could not connect the calendar: :m', ['m' => $e->getMessage()])]);
        }

        return $back->with('success', __('Calendar connected.'));
    }
}
