<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Models\Plan;
use App\Services\Billing\Entitlements;
use App\Services\Billing\SubscriptionService;
use App\Services\Billing\Currencies;
use App\Services\Payments\PayRequest;
use App\Services\Payments\PaymentResult;
use App\Services\Payments\PaymentService;
use App\Support\Document;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Customer side: see plans, subscribe / change / cancel, list invoices, pay (Pix / card, one-time or automatic renewal). */
class BillingController extends Controller
{
    public function __construct(private SubscriptionService $subscriptions, private Entitlements $entitlements, private PaymentService $payments)
    {
    }

    public function index()
    {
        $user = Auth::user();
        $subscription = $this->subscriptions->current($user);

        return view('billing.index', [
            'plans' => Plan::where('is_active', true)->orderBy('sort')->get(),
            'currentPlan' => $this->entitlements->plan($user),
            'subscription' => $subscription,
            'status' => $this->entitlements->status($user),
            'usage' => $this->entitlements->usageSummary($user),
            'openInvoice' => $subscription ? $subscription->openInvoice() : null,
            'invoices' => Invoice::where('user_id', $user->id)->orderByDesc('id')->limit(24)->get(),
            'enabled' => $this->entitlements->enabled(),
            'unlimited' => $this->entitlements->isUnlimited($user),
            'blocked' => $this->entitlements->isBlocked($user),
            'portal' => (bool) ($subscription && $subscription->gateway === 'stripe' && $subscription->gateway_customer_id && $subscription->auto_renew),
            'currency' => Currencies::forUser($user),
            'currencies' => $this->offeredCurrencies(),
        ]);
    }

    /** @return array<string,string> code => label of the currencies the customer can pay in now (BRL + those some ready gateway charges) */
    private function offeredCurrencies(): array
    {
        $out = [];
        foreach (Currencies::all() as $code => $def) {
            if ($code === Currencies::base() || $this->payments->available($code)) {
                $out[$code] = $def['symbol'] . ' · ' . $code;
            }
        }

        return $out;
    }

    /** Per-customer payment currency. Invoices issued from now on use it; the open one is replaced unless a payment already started. */
    public function setCurrency(Request $request)
    {
        $user = Auth::user();
        $code = strtoupper((string) $request->validate(['currency' => 'required|string|size:3'])['currency']);

        if (!array_key_exists($code, $this->offeredCurrencies())) {
            return back()->withErrors(['currency' => __('This currency is not available.')]);
        }
        if ($code === Currencies::forUser($user)) {
            return back();
        }

        $sub = $this->subscriptions->current($user);
        if ($sub && ($open = $sub->openInvoice()) && $open->gateway_invoice_id && strtoupper((string) $open->currency) !== $code) {
            return back()->withErrors(['currency' => __('A payment is in progress on the open invoice. Finish or wait for it before changing the currency.')]);
        }

        $user->forceFill(['billing_currency' => $code === Currencies::base() ? null : $code])->save();

        $notes = [];
        if ($sub && $sub->auto_renew && $sub->gateway_subscription_id) {
            // the provider keeps charging in the currency it was set up with: automatic renewal starts over in the new one
            $this->payments->disableRecurrence($sub);
            $notes[] = __('Automatic renewal was turned off because the currency changed. Turn it on again when you pay the next invoice.');
        }
        if ($sub) {
            $this->subscriptions->reissueOpenInvoice($sub->fresh());
        }
        if (!Currencies::pixAllowed($code)) {
            $notes[] = __('Pix is only available for payments in BRL. In :currency you pay by card or PayPal.', ['currency' => $code]);
        }

        return redirect()->route('billing.index')->with('success', __('Payment currency updated to :currency.', ['currency' => $code]))
            ->with($notes ? ['warning' => implode(' ', $notes)] : []);
    }

    public function subscribe(Request $request)
    {
        $data = $request->validate([
            'plan' => 'required|string|exists:plans,slug',
            'cycle' => 'nullable|in:monthly,yearly',
        ]);

        $plan = Plan::where('slug', $data['plan'])->where('is_active', true)->firstOrFail();
        $this->subscriptions->subscribe(Auth::user(), $plan, $data['cycle'] ?? 'monthly');

        return redirect()->route('billing.index')->with('success', __('Plan updated. Check the invoice below.'));
    }

