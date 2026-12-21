<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow">
<title>{{ $setting->title ?: __('A friend recommended us') }} · {{ $company }}</title>
<style>:root{--bg:#f4f6f8;--card:#fff;--text:#1d2733;--muted:#6b7785;--accent:#0d6efd}*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--text);font:16px/1.5 system-ui,-apple-system,Segoe UI,Roboto,sans-serif}.wrap{max-width:520px;margin:0 auto;padding:16px}.card{background:var(--card);border-radius:12px;padding:20px;margin-bottom:16px;box-shadow:0 1px 3px rgba(0,0,0,.08)}h1{font-size:1.4rem;margin:0 0 6px}.muted{color:var(--muted);font-size:.9rem}input{width:100%;padding:10px;border:1px solid #e3e8ee;border-radius:8px;font:inherit;margin-bottom:10px}button{padding:10px 18px;border:0;border-radius:8px;background:var(--accent);color:#fff;font:inherit;cursor:pointer}.hp{position:absolute;left:-9999px}@media (prefers-color-scheme:dark){:root{--bg:#10161d;--card:#18212b;--text:#e8edf2;--muted:#93a1b0}input{background:#10161d;color:var(--text);border-color:#2a3644}}</style>
</head><body><div class="wrap"><div class="card">
<div class="muted">{{ $company }}</div>
@if ($done)
  <h1>{{ __('Thank you!') }}</h1><p>{{ __('We received your details and will get in touch soon.') }}</p>
@else
  <h1>{{ $setting->title ?: __('A friend recommended us') }}</h1>
  <p class="muted">{{ __(':n recommended you. Leave your details and we will contact you.', ['n' => $referrer->name]) }}</p>
  @if ($errors->any())<p style="color:#dc3545">{{ $errors->first() }}</p>@endif
  <form method="POST" action="{{ route('referral.submit', $code) }}">@csrf
    <input name="name" required minlength="2" maxlength="120" placeholder="{{ __('Your name') }}" value="{{ old('name') }}">
    <input name="phone" required maxlength="40" inputmode="tel" placeholder="{{ __('Your WhatsApp with area code') }}" value="{{ old('phone') }}">
    <input class="hp" name="website" tabindex="-1" autocomplete="off">
    <button>{{ __('Send') }}</button>
  </form>
  @if ($setting->terms)<p class="muted" style="white-space:pre-line;margin-top:14px">{{ $setting->terms }}</p>@endif
@endif
</div></div></body></html>
