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
<div class="card"><span class="muted">{{ __('Status') }}:</span> <strong>{{ __(ucfirst($order->status)) }}</strong></div>
</div></body></html>
