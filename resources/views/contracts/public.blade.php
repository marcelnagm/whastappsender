<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow">
<title>{{ $c->title }} · {{ $company }}</title>
<style>
  :root{--bg:#f4f6f8;--card:#fff;--text:#1d2733;--muted:#6b7785;--line:#e3e8ee;--accent:#0d6efd;--ok:#198754;--bad:#dc3545}
  *{box-sizing:border-box} body{margin:0;background:var(--bg);color:var(--text);font:16px/1.5 system-ui,-apple-system,Segoe UI,Roboto,sans-serif}
  .wrap{max-width:760px;margin:0 auto;padding:16px}.card{background:var(--card);border-radius:12px;padding:20px;margin-bottom:16px;box-shadow:0 1px 3px rgba(0,0,0,.08)}
  h1{font-size:1.4rem;margin:0 0 4px}.muted{color:var(--muted);font-size:.9rem}.pre{white-space:pre-line}
  .badge{display:inline-block;padding:2px 10px;border-radius:99px;font-size:.8rem;color:#fff}.b-ok{background:var(--ok)}.b-bad{background:var(--bad)}.b-warn{background:#b7791f}
  input[type=text]{width:100%;padding:10px;border:1px solid var(--line);border-radius:8px;font:inherit}
  button{font:inherit;padding:10px 18px;border:0;border-radius:8px;cursor:pointer;color:#fff;background:var(--accent)}button.alt{background:transparent;color:var(--bad);border:1px solid var(--bad)}
  .err{color:var(--bad)}.done{background:#d1e7dd;color:#0f5132;padding:10px 14px;border-radius:8px;margin-bottom:12px}
  @media (prefers-color-scheme:dark){:root{--bg:#10161d;--card:#18212b;--text:#e8edf2;--muted:#93a1b0;--line:#2a3643}input[type=text]{background:#10161d;color:var(--text)}}
  @media print{body{background:#fff}.noprint{display:none!important}.card{box-shadow:none;border:1px solid var(--line)}}
</style>
</head>
<body>
<div class="wrap">
  @if (session('done'))<div class="done">{{ session('done') }}</div>@endif
  <div class="card">
    <div class="muted">{{ $company }} · {{ __('Contract') }} #{{ $c->number }}</div>
    <h1>{{ $c->title }}</h1>
    @if ($c->status === 'signed')<span class="badge b-ok">{{ __('Signed') }}</span>@elseif ($c->status === 'declined')<span class="badge b-bad">{{ __('Declined') }}</span>@elseif ($c->status === 'expired')<span class="badge b-warn">{{ __('Expired') }}</span>@endif
    <p class="pre">{{ $c->body }}</p>
  </div>
  @if ($c->status === 'signed')
    <div class="card muted">{{ __('Signed by :name on :date', ['name' => $c->signed_name, 'date' => $c->signed_at->format('d/m/Y H:i')]) }} · <code>{{ substr((string) $c->signed_hash, 0, 16) }}</code></div>
  @elseif ($c->status === 'sent')
    <div class="card noprint">
      <form method="POST" action="{{ route('contracts.public.sign', $c->token) }}">
        @csrf
        <label>{{ __('Type your full name') }}<input type="text" name="name" required minlength="3" maxlength="120" value="{{ old('name') }}"></label>
        @error('name')<div class="err">{{ $message }}</div>@enderror
        <p><label><input type="checkbox" name="agree" value="1" required> {{ __('I read and accept this contract.') }}</label></p>
        @error('agree')<div class="err">{{ $message }}</div>@enderror
        <button type="submit">{{ __('Sign') }}</button>
      </form>
      <form method="POST" action="{{ route('contracts.public.decline', $c->token) }}" style="margin-top:12px">@csrf<button class="alt" type="submit">{{ __('Decline') }}</button></form>
    </div>
  @endif
</div>
</body>
</html>
