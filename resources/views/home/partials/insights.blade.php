@php
    $in = $mc['insights'];
    $money = fn ($v) => number_format((float) $v, 2, '.', ',');
    $num = fn ($v) => number_format((float) $v, 0, '.', ',');
    $hc = ['great' => '#198754', 'good' => '#0d6efd', 'attention' => '#fd7e14', 'critical' => '#dc3545'];
    $health = $in['health'];
    $color = $health['status'] ? $hc[$health['status']] : '#adb5bd';
    $spark = function (array $v, string $stroke) {
        $max = max($v) ?: 1; $min = min($v); $n = count($v); $pts = [];
        foreach ($v as $i => $x) { $pts[] = round($i / max(1, $n - 1) * 100, 1) . ',' . round(28 - ($max == $min ? 0 : ($x - $min) / ($max - $min) * 26) - 1, 1); }
        return '<svg viewBox="0 0 100 28" preserveAspectRatio="none" class="spark"><polyline fill="none" stroke="' . $stroke . '" stroke-width="2" vector-effect="non-scaling-stroke" points="' . implode(' ', $pts) . '"/></svg>';
    };
    $evIcon = ['deal_won' => ['bi-trophy-fill', 'text-success'], 'deal_lost' => ['bi-x-circle-fill', 'text-danger'], 'contact' => ['bi-person-plus-fill', 'text-primary']];
