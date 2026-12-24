@extends('layouts.app-master')

@section('template_title', __('LINE, Zalo, Viber and more'))

@section('content')
<div class="container-fluid py-4">
  <div class="row justify-content-center"><div class="col-lg-10">
    <h1 class="h3 mb-4 fw-bold"><i class="bi bi-chat-left-dots text-primary me-2"></i>{{ __('LINE, Zalo, Viber and more') }}</h1>

    @if (session('success'))<div class="alert alert-success border-0">{{ session('success') }}</div>@endif
    @if (session('error'))<div class="alert alert-danger border-0">{{ session('error') }}</div>@endif
    @if (!$httpsReady)
      <div class="alert alert-warning border-0">{{ __('These messengers only deliver messages to https addresses. Set APP_URL to your public https domain.') }}</div>
    @endif
    <p class="text-muted small">{{ __('Text conversations: customers write first, the Chat and the AI agent answer through the same account. Campaigns stay on WhatsApp.') }}</p>

    <div class="row g-3 mb-4">
      @foreach ($drivers as $key => $driver)
        <div class="col-md-6"><div class="card shadow-sm h-100"><div class="card-body">
          <h2 class="h6"><i class="bi {{ $driver->icon() }} me-1"></i>{{ $driver->label() }}</h2>
          <form method="POST" action="{{ route('messengers.store', $key) }}" class="vstack gap-2">
            @csrf
            @foreach ($driver->fields() as $field => $meta)
              <input type="{{ $meta['secret'] ? 'password' : 'text' }}" name="{{ $field }}" autocomplete="off" class="form-control form-control-sm @if(old('_c') === $key) @error($field) is-invalid @enderror @endif" placeholder="{{ __($meta['label']) }}" required>
            @endforeach
            <button class="btn btn-primary btn-sm">{{ __('Connect') }}</button>
            @if ($driver instanceof \App\Services\Messengers\SupportsOAuth)
              <button class="btn btn-outline-primary btn-sm" formaction="{{ route('messengers.oauth.start', $key) }}" formnovalidate>{{ __('Sign in with :channel', ['channel' => $driver->label()]) }}</button>
              <div class="small text-muted">{{ __('No token needed to sign in. Register this redirect URL in your app:') }} <code class="user-select-all">{{ \App\Services\Messengers\MessengerOAuth::redirectUri($key) }}</code></div>
            @endif
          </form>
        </div></div></div>
      @endforeach
    </div>
    @if ($errors->any())<div class="alert alert-danger border-0">{{ $errors->first() }}</div>@endif

    <div class="card shadow-sm">
      <div class="table-responsive">
        <table class="table align-middle mb-0">
          <thead class="table-light"><tr><th>{{ __('Account') }}</th><th>{{ __('Channel') }}</th><th>{{ __('Webhook URL') }}</th><th></th></tr></thead>
          <tbody>
          @forelse ($accounts as $a)
            @php($d = $drivers[$a->channel])
            <tr>
              <td class="fw-semibold">{{ $a->name }}<div class="small text-muted">{{ $a->ext_username }}</div></td>
              <td><i class="bi {{ $d->icon() }} me-1"></i>{{ $d->label() }}</td>
              <td class="small">
                @if ($d->inboundMode() === 'poll')
                  <span class="text-muted">{{ __('Messages are read every 5 minutes') }}</span>
                @elseif ($d->inboundMode() === 'manual')
                  <code class="user-select-all">{{ $d->webhookUrl($a, $d->secretInUrl()) }}</code>
                  @if ($a->channel === 'wechat')<div class="text-muted">{{ __('Token') }}: <code class="user-select-all">{{ $a->ext_secret }}</code></div>@endif
                  <div class="text-muted">{{ $a->channel === 'wechat' ? __('Paste both in the WeChat Official Account console (server configuration, plaintext mode).') : __('Configure this inbound URL in the provider console.') }}</div>
                @else
                  <span class="text-muted">{{ __('Registered automatically') }}</span>
                @endif
              </td>
              <td class="text-end">
                @if ($d->inboundMode() === 'poll')<form method="POST" action="{{ route('messengers.sync', $a) }}" class="d-inline">@csrf<button class="btn btn-sm btn-outline-primary">{{ __('Synchronize now') }}</button></form>@endif
                <form method="POST" action="{{ route('messengers.reconnect', $a) }}" class="d-inline">@csrf<button class="btn btn-sm btn-outline-secondary">{{ __('Register webhook again') }}</button></form>
                <form method="POST" action="{{ route('messengers.destroy', $a) }}" class="d-inline" onsubmit="return confirm('{{ __('Remove this account?') }}')">@csrf @method('DELETE')<button class="btn btn-sm btn-outline-danger">{{ __('Remove') }}</button></form>
              </td>
            </tr>
          @empty
            <tr><td colspan="4" class="text-center text-muted py-4">{{ __('No accounts connected yet.') }}</td></tr>
          @endforelse
          </tbody>
        </table>
      </div>
    </div>
  </div></div>
</div>
@endsection
