<?php

namespace App\Http\Controllers\Api;

use App\Models\Charge;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Order;
use App\Services\Receivables\Receivables;
use App\Services\Team\TeamContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Pix / boleto charges with the account's own Asaas key. */
class ReceivablesController extends ApiController
{
    public function account(Receivables $s)
    {
        $a = $s->account((int) Auth::id());

        return $this->success(['connected' => (bool) $a, 'provider' => $a?->provider, 'sandbox' => $a?->sandbox, 'status' => $a?->status,
            'webhook_url' => $s->webhookUrl((int) Auth::id()), 'webhook_token' => $a ? $a->webhook_token : null]);
    }

    public function connect(Request $r, Receivables $s)
    {
        $d = $r->validate(['api_key' => 'required|string|min:20|max:400', 'sandbox' => 'sometimes|boolean']);
        try {
            $a = $s->connect((int) Auth::id(), $d['api_key'], (bool) ($d['sandbox'] ?? false));
        } catch (\Throwable $e) {
            return $this->error($e->getMessage(), 422);
        }

        return $this->success(['connected' => true, 'webhook_url' => $s->webhookUrl((int) Auth::id()), 'webhook_token' => $a->webhook_token], 'Connected');
    }

    public function disconnect(Receivables $s)
    {
        $s->disconnect((int) Auth::id());

        return $this->success(['disconnected' => true]);
    }

    public function charges(Request $r, Receivables $s)
    {
        $rows = Charge::where('user_id', Auth::id())->when($r->filled('status'), fn ($q) => $q->where('status', $r->input('status')))->latest('id')->limit(min(200, (int) $r->input('limit', 50)))->get();

        return $this->success(['charges' => $rows->map(fn ($c) => $s->row($c))]);
    }

    public function show(Receivables $s, int $charge)
    {
        return $this->success($s->row(Charge::where('user_id', Auth::id())->findOrFail($charge)));
    }

    public function create(Request $r, Receivables $s)
    {
        $d = $r->validate(['contact_id' => 'required_without_all:order_id,deal_id|integer', 'order_id' => 'nullable|integer', 'deal_id' => 'nullable|integer', 'amount' => 'nullable|numeric|min:0',
            'method' => 'nullable|in:pix,boleto,any', 'due_days' => 'nullable|integer|min:1|max:60', 'description' => 'nullable|string|max:200', 'document' => 'nullable|string|max:20', 'send' => 'sometimes|boolean']);
        $uid = (int) Auth::id();
        $order = !empty($d['order_id']) ? Order::where('user_id', $uid)->findOrFail($d['order_id']) : null;
        $deal = !empty($d['deal_id']) ? Deal::where('user_id', $uid)->findOrFail($d['deal_id']) : ($order?->deal_id ? Deal::find($order->deal_id) : null);
        $contactId = $d['contact_id'] ?? $order?->contact_id ?? $deal?->contact_id;
        $contact = Contact::where('user_id', $uid)->findOrFail($contactId);
        $amount = (float) ($d['amount'] ?? $order?->total ?? $deal?->value ?? 0);
        $c = $s->charge($uid, $contact, $amount, $d, $order, $deal);
        $out = $s->row($c);
        if ($r->boolean('send')) {
            $out['message'] = $s->send($c, TeamContext::actor($r)?->id);
        }

        return $this->success($out, 'Created', 201);
    }

    public function send(Request $r, Receivables $s, int $charge)
    {
        return $this->success($s->send(Charge::where('user_id', Auth::id())->findOrFail($charge), TeamContext::actor($r)?->id));
    }

    public function cancel(Receivables $s, int $charge)
    {
        return $this->success($s->row($s->cancel(Charge::where('user_id', Auth::id())->findOrFail($charge))));
    }
}
