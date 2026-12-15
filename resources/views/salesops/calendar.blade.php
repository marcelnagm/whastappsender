<p class="text-muted small">{{ __('Connect Google Calendar or Outlook: tasks, bookings and expected closes become events, and your calendar events block booking slots. Bookings can get a Google Meet or Microsoft Teams link.') }}</p>
@foreach ($sync as $p)
  @php($c = $p['connection'] ?? null)
  <div class="card border-0 shadow-sm mb-3"><div class="card-body">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
      <h2 class="h6 fw-bold mb-0"><i class="bi {{ $p['provider'] === 'google' ? 'bi-google' : 'bi-microsoft' }} me-1"></i>{{ $p['provider'] === 'google' ? 'Google Calendar (Meet)' : 'Outlook (Teams)' }}</h2>
      @if (! $p['configured'])
        <span class="badge text-bg-secondary">{{ __('Not configured on the server') }}</span>
      @elseif (! $c)
        <a class="btn btn-primary btn-sm" href="{{ route('salesops.cal.connect', $p['provider']) }}">{{ __('Connect') }}</a>
      @else
        <span class="badge {{ $c['status'] === 'connected' ? 'text-bg-success' : 'text-bg-danger' }}">{{ $c['status'] === 'connected' ? __('Connected') : __('Error') }}</span>
      @endif
    </div>
    @if ($c)
      <div class="small text-muted mt-2">{{ $c['account_email'] }}@if ($c['last_sync_at']) · {{ __('Last sync') }}: {{ \Illuminate\Support\Carbon::parse($c['last_sync_at'])->format('d/m/Y H:i') }}@endif</div>
      @if ($c['last_error'])<div class="small text-danger">{{ $c['last_error'] }}</div>@endif
      <form method="POST" action="{{ route('salesops.act', 'calendar.update') }}" class="row g-2 align-items-center mt-1">@csrf<input type="hidden" name="provider" value="{{ $p['provider'] }}">
        @foreach (['sync_out' => __('Send tasks, bookings and expected closes'), 'sync_in' => __('Block booking slots with my events'), 'video_meetings' => __('Meeting link on bookings')] as $k => $l)
          <div class="col-auto form-check ms-2"><input type="hidden" name="{{ $k }}" value="0"><input type="checkbox" class="form-check-input" name="{{ $k }}" value="1" id="{{ $p['provider'] . $k }}" @checked($c[$k])><label class="form-check-label" for="{{ $p['provider'] . $k }}">{{ $l }}</label></div>
        @endforeach
        <div class="col-auto"><button class="btn btn-sm btn-outline-primary">{{ __('Save') }}</button></div>
      </form>
      <form method="POST" action="{{ route('salesops.act', 'calendar.disconnect') }}" class="mt-2" onsubmit="return confirm('{{ __('Disconnect this calendar?') }}')">@csrf<input type="hidden" name="provider" value="{{ $p['provider'] }}"><button class="btn btn-sm btn-outline-danger">{{ __('Disconnect') }}</button></form>
    @endif
  </div></div>
@endforeach
@if (collect($sync)->contains(fn ($p) => $p['connection'] ?? null))
  <form method="POST" action="{{ route('salesops.act', 'calendar.sync') }}" class="mb-4">@csrf<button class="btn btn-primary">{{ __('Sync now') }}</button></form>
@endif
<div class="card border-0 shadow-sm"><div class="card-body">
  <h2 class="h6 fw-bold">{{ __('Read-only calendar link (iCal)') }}</h2>
  <p class="small text-muted">{{ __('Subscribe from any calendar app. Works without connecting an account.') }}</p>
  <input class="form-control" readonly value="{{ $feed['url'] ?? '' }}" onclick="this.select()">
</div></div>
