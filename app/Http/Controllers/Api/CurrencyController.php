<?php

namespace App\Http\Controllers\Api;

use App\Models\Deal;
use App\Services\Currency\Fx;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Base currency, exchange rates, conversion and foreign-currency deals. */
class CurrencyController extends ApiController
{
    public function __construct(private Fx $fx)
    {
    }

    private function shape(): array
    {
        $uid = Auth::id();

        return ['base' => $this->fx->base($uid), 'rates' => $this->fx->latest($uid), 'open_by_currency' => $this->fx->openByCurrency($uid)];
    }

    public function show()
    {
        return $this->success($this->shape());
    }

    public function setBase(Request $request)
    {
        $d = $request->validate(['base' => 'required|string|max:3']);
        $this->fx->setBase(Auth::id(), $d['base']);

        return $this->success($this->shape());
    }

    public function setRate(Request $request)
    {
        $d = $request->validate(['currency' => 'required|string|max:3', 'rate' => 'required|numeric', 'effective_on' => 'nullable|date']);
        $this->fx->setRate(Auth::id(), $d['currency'], (float) $d['rate'], $d['effective_on'] ?? null);

        return $this->success($this->shape(), '', 201);
    }

    public function history(string $currency)
    {
        return $this->success(['history' => $this->fx->history(Auth::id(), $currency)]);
    }

    public function convert(Request $request)
    {
        $d = $request->validate(['amount' => 'required|numeric|min:0|max:9999999999', 'from' => 'required|string|max:3', 'to' => 'nullable|string|max:3', 'date' => 'nullable|date']);
        $out = $this->fx->convert(Auth::id(), (float) $d['amount'], $d['from'], $d['to'] ?? null, $d['date'] ?? null);
        if ($out === null) {
            return $this->error(__('No exchange rate for this currency yet. Add one first.'), 422);
        }

        return $this->success(['amount' => (float) $d['amount'], 'from' => strtoupper($d['from']), 'to' => strtoupper($d['to'] ?? $this->fx->base(Auth::id())), 'result' => $out]);
    }

    public function revalue()
    {
        return $this->success(['revalued' => $this->fx->revalueOpen(Auth::id())]);
    }

    public function dealCurrency(Request $request, int $deal)
    {
        $d = $request->validate(['currency' => 'nullable|string|max:3', 'amount' => 'required|numeric|min:0|max:9999999999']);
        $deal = Deal::where('user_id', Auth::id())->findOrFail($deal);
        $deal = $this->fx->applyToDeal($deal, $d['currency'] ?? null, (float) $d['amount']);

        return $this->success($deal->only(['id', 'currency', 'original_value', 'fx_rate', 'value']));
    }
}
