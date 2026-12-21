<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow">
<title>{{ $cfg->title }} · {{ $company }}</title>
<style>:root{--bg:#f4f6f8;--card:#fff;--text:#1d2733;--muted:#6b7785;--line:#e3e8ee;--accent:#0d6efd;--bad:#dc3545}*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--text);font:16px/1.5 system-ui,-apple-system,Segoe UI,Roboto,sans-serif}.wrap{max-width:720px;margin:0 auto;padding:16px 16px 120px}.card{background:var(--card);border-radius:12px;padding:16px;margin-bottom:12px;box-shadow:0 1px 3px rgba(0,0,0,.08)}h1{font-size:1.4rem;margin:0 0 4px}.muted{color:var(--muted);font-size:.9rem}.p{display:flex;gap:12px;align-items:center}.p img{width:64px;height:64px;object-fit:cover;border-radius:8px;background:var(--line)}.p .t{flex:1;min-width:0}.price{font-weight:600}.qty{display:flex;align-items:center;gap:6px}.qty button{width:34px;height:34px;padding:0;font-size:1.2rem;border-radius:8px}.qty input{width:48px;text-align:center;padding:6px;margin:0}input,textarea{width:100%;padding:10px;border:1px solid var(--line);border-radius:8px;font:inherit;margin:4px 0 10px;background:var(--card);color:var(--text)}button{font:inherit;padding:10px 18px;border:0;border-radius:8px;cursor:pointer;color:#fff;background:var(--accent)}.bar{position:fixed;left:0;right:0;bottom:0;background:var(--card);border-top:1px solid var(--line);padding:12px 16px}.bar .in{max-width:720px;margin:0 auto;display:flex;justify-content:space-between;align-items:center;gap:12px}.err{color:var(--bad);margin-bottom:8px}[hidden]{display:none!important}@media (prefers-color-scheme:dark){:root{--bg:#10161d;--card:#18212b;--text:#e8edf2;--muted:#93a1b0;--line:#2a3643}}</style>
</head><body><div class="wrap">
<div class="card"><div class="muted">{{ $company }}</div><h1>{{ $cfg->title }}</h1>@if ($cfg->intro)<p>{{ $cfg->intro }}</p>@endif</div>
@if ($errors->any())<div class="card err">{{ $errors->first() }}</div>@endif
<form method="POST" action="{{ route('catalog.checkout', $cfg->slug) }}" id="f">
@csrf
@if ($contact)<input type="hidden" name="c" value="{{ request('c') }}">@endif
@forelse ($products as $p)
  <div class="card p" data-price="{{ $p->price }}">
    @if ($p->image_url)<img src="{{ $p->image_url }}" alt="" loading="lazy" referrerpolicy="no-referrer">@endif
    <div class="t"><div>{{ $p->name }}</div>@if ($p->description)<div class="muted">{{ \Illuminate\Support\Str::limit($p->description, 120) }}</div>@endif<div class="price">{{ number_format((float) $p->price, 2) }}@if ($p->unit) <span class="muted">/ {{ $p->unit }}</span>@endif</div></div>
    <div class="qty"><button type="button" data-d="-1" aria-label="-">−</button><input type="number" min="0" max="{{ \App\Services\Catalog\Catalog::MAX_QTY }}" name="items[{{ $p->id }}]" value="{{ old('items.' . $p->id, 0) }}" inputmode="numeric"><button type="button" data-d="1" aria-label="+">+</button></div>
  </div>
@empty
  <div class="card">{{ __('No products available right now.') }}</div>
@endforelse
@if ($products->isNotEmpty())
<div class="card" id="data" hidden>
  <label>{{ __('Your name') }}<input type="text" name="name" required maxlength="120" value="{{ old('name', $contact->name ?? '') }}"></label>
  <label>{{ __('Phone / WhatsApp') }}<input type="tel" name="phone" required maxlength="40" value="{{ old('phone', $contact->contact ?? '') }}"></label>
  <label>{{ __('E-mail (optional)') }}<input type="email" name="email" maxlength="160" value="{{ old('email', $contact->email ?? '') }}"></label>
  @if ($cfg->ask_address)<label>{{ __('Delivery address') }}<textarea name="address" rows="2" required maxlength="500">{{ old('address') }}</textarea></label>@endif
  <label>{{ __('Discount coupon (optional)') }}<input name="coupon" maxlength="32" autocomplete="off" value="{{ old('coupon') }}"></label>
  <label>{{ __('Notes (optional)') }}<textarea name="note" rows="2" maxlength="500">{{ old('note') }}</textarea></label>
</div>
<div class="bar"><div class="in"><div><div class="muted"><span id="n">0</span> {{ __('items') }}</div><div class="price" id="total">0.00</div></div><button type="button" id="next" disabled>{{ __('Continue') }}</button><button id="send" hidden>{{ __('Place order') }}</button></div></div>
@endif
</form>
</div>
<script>
(function () {
  var f = document.getElementById('f'); if (!f) return;
  var cards = f.querySelectorAll('.p'), n = document.getElementById('n'), total = document.getElementById('total'), next = document.getElementById('next'), send = document.getElementById('send'), data = document.getElementById('data');
  function calc() { var c = 0, t = 0; cards.forEach(function (el) { var q = parseInt(el.querySelector('input').value, 10) || 0; c += q; t += q * parseFloat(el.dataset.price); }); n.textContent = c; total.textContent = t.toFixed(2); if (next) next.disabled = c === 0; }
  cards.forEach(function (el) {
    var i = el.querySelector('input');
    el.querySelectorAll('button').forEach(function (b) { b.addEventListener('click', function () { i.value = Math.max(0, (parseInt(i.value, 10) || 0) + parseInt(b.dataset.d, 10)); calc(); }); });
    i.addEventListener('input', calc);
  });
  if (next) next.addEventListener('click', function () { data.hidden = false; next.hidden = true; send.hidden = false; data.scrollIntoView({ behavior: 'smooth' }); });
  @if ($errors->any()) if (data) { data.hidden = false; if (next) next.hidden = true; if (send) send.hidden = false; } @endif
  calc();
})();
</script></body></html>
