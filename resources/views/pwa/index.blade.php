@extends('layouts.app-master')

@section('template_title', __('Mobile app'))

@section('content')
<div class="container py-4" style="max-width:720px">
  <h1 class="h3 fw-bold mb-3"><i class="bi bi-phone me-2"></i>{{ __('Mobile app') }}</h1>
  <p class="text-muted small">{{ __('Install the CRM on your phone or computer and get a notification when a customer writes, a task is due or something needs your approval.') }}</p>

  <div class="card border-0 shadow-sm mb-3"><div class="card-body">
    <h2 class="h6 fw-bold">{{ __('Install') }}</h2>
    <p class="small text-muted mb-2" id="installHelp">{{ __('On iPhone: open this page in Safari, tap Share and Add to Home Screen. On Android and desktop Chrome or Edge: press the button.') }}</p>
    <button class="btn btn-primary" id="installBtn" hidden>{{ __('Install app') }}</button>
    <span class="badge text-bg-success" id="installed" hidden>{{ __('Installed') }}</span>
  </div></div>

  <div class="card border-0 shadow-sm"><div class="card-body">
    <h2 class="h6 fw-bold">{{ __('Notifications on this device') }}</h2>
    @if (! $configured)
      <div class="alert alert-warning border-0 small mb-0">{{ __('Push is not configured on the server. The administrator must run "php artisan webpush:keys" and add the line to the .env file.') }}</div>
    @else
      <p class="small text-muted" id="pushState">{{ $devices ? __('Devices registered: :n', ['n' => $devices]) : __('No device registered yet.') }}</p>
      <div class="d-flex gap-2 flex-wrap">
        <button class="btn btn-primary" id="pushOn">{{ __('Turn on notifications') }}</button>
        <button class="btn btn-outline-secondary" id="pushOff" hidden>{{ __('Turn off') }}</button>
        <button class="btn btn-outline-primary" id="pushTest" hidden>{{ __('Send a test') }}</button>
      </div>
      <div class="small text-danger mt-2" id="pushErr"></div>
    @endif
  </div></div>
</div>
@endsection

@section('js')
<script>
(function () {
  var P = window.samaPwa, csrf = document.querySelector('meta[name="csrf-token"]');
  var urls = { subscribe: @json(route('pwa.subscribe')), unsubscribe: @json(route('pwa.unsubscribe')), test: @json(route('pwa.test')) };
  function post(k, body) {
    return fetch(urls[k], { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf ? csrf.content : '{{ csrf_token() }}' }, body: JSON.stringify(body || {}) }).then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); });
  }
  var ib = document.getElementById('installBtn');
  function inst() { if (P.standalone()) { document.getElementById('installed').hidden = false; ib.hidden = true; } else if (P.canInstall()) { ib.hidden = false; } }
  document.addEventListener('sama:installable', inst); inst();
  ib.addEventListener('click', function () { P.install().then(inst); });

  var on = document.getElementById('pushOn'); if (!on) return;
  var off = document.getElementById('pushOff'), test = document.getElementById('pushTest'), err = document.getElementById('pushErr');
  if (!P.pushSupported()) { err.textContent = @json(__('This browser does not support push notifications.')); on.disabled = true; return; }
  function refresh() { P.current().then(function (s) { on.hidden = !!s; off.hidden = !s; test.hidden = !s; }); }
  refresh();
  on.addEventListener('click', function () { err.textContent = ''; P.enable(@json($publicKey), post).then(refresh).catch(function (e) { err.textContent = e.message === 'denied' ? @json(__('Permission denied in the browser.')) : e.message; }); });
  off.addEventListener('click', function () { P.disable(post).then(refresh); });
  test.addEventListener('click', function () { post('test').catch(function (e) { err.textContent = e.message; }); });
})();
</script>
@endsection