    public function cancel()
    {
        if ($sub = $this->subscriptions->current(Auth::user())) {
            $this->subscriptions->cancel($sub, true);
        }

        return redirect()->route('billing.index')->with('success', __('Cancellation registered. You keep your plan until the end of the paid period.'));
    }

    public function resume()
    {
        if ($sub = $this->subscriptions->current(Auth::user())) {
            $this->subscriptions->resume($sub);
        }

        return redirect()->route('billing.index')->with('success', __('Subscription resumed.'));
    }

    /** Public hop for the providers that return the customer with a POST (no session cookie there): go on as a GET. */
    public function returnFromProvider(Invoice $invoice)
    {
        return redirect()->route('billing.invoice', $invoice, 303);
    }

    public function invoice(Request $request, Invoice $invoice)
    {
        abort_unless((int) $invoice->user_id === (int) Auth::id(), 403);

        $this->captureReturningPayPalOrder($request, $invoice);

        // Several providers can be active: the customer picks one (?gateway=asaas); default = first ready
        $gateway = $this->payments->gateway($request->query('gateway'), $invoice->currency);
        $available = collect($this->payments->available($invoice->currency))->map(fn ($g) => config("payments.providers.{$g->name()}.label", $g->name()))->all();
        $subscription = $invoice->subscription;

        return view('billing.invoice', [
            'invoice' => $invoice->load('plan'),
            'gateway' => $gateway,
            'available' => $available,
            'selected' => $gateway?->name(),
            'cardMode' => $gateway ? $gateway->cardMode() : 'token',
            'methods' => $gateway ? $this->payments->methodsFor($gateway, $invoice) : [],
            'pixBlocked' => !Currencies::pixAllowed($invoice->currency),
            'recurrenceAllowed' => $gateway && $gateway->supportsRecurrence(),
            'recurrenceDefault' => $gateway ? (bool) $gateway->config()->setting('recurrence_default') : false,
            'recurringCardOk' => $gateway && $gateway->supportsCardRecurrence() && $this->recurringCardAllowed($invoice),
            'cardRecurrenceSupported' => $gateway ? $gateway->supportsCardRecurrence() : false,
            'publicKey' => $gateway && $gateway->name() === 'mercadopago' ? $gateway->config()->public_key : null,
            'cardUrl' => $invoice->isOpen() ? (($invoice->gateway_payload ?? [])['redirect_url'] ?? null) : null,
            'pix' => $invoice->isOpen() ? (($invoice->gateway_payload ?? [])['pix'] ?? null) : null,
            'subscription' => $subscription,
            'lastError' => ($invoice->gateway_payload ?? [])['last_error'] ?? null,
        ]);
    }

    public function pay(Request $request, Invoice $invoice)
    {
        abort_unless((int) $invoice->user_id === (int) Auth::id(), 403);

        $data = $request->validate([
            'method' => 'required|in:card,pix',
            'gateway' => 'nullable|in:' . implode(',', \App\Models\PaymentGateway::PROVIDERS),
            'recurring' => 'nullable|boolean',
            // regional gateways do not use a CPF/CNPJ
            'document' => ($local = $this->payments->gateway($request->input('gateway'), $invoice->currency) instanceof \App\Services\Payments\LocalGateway) ? 'nullable|string|max:40' : 'required|string|max:20',
            'card_token' => 'nullable|string|max:255',
            'payment_method_id' => 'nullable|string|max:50',
            'issuer_id' => 'nullable|string|max:50',
        ]);

        if (!$local && !Document::valid($data['document'])) {
            return $this->payResponse($request, $invoice, ['document' => __('Enter a valid CPF or CNPJ.')], 422);
        }

        $user = Auth::user();
        $recurring = $request->boolean('recurring');

        $chosen = $this->payments->gateway($data['gateway'] ?? null, $invoice->currency);
        if ($data['method'] === 'card' && $recurring && $chosen && !$chosen->supportsCardRecurrence()) {
            return $this->payResponse($request, $invoice, ['recurring' => __('Automatic card renewal is not available with this payment provider. Pay by Pix to renew automatically.')], 422);
        }

        if ($data['method'] === 'card' && $recurring && !$this->recurringCardAllowed($invoice)) {
            return $this->payResponse($request, $invoice, ['recurring' => __('Automatic renewal on the card is only available when paying the full plan price. Pay this invoice once; renewal can be set up on the next one.')], 422);
        }

        $payRequest = new PayRequest(
            $data['method'], $recurring, (string) $user->email, (string) $user->name, $local ? '' : Document::digits($data['document']),
            $data['card_token'] ?? null, $data['payment_method_id'] ?? null, $data['issuer_id'] ?? null
        );

        try {
            $result = $this->payments->pay($user, $invoice, $payRequest, $data['gateway'] ?? null);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->payResponse($request, $invoice, collect($e->errors())->map(fn ($m) => $m[0])->all(), 422);
        }

        if ($result->redirectUrl && $result->status === PaymentResult::PENDING && !$request->wantsJson()) {
            return redirect()->away($result->redirectUrl); // the provider's secure card page
        }

        if ($request->wantsJson()) {
            return response()->json($result->toArray() + ['paid' => $result->isPaid()], in_array($result->status, [PaymentResult::REJECTED, PaymentResult::ERROR], true) ? 422 : 200);
        }

        if ($result->isPaid()) {
            return redirect()->route('billing.invoice', $invoice)->with('success', __('Payment approved. Thank you!'));
        }
        if (in_array($result->status, [PaymentResult::REJECTED, PaymentResult::ERROR], true)) {
            return redirect()->route('billing.invoice', $invoice)->withErrors(['payment' => $result->message])->withInput($request->except('card_token'));
        }

        return redirect()->route('billing.invoice', $invoice)->with('success', $result->message ?: ($result->pix ? __('Pix generated. Pay with the QR code below.') : __('Payment being processed.')));
    }

