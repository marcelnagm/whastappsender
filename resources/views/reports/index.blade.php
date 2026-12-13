@extends('layouts.app-master')

@section('template_title', __('Reports'))

@section('content')
<div class="container-fluid py-4">
  <div class="row justify-content-center"><div class="col-xl-11">
    <div class="d-flex align-items-center justify-content-between mb-3 flex-wrap gap-2">
      <h1 class="h3 mb-0 fw-bold"><i class="bi bi-clipboard-data text-primary me-2"></i>{{ __('Reports') }}</h1>
      <div class="d-flex gap-2 flex-wrap">
        <div class="btn-group" role="group" aria-label="{{ __('Period') }}">
          @foreach ([7, 30, 90, 180, 365] as $d)
            <a href="{{ route('reports.index', ['days' => $d, 'compare' => $compare ?: null]) }}" class="btn btn-sm {{ $days === $d ? 'btn-primary' : 'btn-outline-primary' }}">{{ __(':n days', ['n' => $d]) }}</a>
          @endforeach
        </div>
        <select class="form-select form-select-sm w-auto" id="rep-compare" aria-label="{{ __('Compare with') }}">
          <option value="">{{ __('No comparison') }}</option>
          <option value="previous" @selected($compare === 'previous')>{{ __('Previous period') }}</option>
          <option value="year" @selected($compare === 'year')>{{ __('Same period last year') }}</option>
        </select>
        <button type="button" class="btn btn-sm btn-outline-secondary" id="rep-open-all"><i class="bi bi-eye"></i> {{ __('Reveal all') }}</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" id="rep-close-all"><i class="bi bi-eye-slash"></i> {{ __('Hide all') }}</button>
      </div>
    </div>
    <p class="text-muted small">{{ __('Figures stay hidden until you open a card, so the screen is safe to show. Nothing is loaded before that.') }}</p>

    @foreach ($sections as $skey => $stitle)
      @continue(! collect($cards)->contains(fn ($c) => $c[0] === $skey))
      <h2 class="h6 text-uppercase text-muted fw-bold mt-4 mb-2">{{ __($stitle) }}</h2>
      <div class="row g-3">
        @foreach ($cards as $key => [$section, $title, $icon])
          @continue($section !== $skey)
          <div class="col-lg-6">
            <div class="card shadow-sm h-100 rep-card" data-key="{{ $key }}">
              <button type="button" class="card-header bg-transparent border-0 d-flex align-items-center justify-content-between w-100 text-start rep-toggle" aria-expanded="false">
                <span class="fw-semibold"><i class="bi {{ $icon }} text-primary me-2"></i>{{ __($title) }}</span>
                <span class="d-flex align-items-center gap-2">
                  <span class="rep-headline fw-bold" style="filter: blur(5px); user-select: none">••••</span>
                  <i class="bi bi-chevron-down rep-chevron"></i>
                </span>
              </button>
              <div class="card-body pt-0 d-none rep-body">
                <div class="rep-state text-muted small">{{ __('Loading…') }}</div>
                <div class="rep-chart-wrap d-none" style="position: relative; height: 240px"><canvas></canvas></div>
                <div class="rep-note small text-muted mt-2 d-none"></div>
                <div class="small mt-2">
                  <i class="bi bi-download"></i> {{ __('Export') }}:
                  <a href="{{ route('reports.export', ['key' => $key, 'format' => 'csv', 'days' => $days, 'compare' => $compare ?: null]) }}">CSV</a> ·
                  <a href="{{ route('reports.export', ['key' => $key, 'format' => 'pdf', 'days' => $days, 'compare' => $compare ?: null]) }}">PDF</a>
                </div>
                <div class="table-responsive mt-2 d-none"><table class="table table-sm table-striped mb-0 small"><thead></thead><tbody></tbody></table></div>
              </div>
            </div>
          </div>
        @endforeach
      </div>
    @endforeach
  </div></div>

    <h2 class="h6 text-uppercase text-muted fw-bold mt-5 mb-2"><i class="bi bi-envelope-paper me-1"></i>{{ __('Scheduled reports') }}</h2>
    <div class="card shadow-sm"><div class="card-body">
      @if (session('status'))<div class="alert alert-success py-2">{{ session('status') }}</div>@endif
      @if ($errors->any())<div class="alert alert-danger py-2">{{ $errors->first() }}</div>@endif
      @forelse ($schedules as $sc)
        <div class="d-flex justify-content-between align-items-center border-bottom py-2 small">
          <span><strong>{{ __($cards[$sc->report][1] ?? $sc->report) }}</strong> · {{ __(['daily' => 'Daily', 'weekly' => 'Weekly (Mondays)', 'monthly' => 'Monthly (1st)'][$sc->frequency]) }} · {{ strtoupper($sc->format) }} · {{ implode(', ', $sc->recipients) }}
            · {{ __('Last sent') }}: {{ $sc->last_sent_at ? $sc->last_sent_at->format('Y-m-d H:i') : __('Never') }}@if ($sc->last_error) <span class="text-danger">· {{ $sc->last_error }}</span>@endif</span>
          <form method="post" action="{{ route('reports.schedules.destroy', $sc->id) }}">@csrf @method('DELETE')<button class="btn btn-sm btn-outline-danger">{{ __('Remove') }}</button></form>
        </div>
      @empty
        <p class="text-muted small mb-2">{{ __('No scheduled reports yet.') }}</p>
      @endforelse
      @if (app(\App\Services\Team\TeamContext::class)->can('automations'))
      <form method="post" action="{{ route('reports.schedules.store') }}" class="row g-2 mt-2">
        @csrf
        <div class="col-md-3"><select name="report" class="form-select form-select-sm" aria-label="{{ __('Report') }}">@foreach ($cards as $k => $c)<option value="{{ $k }}">{{ __($c[1]) }}</option>@endforeach</select></div>
        <div class="col-md-2"><select name="frequency" class="form-select form-select-sm"><option value="daily">{{ __('Daily') }}</option><option value="weekly" selected>{{ __('Weekly (Mondays)') }}</option><option value="monthly">{{ __('Monthly (1st)') }}</option></select></div>
        <div class="col-md-1"><select name="format" class="form-select form-select-sm"><option value="pdf">PDF</option><option value="csv">CSV</option></select></div>
        <div class="col-md-1"><input type="number" name="days" value="30" min="7" max="365" class="form-control form-control-sm" aria-label="{{ __('Period') }}"></div>
        <div class="col-md-3"><input type="text" name="recipients" class="form-control form-control-sm" placeholder="{{ __('E-mails separated by comma') }}" required></div>
        <div class="col-md-2"><button class="btn btn-sm btn-primary w-100">{{ __('Schedule') }}</button></div>
      </form>
      @endif
    </div></div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