@endphp
<style>
    .mc .ring { --p: 0; --c: #adb5bd; width: 7.5rem; height: 7.5rem; border-radius: 50%; display: grid; place-items: center; background: conic-gradient(var(--c) calc(var(--p) * 1%), #e9ecef 0); flex: 0 0 auto; }
    .mc .ring > div { width: 5.7rem; height: 5.7rem; border-radius: 50%; background: #fff; display: grid; place-items: center; text-align: center; line-height: 1; }
    .mc .ring b { font-size: 2rem; }
    .mc .spark { width: 100%; height: 1.75rem; display: block; }
    .mc .kpi2 { border: 1px solid #e9ecef; border-radius: .75rem; padding: .85rem 1rem; background: #fff; height: 100%; }
    .mc .kpi2 .v { font-size: 1.6rem; font-weight: 700; line-height: 1.1; }
    .mc .meter { height: .6rem; border-radius: .3rem; background: #e9ecef; overflow: hidden; position: relative; }
    .mc .meter > i { display: block; height: 100%; background: #198754; }
    .mc .meter > u { position: absolute; top: -2px; bottom: -2px; width: 2px; background: #212529; }
    .mc .brief a { display: flex; gap: .6rem; align-items: center; padding: .45rem .25rem; color: inherit; text-decoration: none; border-bottom: 1px solid #f1f3f5; }
    .mc .brief a:last-child { border-bottom: 0; }
    .mc .brief a:hover { background: #f8f9fa; }
    .mc .fx { display: flex; align-items: center; gap: .5rem; font-size: .8rem; }
    .mc .fx .m { flex: 1; height: .4rem; border-radius: .2rem; background: #e9ecef; overflow: hidden; }
    .mc .fx .m i { display: block; height: 100%; }
</style>

{{-- greeting + briefing + health --}}
<div class="row g-3 mb-4" id="insights">
    <div class="col-lg-8">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start mb-2">
                    <div>
                        <h2 class="h4 mb-0">{{ __($in['greeting']) }}, {{ \Illuminate\Support\Str::of(auth()->user()->name)->before(' ') }} 👋</h2>
                        <div class="text-muted small">{{ __('Your day in a few lines') }}</div>
                    </div>
                </div>
                <div class="brief">
                    @foreach ($in['briefing'] as $b)
                        <a href="{{ $b['url'] }}"><i class="bi {{ $b['icon'] }} text-{{ $b['level'] }}"></i><span>{{ $b['text'] }}</span><i class="bi bi-chevron-right ms-auto small text-muted"></i></a>
                    @endforeach
                </div>
            </div>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body">
                <div class="d-flex align-items-center gap-3 mb-3">
                    <div class="ring" style="--p: {{ $health['score'] ?? 0 }}; --c: {{ $color }}"><div><div><b>{{ $health['score'] ?? '—' }}</b><div class="small text-muted">/100</div></div></div></div>
                    <div>
                        <div class="fw-bold">{{ __('CRM health') }}</div>
                        <div class="small" style="color: {{ $color }}">{{ $health['status'] ? __(['great' => 'Great shape', 'good' => 'Going well', 'attention' => 'Needs attention', 'critical' => 'Critical'][$health['status']]) : __('Not enough data yet') }}</div>
                    </div>
                </div>
                @foreach (array_slice($health['factors'], 0, 4) as $f)
                    <a href="{{ $f['url'] }}" class="fx text-decoration-none text-body mb-1" title="{{ $f['detail'] }}">
                        <span style="width: 9rem" class="text-truncate">{{ __($f['label']) }}</span>
                        <span class="m"><i style="width: {{ $f['score'] }}%; background: {{ $f['score'] >= 85 ? '#198754' : ($f['score'] >= 65 ? '#0d6efd' : ($f['score'] >= 40 ? '#fd7e14' : '#dc3545')) }}"></i></span>
                        <b>{{ $f['score'] }}</b>
                    </a>
                @endforeach
            </div>
        </div>
    </div>
</div>

{{-- key numbers --}}
@if ($in['kpis'])
<div class="row g-3 mb-4">
    @foreach ($in['kpis'] as $k)
        <div class="col-6 col-lg-3">
            <div class="kpi2">
                <div class="small text-muted">{{ __($k['label']) }} <span class="text-muted">· {{ __('last :n days', ['n' => 14]) }}</span></div>
                <div class="v">{{ $k['format'] === 'money' ? $money($k['now']) : $num($k['now']) }}</div>
                <div class="small {{ $k['trend'] === 'up' || $k['trend'] === 'new' ? 'text-success' : ($k['trend'] === 'down' ? 'text-danger' : 'text-muted') }}">
                    @if ($k['delta_pct'] !== null){{ $k['trend'] === 'up' ? '▲' : ($k['trend'] === 'down' ? '▼' : '■') }} {{ abs($k['delta_pct']) }}% @elseif ($k['trend'] === 'new')▲ {{ __('new') }} @else — @endif
                    <span class="text-muted">{{ __('vs the 14 before') }}</span>
                </div>
                {!! $spark($k['spark'], $k['trend'] === 'down' ? '#dc3545' : '#198754') !!}
            </div>
        </div>
    @endforeach
</div>
@endif

{{-- month pace + deals going cold + funnel --}}
@if ($in['month'] || $in['stale_deals'])
<div class="row g-3 mb-4">
    @if ($in['month'])
    @php $mo = $in['month']; $g = $mo['goal']; $ref = $g ? $g['target'] : max($mo['projected'], $mo['last_month'], 1); @endphp
    <div class="col-lg-4">
        <div class="card border-0 shadow-sm h-100"><div class="card-body">
            <h5 class="fw-bold"><i class="bi bi-bullseye text-primary me-1"></i>{{ __('This month') }}</h5>
            <div class="d-flex justify-content-between align-items-end"><div class="display-6 fw-bold">{{ $money($mo['won_value']) }}</div><div class="small text-muted">{{ __(':n deals won', ['n' => $mo['won_count']]) }}</div></div>
            <div class="meter my-3">
                <i style="width: {{ min(100, round($mo['won_value'] / $ref * 100)) }}%"></i>
                @if ($g)<u style="left: 100%"></u>@else<u style="left: {{ min(99, round($mo['projected'] / $ref * 100)) }}%"></u>@endif
            </div>
            <div class="small">
                @if ($g)
                    <div>{{ __('Goal') }}: <b>{{ $money($g['target']) }}</b> · {{ $g['pct'] }}%</div>
                    <div class="{{ $g['reached'] ? 'text-success' : ($g['on_track'] ? 'text-primary' : 'text-warning') }}">
                        {{ $g['reached'] ? __('Goal reached') : ($g['on_track'] ? __('On track at this pace') : __('Needs :n per day to get there', ['n' => $money($g['needed_per_day'])])) }}
                    </div>
                @endif
                <div class="text-muted">{{ __('At this pace: :n', ['n' => $money($mo['projected'])]) }}
                    @if ($mo['vs_last_month_pct'] !== null) · {{ $mo['vs_last_month_pct'] >= 0 ? '▲' : '▼' }} {{ abs($mo['vs_last_month_pct']) }}% {{ __('vs last month so far') }} @endif</div>
            </div>
        </div></div>
    </div>
    @endif
    @if ($in['funnel'] && $in['funnel']['stages'])
    @php $fmax = max(1, max(array_column($in['funnel']['stages'], 'count'))); @endphp
    <div class="col-lg-4">
        <div class="card border-0 shadow-sm h-100"><div class="card-body">
            <div class="d-flex justify-content-between"><h5 class="fw-bold"><i class="bi bi-funnel text-primary me-1"></i>{{ __('Open pipeline') }}</h5><a href="{{ route('pipeline.index') }}" class="small">{{ __('Open') }}</a></div>
            <div class="text-muted small mb-2">{{ __(':n deals · :v', ['n' => $in['funnel']['open_count'], 'v' => $money($in['funnel']['open_value'])]) }}</div>
            @foreach ($in['funnel']['stages'] as $s)
                <div class="fx mb-1"><span style="width: 7rem" class="text-truncate" title="{{ $s['stage'] }}">{{ $s['stage'] }}</span><span class="m"><i style="width: {{ round($s['count'] / $fmax * 100) }}%; background: #0d6efd"></i></span><b>{{ $s['count'] }}</b></div>
            @endforeach
        </div></div>
    </div>
    @endif
    @if ($in['stale_deals'])
    <div class="col-lg-4">
        <div class="card border-0 shadow-sm h-100"><div class="card-body">
            <h5 class="fw-bold"><i class="bi bi-snow text-info me-1"></i>{{ __('Deals going cold') }}</h5>
            @if ($in['stale_deals']['count'])
                <div class="text-muted small mb-2">{{ __(':n idle for :d days or more · :v at risk', ['n' => $in['stale_deals']['count'], 'd' => $in['stale_deals']['days'], 'v' => $money($in['stale_deals']['value'])]) }}</div>
                @foreach ($in['stale_deals']['list'] as $d)
                    <a href="{{ route('pipeline.index') }}" class="d-flex justify-content-between small text-decoration-none text-body py-1 border-bottom"><span class="text-truncate me-2">{{ $d['title'] }}@if ($d['contact']) <span class="text-muted">· {{ $d['contact'] }}</span>@endif</span><span class="text-nowrap"><b>{{ $money($d['value']) }}</b> <span class="text-muted">{{ $d['idle_days'] }}d</span></span></a>
                @endforeach
            @else
                <div class="text-success"><i class="bi bi-check-circle"></i> {{ __('No deal is stalled') }}</div>
            @endif
        </div></div>
    </div>
    @endif
</div>
@endif

{{-- agenda + what just happened --}}
@if ($in['agenda'] || $in['recent'])
<div class="row g-3 mb-4">
    @if ($in['agenda'])
    <div class="col-lg-6">
        <div class="card border-0 shadow-sm h-100"><div class="card-body">
            <h5 class="fw-bold"><i class="bi bi-calendar-day text-primary me-1"></i>{{ __('Agenda for today') }}</h5>
            @if ($in['agenda']['overdue'])<div class="small text-danger mb-1"><i class="bi bi-exclamation-circle"></i> {{ __('Overdue tasks: :count', ['count' => $in['agenda']['overdue']]) }}</div>@endif
            @forelse ($in['agenda']['items'] as $i)
                <div class="d-flex gap-2 small py-1 border-bottom"><span class="text-muted" style="width: 3rem">{{ $i['time'] }}</span><i class="bi {{ $i['type'] === 'booking' ? 'bi-calendar-check text-success' : 'bi-check2-square text-primary' }}"></i><span class="{{ $i['late'] ? 'text-danger' : '' }}">{{ $i['title'] }}</span></div>
            @empty
                <div class="text-muted small">{{ __('Nothing scheduled for today') }}</div>
            @endforelse
        </div></div>
    </div>
    @endif
    @if ($in['recent'])
    <div class="col-lg-6">
        <div class="card border-0 shadow-sm h-100"><div class="card-body">
            <h5 class="fw-bold"><i class="bi bi-activity text-primary me-1"></i>{{ __('What just happened') }}</h5>
            @foreach ($in['recent'] as $e)
                @php [$ic, $cl] = $evIcon[$e['type']] ?? ['bi-dot', 'text-muted']; @endphp
                <div class="d-flex gap-2 small py-1 border-bottom align-items-center"><i class="bi {{ $ic }} {{ $cl }}"></i>
                    <span class="text-truncate">{{ ['deal_won' => __('Deal won'), 'deal_lost' => __('Deal lost'), 'contact' => __('New contact')][$e['type']] ?? __('Activity') }}: <b>{{ $e['title'] }}</b>@if ($e['value']) ({{ $money($e['value']) }})@endif</span>
                    <span class="text-muted ms-auto text-nowrap">{{ $e['ago'] }}</span></div>
            @endforeach
        </div></div>
    </div>
    @endif
</div>
@endif