    /**
     * PayPal sends the customer back with ?token=<order id>: the order is captured now instead of waiting for the webhook.
     * Only the order we created for this very invoice is accepted.
     */
    private function captureReturningPayPalOrder(Request $request, Invoice $invoice): void
    {
        $token = (string) $request->query('token', '');
        if ($token === '' || !$invoice->isOpen() || $invoice->gateway !== 'paypal' || $invoice->gateway_invoice_id !== $token) {
            return;
        }

        try {
            app(\App\Services\Payments\GatewayWebhookHandler::class)->handle('paypal', 'CHECKOUT.ORDER.APPROVED', $token);
            $invoice->refresh();
        } catch (\Throwable $e) {
            \Log::warning('PayPal capture on return failed: ' . $e->getMessage());   // the webhook will do it
        }
    }

    /** Polled by the checkout page while it waits for a Pix / first recurring charge. */
    public function status(Invoice $invoice)
    {
        abort_unless((int) $invoice->user_id === (int) Auth::id(), 403);

        return response()->json(['status' => $invoice->fresh()->status, 'paid' => $invoice->fresh()->status === Invoice::PAID]);
    }

    /** Stripe's customer portal (change card, see Stripe's receipts, cancel the renewal). */
    public function portal()
    {
        $sub = $this->subscriptions->current(Auth::user());
        $gateway = $sub && $sub->gateway_customer_id && $sub->gateway === 'stripe' ? $this->payments->gateway('stripe') : null;
        $url = $gateway instanceof \App\Services\Payments\StripeGateway ? $gateway->portalUrl($sub->gateway_customer_id, route('billing.index')) : null;

        return $url ? redirect()->away($url)
            : redirect()->route('billing.index')->withErrors(['portal' => __('Could not open the card management page right now. Try again in a moment.')]);
    }

    public function stopAutoRenew()
    {
        if (($sub = $this->subscriptions->current(Auth::user())) && $sub->auto_renew) {
            $this->payments->disableRecurrence($sub);
        }

        return redirect()->route('billing.index')->with('success', __('Automatic renewal turned off. You will receive each invoice to pay manually.'));
    }

    /** The provider charges a fixed amount every cycle, so only an invoice at full plan price can start a card authorization. */
    private function recurringCardAllowed(Invoice $invoice): bool
    {
        $plan = $invoice->plan;

        return $plan && !$plan->isFree() && (int) $invoice->amount_cents === (int) $plan->priceFor($invoice->cycle ?: 'monthly');
    }

    private function payResponse(Request $request, Invoice $invoice, array $errors, int $status)
    {
        if ($request->wantsJson()) {
            return response()->json(['status' => 'error', 'errors' => $errors, 'message' => reset($errors)], $status);
        }

        return redirect()->route('billing.invoice', $invoice)->withErrors($errors)->withInput($request->except('card_token'));
    }
}