(function () {
  const days = {{ $days }};
  const compare = @js($compare);
  const comparable = @js(\App\Services\Analytics\ReportCatalog::COMPARABLE);
  const url = @js(route('reports.data', ['key' => '__K__']));
  const T = @js(['vs' => __('vs :value', ['value' => ':v']), 'empty' => __('No data in this period.'), 'error' => __('Could not load this report.'), 'loading' => __('Loading…')]);
  const palette = ['#0d6efd', '#198754', '#fd7e14', '#6f42c1', '#dc3545', '#20c997'];
  const human = k => String(k).replace(/_/g, ' ').replace(/^./, c => c.toUpperCase());

  function draw(card, chart) {
    const wrap = card.querySelector('.rep-chart-wrap');
    if (!chart || !window.Chart || !chart.datasets.some(d => d.data.some(v => v))) { wrap.classList.add('d-none'); return; }
    wrap.classList.remove('d-none');
    const round = chart.type === 'doughnut';
    const sets = chart.datasets.map((d, i) => Object.assign({}, d, round
      ? { backgroundColor: palette }
      : { backgroundColor: palette[i % palette.length], borderColor: palette[i % palette.length], tension: .25 }));
    card._chart = new Chart(wrap.querySelector('canvas'), { type: chart.type, data: { labels: chart.labels, datasets: sets },
      options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: round || sets.length > 1 } },
        indexAxis: chart.type === 'bar' && chart.labels.length > 8 ? 'y' : 'x' } });
  }

  function fill(card, d) {
    const head = card.querySelector('.rep-headline');
    head.textContent = d.headline; head.style.filter = 'none'; head.style.userSelect = 'auto';
    const state = card.querySelector('.rep-state');
    const hasData = (d.rows && d.rows.length) || d.chart;
    state.classList.toggle('d-none', !!hasData); state.textContent = T.empty;
    if (card._chart) { card._chart.destroy(); card._chart = null; }
    draw(card, d.chart);
    const note = card.querySelector('.rep-note');
    let text = d.note || '';
    if (d.compare) { const c = d.compare.change_pct; text = (text ? text + ' · ' : '') + T.vs.replace(':v', d.compare.previous + (c === null ? '' : ' (' + (c > 0 ? '+' : '') + c + '%)')) + ' · ' + d.compare.window.from + ' → ' + d.compare.window.to; }
    note.classList.toggle('d-none', !text); note.textContent = text;
    const tw = card.querySelector('.table-responsive');
    const thead = tw.querySelector('thead'), tbody = tw.querySelector('tbody');
    thead.innerHTML = ''; tbody.innerHTML = '';
    if (d.rows && d.rows.length) {
      const tr = document.createElement('tr');
      d.columns.forEach(c => { const th = document.createElement('th'); th.textContent = human(c); tr.appendChild(th); });
      thead.appendChild(tr);
      d.rows.forEach(r => { const row = document.createElement('tr'); r.forEach(v => { const td = document.createElement('td'); td.textContent = v === null ? '—' : v; row.appendChild(td); }); tbody.appendChild(row); });
    }
    tw.classList.toggle('d-none', !(d.rows && d.rows.length));
  }

  function setOpen(card, open) {
    const body = card.querySelector('.rep-body'), btn = card.querySelector('.rep-toggle');
    body.classList.toggle('d-none', !open);
    btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    card.querySelector('.rep-chevron').className = 'bi rep-chevron ' + (open ? 'bi-chevron-up' : 'bi-chevron-down');
    if (!open || card._loaded) return;
    card._loaded = true;
    fetch(url.replace('__K__', card.dataset.key) + '?days=' + days + (compare && comparable.includes(card.dataset.key) ? '&compare=' + compare : ''), { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
      .then(r => { if (!r.ok) throw new Error(r.status); return r.json(); })
      .then(d => fill(card, d))
      .catch(() => { card._loaded = false; card.querySelector('.rep-state').textContent = T.error; });
  }

  document.getElementById('rep-compare').addEventListener('change', e => { const u = new URL(location.href); e.target.value ? u.searchParams.set('compare', e.target.value) : u.searchParams.delete('compare'); location.href = u.toString(); });
  const cards = Array.from(document.querySelectorAll('.rep-card'));
  cards.forEach(c => c.querySelector('.rep-toggle').addEventListener('click', () => setOpen(c, c.querySelector('.rep-body').classList.contains('d-none'))));
  document.getElementById('rep-open-all').addEventListener('click', () => cards.forEach(c => setOpen(c, true)));
  document.getElementById('rep-close-all').addEventListener('click', () => cards.forEach(c => setOpen(c, false)));
})();
</script>
@endsection
