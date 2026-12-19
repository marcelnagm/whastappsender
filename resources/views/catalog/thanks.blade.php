<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow">
<title>{{ __('Order #:n', ['n' => $order->number]) }} · {{ $company }}</title>
<style>:root{--bg:#f4f6f8;--card:#fff;--text:#1d2733;--muted:#6b7785;--accent:#0d6efd}*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--text);font:16px/1.5 system-ui,-apple-system,Segoe UI,Roboto,sans-serif}.wrap{max-width:640px;margin:0 auto;padding:16px}.card{background:var(--card);border-radius:12px;padding:20px;margin-bottom:16px;box-shadow:0 1px 3px rgba(0,0,0,.08)}h1{font-size:1.4rem;margin:0 0 4px}.muted{color:var(--muted);font-size:.9rem}a.btn{display:inline-block;padding:10px 18px;border-radius:8px;background:var(--accent);color:#fff;text-decoration:none}table{width:100%;border-collapse:collapse}td{padding:6px 0;border-bottom:1px solid #e3e8ee}td:last-child{text-align:right}@media (prefers-color-scheme:dark){:root{--bg:#10161d;--card:#18212b;--text:#e8edf2;--muted:#93a1b0}}</style>
</head><body><div class="wrap">
<div class="card"><div class="muted">{{ $company }}</div><h1>{{ __('Thank you! Order #:n received.', ['n' => $order->number]) }}</h1><p class="muted">{{ __('We will contact you on :p.', ['p' => $order->customer_phone]) }}</p></div>
@if ($proposal)
<div class="card"><table>@foreach ((array) $proposal->items as $i)<tr><td>{{ $i['quantity'] ?? 1 }} × {{ $i['name'] }}</td><td>{{ number_format((float) ($i['total'] ?? 0), 2) }}</td></tr>@endforeach<tr><td><strong>{{ __('Total') }}</strong></td><td><strong>{{ number_format((float) $order->total, 2) }}</strong></td></tr></table></div>
@endif
@if ($how !== '')<div class="card"><strong>{{ __('How to pay:') }}</strong><p style="white-space:pre-line">{{ $how }}</p></div>@endif
@if ($errors->any())<div class="card" style="color:#dc3545">{{ $errors->first() }}</div>@endif
@if ($order->status === 'new' && $canPay)
  @if ($charge && $charge->status !== 'paid')
    <meta http-equiv="refresh" content="30">
    <div class="card"><strong>{{ __('Pay :v', ['v' => number_format((float) $charge->amount, 2)]) }}</strong>
      @if ($charge->pix_qr)<p><img alt="Pix" width="200" height="200" src="data:image/png;base64,{{ $charge->pix_qr }}"></p>@endif
      @if ($charge->pix_payload)<p class="muted">{{ __('Pix copy and paste:') }}</p><textarea readonly rows="3" style="width:100%" onclick="this.select()">{{ $charge->pix_payload }}</textarea>@endif
      @if ($charge->boleto_line)<p class="muted">{{ __('Boleto line:') }}</p><textarea readonly rows="2" style="width:100%" onclick="this.select()">{{ $charge->boleto_line }}</textarea>@if ($charge->boleto_url)<p><a class="btn" href="{{ $charge->boleto_url }}" rel="noopener">{{ __('Open boleto') }}</a></p>@endif @endif
      <p class="muted">{{ __('This page updates by itself when the payment is confirmed.') }}</p></div>
  @elseif (! $charge)
    <form method="POST" action="{{ route('catalog.pay', [$cfg->slug, $order->token]) }}" class="card">@csrf
      <strong>{{ __('Pay online') }}</strong>
      <p><label><input type="radio" name="method" value="pix" checked> Pix</label> &nbsp; <label><input type="radio" name="method" value="boleto"> Boleto</label></p>
      <p><input name="document" maxlength="20" placeholder="{{ __('CPF / CNPJ (required for boleto)') }}" style="width:100%;padding:10px;border:1px solid #e3e8ee;border-radius:8px"></p>
      <button class="btn" style="border:0;cursor:pointer">{{ __('Generate payment') }}</button>
    </form>
  @endif
@endif
<div class="card"><span class="muted">{{ __('Status') }}:</span> <strong>{{ __(ucfirst($order->status)) }}</strong></div>
</div></body></html>
