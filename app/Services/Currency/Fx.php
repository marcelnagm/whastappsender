<?php

namespace App\Services\Currency;

use App\Models\CurrencySetting;
use App\Models\Deal;
use App\Models\ExchangeRate;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Multi-currency. Every amount the CRM adds up (reports, forecast, ranking, goals) is in the account's BASE currency, so a deal's
 * `value` always stays in the base currency; a deal in another currency also keeps `currency`, `original_value` and the `fx_rate`
 * used. Rates are typed by the owner (units of base for 1 unit of the currency, with the date they apply from); the rate used on a
 * date is the latest one on or before it. Open deals can be revalued when rates change; won and lost deals keep their rate.
 */
class Fx
{
    public static function code(mixed $c): ?string
    {
        $c = strtoupper(trim((string) $c));

        return preg_match('/^[A-Z]{3}$/', $c) ? $c : null;
    }

    public function base(int $uid): string
    {
        return CurrencySetting::baseFor($uid);
    }

    public function setBase(int $uid, string $code): string
    {
        $code = self::code($code) ?? throw ValidationException::withMessages(['base' => __('Use a 3-letter currency code, such as USD.')]);
        CurrencySetting::updateOrCreate(['user_id' => $uid], ['base' => $code]);

        return $code;
    }

    public function setRate(int $uid, string $currency, float $rate, ?string $on = null): ExchangeRate
    {
        $cur = self::code($currency) ?? throw ValidationException::withMessages(['currency' => __('Use a 3-letter currency code, such as USD.')]);
        if ($cur === $this->base($uid)) {
            throw ValidationException::withMessages(['currency' => __('The base currency always has rate 1.')]);
        }
        if (!($rate > 0 && $rate <= 1000000000)) {
            throw ValidationException::withMessages(['rate' => __('The rate must be greater than zero.')]);
        }
        $date = $on ? Carbon::parse($on)->toDateString() : now()->toDateString();

        return ExchangeRate::updateOrCreate(['user_id' => $uid, 'currency' => $cur, 'effective_on' => $date], ['rate' => round($rate, 8)]);
    }

    /** Rate (base per 1 unit) of a currency on a date; null when no rate is known yet. */
    public function rateOn(int $uid, string $currency, ?string $date = null): ?float
    {
        $cur = self::code($currency);
        if (!$cur) {
            return null;
        }
        if ($cur === $this->base($uid)) {
            return 1.0;
        }
        $r = ExchangeRate::where('user_id', $uid)->where('currency', $cur)->where('effective_on', '<=', $date ? Carbon::parse($date)->toDateString() : now()->toDateString())->orderByDesc('effective_on')->value('rate');

        return $r !== null ? (float) $r : null;
    }

    /** Latest rate of every currency + the base. */
    public function latest(int $uid): array
    {
        $out = [];
        foreach (ExchangeRate::where('user_id', $uid)->where('effective_on', '<=', now()->toDateString())->orderBy('effective_on')->get() as $r) {
            $out[$r->currency] = ['currency' => $r->currency, 'rate' => (float) $r->rate, 'effective_on' => $r->effective_on->toDateString()];
        }
        ksort($out);

        return array_values($out);
    }

    public function history(int $uid, string $currency): array
    {
        return ExchangeRate::where('user_id', $uid)->where('currency', self::code($currency) ?? '')->orderByDesc('effective_on')->limit(100)->get()
            ->map(fn ($r) => ['currency' => $r->currency, 'rate' => (float) $r->rate, 'effective_on' => $r->effective_on->toDateString()])->all();
    }

    /** @return float|null null when a needed rate is missing */
    public function convert(int $uid, float $amount, string $from, ?string $to = null, ?string $date = null): ?float
    {
        $to = $to ? (self::code($to) ?? '') : $this->base($uid);
        $rf = $this->rateOn($uid, $from, $date);
        $rt = $this->rateOn($uid, $to, $date);
        if (!$rf || !$rt) {
            return null;
        }

        return round($amount * $rf / $rt, 2);
    }

    /** Puts a deal in a currency: `value` becomes the base amount at the rate of the day. A deal with items stays in the base currency. */
    public function applyToDeal(Deal $deal, ?string $currency, float $amount): Deal
    {
        $uid = (int) $deal->user_id;
        $cur = $currency ? self::code($currency) : null;
        if ($currency && !$cur) {
            throw ValidationException::withMessages(['currency' => __('Use a 3-letter currency code, such as USD.')]);
        }
        if ($deal->exists && $deal->items()->exists() && $cur && $cur !== $this->base($uid)) {
            throw ValidationException::withMessages(['currency' => __('A deal with items is priced in the base currency.')]);
        }
        if (!$cur || $cur === $this->base($uid)) {
            $deal->forceFill(['currency' => null, 'original_value' => null, 'fx_rate' => null, 'value' => min(9999999999, $amount)])->save();

            return $deal;
        }
        $rate = $this->rateOn($uid, $cur, $deal->closed_at ? $deal->closed_at->toDateString() : null)
            ?? throw ValidationException::withMessages(['currency' => __('No exchange rate for :c yet. Add one first.', ['c' => $cur])]);
        $deal->forceFill(['currency' => $cur, 'original_value' => round($amount, 2), 'fx_rate' => $rate, 'value' => min(9999999999, round($amount * $rate, 2))])->save();

        return $deal;
    }

    /** Recalculates open foreign-currency deals at the latest rate. @return int deals changed */
    public function revalueOpen(int $uid): int
    {
        $n = 0;
        Deal::where('user_id', $uid)->where('status', 'open')->whereNotNull('currency')->whereNotNull('original_value')->get()->each(function (Deal $d) use ($uid, &$n) {
            $rate = $this->rateOn($uid, (string) $d->currency);
            if ($rate && $d->items()->doesntExist() && abs($rate - (float) $d->fx_rate) > 1e-9) {
                $d->forceFill(['fx_rate' => $rate, 'value' => min(9999999999, round((float) $d->original_value * $rate, 2))])->save();
                $n++;
            }
        });

        return $n;
    }

    /** Foreign-currency totals of open deals, for display beside the base total. */
    public function openByCurrency(int $uid): array
    {
        return Deal::where('user_id', $uid)->where('status', 'open')->whereNotNull('currency')->get()->groupBy('currency')
            ->map(fn ($g, $c) => ['currency' => $c, 'deals' => $g->count(), 'original' => round((float) $g->sum('original_value'), 2), 'in_base' => round((float) $g->sum('value'), 2)])->values()->all();
    }
}
