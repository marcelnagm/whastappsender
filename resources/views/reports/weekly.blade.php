@extends('layouts.app-master')
@section('template_title', __('Weekly meeting'))
@section('content')
<div class="container py-4 weekly-meeting">
  <style>@media print { .navbar, .no-print, footer { display: none !important; } body { background: #fff !important; } }
    .wm-num { font-size: 2.2rem; font-weight: 700; line-height: 1.1 } .wm-card { break-inside: avoid }</style>
  <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <div>
      <h1 class="h3 mb-0 fw-bold"><i class="bi bi-people text-primary me-2"></i>{{ __('Weekly meeting') }}</h1>
      <div class="text-muted small">{{ $r['window']['from'] }} → {{ $r['window']['to'] }} · {{ __('Previous period') }}: {{ $r['previous_window']['from'] }} → {{ $r['previous_window']['to'] }}</div>
    </div>
    <div class="d-flex gap-2 no-print">
      <div class="btn-group">@foreach ([7, 14, 28] as $d)<a href="{{ route('weekly-review.index', ['days' => $d]) }}" class="btn btn-sm {{ $r['days'] === $d ? 'btn-primary' : 'btn-outline-primary' }}">{{ __(':n days', ['n' => $d]) }}</a>@endforeach</div>
      <button class="btn btn-sm btn-outline-secondary" onclick="window.print()"><i class="bi bi-printer"></i> {{ __('Print') }}</button>
    </div>
  </div>

  @if ($r['points'])
    <div class="card shadow-sm mb-3 wm-card"><div class="card-body">
      <h2 class="h6 text-uppercase text-muted fw-bold">{{ __('Talking points') }}</h2>
      <ul class="mb-0 fs-6">@foreach ($r['points'] as $p)<li>{{ $p }}</li>@endforeach</ul>
    </div></div>
  @endif

  <div class="row g-3 mb-3">
    @foreach ($r['metrics'] as $m)
      <div class="col-6 col-md-4 col-lg-3 wm-card"><div class="card shadow-sm h-100"><div class="card-body">
        <div class="text-muted small">{{ $m['label'] }}</div>
        <div class="wm-num">{{ $m['current'] === null ? '—' : number_format($m['current'], $m['kind'] === 'money' ? 2 : ($m['kind'] === 'minutes' ? 1 : 0)) }}</div>
        <div class="small {{ $m['good'] === null ? 'text-muted' : ($m['good'] ? 'text-success' : 'text-danger') }}">
          @if ($m['change_pct'] === null) — @else <i class="bi bi-caret-{{ $m['trend'] === 'down' ? 'down' : 'up' }}-fill"></i> {{ $m['change_pct'] > 0 ? '+' : '' }}{{ $m['change_pct'] }}% @endif
          <span class="text-muted">· {{ $m['previous'] === null ? '—' : number_format($m['previous'], $m['kind'] === 'money' ? 2 : ($m['kind'] === 'minutes' ? 1 : 0)) }}</span>
        </div>
      </div></div></div>
    @endforeach
  </div>

  @php($h = $r['highlights'])
  <div class="card shadow-sm wm-card"><div class="card-body">
    <h2 class="h6 text-uppercase text-muted fw-bold">{{ __('Highlights') }}</h2>
    <dl class="row mb-0">
      @if ($h['top_seller'])<dt class="col-sm-4">{{ __('Top seller') }}</dt><dd class="col-sm-8">{{ $h['top_seller']['name'] }} · {{ number_format($h['top_seller']['value_won'], 2) }}</dd>@endif
      @if ($h['top_product'])<dt class="col-sm-4">{{ __('Best-selling product') }}</dt><dd class="col-sm-8">{{ $h['top_product']['name'] }} · {{ number_format($h['top_product']['revenue'], 2) }}</dd>@endif
      @if ($h['biggest_deal'])<dt class="col-sm-4">{{ __('Biggest deal won') }}</dt><dd class="col-sm-8">{{ $h['biggest_deal']['title'] }} · {{ number_format($h['biggest_deal']['value'], 2) }}</dd>@endif
      @if ($h['top_loss_reason'])<dt class="col-sm-4">{{ __('Main loss reason') }}</dt><dd class="col-sm-8">{{ $h['top_loss_reason']['reason'] }} ({{ $h['top_loss_reason']['deals'] }})</dd>@endif
      @if ($h['rising_topics'])<dt class="col-sm-4">{{ __('Topics on the rise') }}</dt><dd class="col-sm-8">{{ implode(', ', $h['rising_topics']) }}</dd>@endif
    </dl>
    @if (! $h['top_seller'] && ! $h['top_product'] && ! $h['biggest_deal'] && ! $h['top_loss_reason'] && ! $h['rising_topics'])<p class="text-muted mb-0">{{ __('Nothing to report in this period.') }}</p>@endif
  </div></div>
</div>
@endsection
