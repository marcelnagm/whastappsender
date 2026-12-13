@if (session('status'))<div class="alert alert-success py-2">{{ session('status') }}</div>@endif
@if (session('error'))<div class="alert alert-danger py-2">{{ session('error') }}</div>@endif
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
    $lay = app(\App\Services\Dashboard\DashboardLayout::class)->get((int) (\App\Services\Team\TeamContext::actor()?->id ?? auth()->id()));
    $hid = fn ($b) => in_array($b, $lay['hidden'], true);
    $ord = array_flip($lay['sections']);
@endphp
<div class="d-flex flex-column">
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
<div class="row g-3 mb-4" id="insights" style="order: {{ $ord['top'] }}">
    @unless ($hid('briefing'))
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
    @endunless
    @unless ($hid('health'))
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
    @endunless
</div>

{{-- key numbers --}}
@if ($in['kpis'] && ! $hid('kpis'))
<div class="row g-3 mb-4" style="order: {{ $ord['kpis'] }}">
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
@if ($in['month'] || $in['stale_deals'] || $in['my_goal'] || ($in['cold_leads'] && $in['cold_leads']['count']))
<div class="row g-3 mb-4" style="order: {{ $ord['cards'] }}">
    @if ($in['month'] && ! $hid('month'))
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
    @if ($in['funnel'] && $in['funnel']['stages'] && ! $hid('funnel'))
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
    @if ($in['cold_leads'] && $in['cold_leads']['count'] && ! $hid('cold_leads'))
    <div class="col-lg-4">
        <div class="card border-0 shadow-sm h-100"><div class="card-body">
            <h5 class="fw-bold"><i class="bi bi-hourglass-split text-warning me-1"></i>{{ __('Leads waiting for an answer') }}</h5>
            <div class="text-muted small mb-2">{{ __(':n waiting · the longest for :h h', ['n' => $in['cold_leads']['count'], 'h' => $in['cold_leads']['longest_wait_hours']]) }}</div>
            @foreach (array_slice($in['cold_leads']['leads'], 0, 5) as $l)
                <div class="d-flex justify-content-between small py-1 border-bottom"><a href="{{ route('chat.index', ['chat' => $l['chat_id']]) }}" class="text-truncate">{{ $l['name'] }}</a><span class="text-muted">{{ $l['hours_waiting'] }} h</span></div>
            @endforeach
            @if (app(\App\Services\Team\TeamContext::class)->can('automations'))
                <form method="post" action="{{ route('cold-leads.draft') }}" class="mt-2">@csrf<button class="btn btn-sm btn-outline-primary"><i class="bi bi-stars"></i> {{ __('Draft replies with AI') }}</button></form>
                <div class="text-muted small mt-1">{{ __('Nothing is sent until you approve each draft.') }}</div>
            @endif
        </div></div>
    </div>
    @endif
    @if ($in['my_goal'] && ! $hid('my_goal'))
    <div class="col-lg-4">
        <div class="card border-0 shadow-sm h-100"><div class="card-body">
            <h5 class="fw-bold"><i class="bi bi-person-check text-success me-1"></i>{{ __('My month') }}</h5>
            @foreach ($in['my_goal']['goals'] as $g)
                <div class="small d-flex justify-content-between"><span>{{ $g['metric'] === 'won_value' ? __('Won value') : __('Deals won') }}</span><b>{{ $money($g['value']) }} / {{ $money($g['target']) }}</b></div>
                <div class="progress mb-2" style="height: 6px"><div class="progress-bar {{ $g['reached'] ? 'bg-success' : '' }}" style="width: {{ $g['pct'] ?? 0 }}%"></div></div>
            @endforeach
            @if ($in['my_goal']['rank'])
                <div class="small">{{ __('You are #:p of :n this month', ['p' => $in['my_goal']['rank']['position'], 'n' => $in['my_goal']['rank']['of']]) }} · {{ $money($in['my_goal']['rank']['won_value']) }}</div>
            @endif
            @foreach ($in['my_goal']['leaderboard'] as $i => $l)
                <div class="d-flex justify-content-between small text-muted"><span>{{ $i + 1 }}. {{ $l['name'] }}</span><span>{{ $money($l['won_value']) }}</span></div>
            @endforeach
        </div></div>
    </div>
    @endif
    @if ($in['stale_deals'] && ! $hid('stale_deals'))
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
<div class="row g-3 mb-4" style="order: {{ $ord['activity'] }}">
    @if ($in['agenda'] && ! $hid('agenda'))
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
    @if ($in['recent'] && ! $hid('recent'))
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

{{-- customise the dashboard, daily summary and alerts --}}
<div style="order: 9" class="mb-4 text-end">
  <details class="d-inline-block text-start" style="max-width: 100%">
    <summary class="btn btn-sm btn-outline-secondary"><i class="bi bi-sliders"></i> {{ __('Customize dashboard') }}</summary>
    <form method="post" action="{{ route('dashboard.layout') }}" class="card card-body shadow-sm mt-2 small" style="min-width: 22rem">
      @csrf
      <div class="fw-bold mb-1">{{ __('Order of the sections') }}</div>
      @foreach ($lay['sections'] as $i => $sec)
        <div class="d-flex align-items-center gap-2 mb-1"><select name="sections[]" class="form-select form-select-sm w-auto">@foreach (array_keys($lay['available']) as $opt)<option value="{{ $opt }}" @selected($opt === $sec)>{{ __(['top' => 'Briefing and health', 'kpis' => 'Key numbers', 'cards' => 'Month, funnel and cards', 'activity' => 'Agenda and recent'][$opt]) }}</option>@endforeach</select></div>
      @endforeach
      <div class="fw-bold mt-2 mb-1">{{ __('Show') }}</div>
      @foreach (\App\Services\Dashboard\DashboardLayout::blocks() as $b)
        <div class="form-check"><input class="form-check-input" type="checkbox" name="visible[]" value="{{ $b }}" id="blk-{{ $b }}" @checked(! $hid($b))><label class="form-check-label" for="blk-{{ $b }}">{{ __(['briefing' => 'Briefing', 'health' => 'CRM health', 'kpis' => 'Key numbers', 'month' => 'This month', 'funnel' => 'Open funnel', 'cold_leads' => 'Leads waiting for an answer', 'stale_deals' => 'Deals going cold', 'my_goal' => 'My month', 'agenda' => 'Agenda', 'recent' => 'Recent events'][$b]) }}</label></div>
      @endforeach
      <div class="mt-2 d-flex gap-2"><button class="btn btn-sm btn-primary">{{ __('Save') }}</button><button name="reset" value="1" class="btn btn-sm btn-outline-secondary">{{ __('Reset') }}</button></div>
    </form>
  </details>
  @if (app(\App\Services\Team\TeamContext::class)->can('automations'))
  @php($ns = \App\Models\OwnerNotificationSetting::for((int) (\App\Services\Team\TeamContext::actor()?->id ?? auth()->id())))
  <details class="d-inline-block text-start" style="max-width: 100%">
    <summary class="btn btn-sm btn-outline-secondary"><i class="bi bi-bell"></i> {{ __('Daily summary and alerts') }}</summary>
    <form method="post" action="{{ route('summary-settings.update') }}" class="card card-body shadow-sm mt-2 small" style="min-width: 22rem">
      @csrf
      <div class="form-check"><input class="form-check-input" type="checkbox" name="daily_enabled" value="1" id="ds-on" @checked($ns->daily_enabled)><label class="form-check-label" for="ds-on">{{ __('Send me a summary every morning') }}</label></div>
      <div class="d-flex gap-2 align-items-center my-1"><label for="ds-h">{{ __('From (hour)') }}</label><input type="number" min="0" max="23" name="daily_hour" id="ds-h" value="{{ $ns->daily_hour }}" class="form-control form-control-sm w-auto"></div>
      <div class="form-check"><input class="form-check-input" type="checkbox" name="daily_email" value="1" id="ds-e" @checked($ns->daily_email)><label class="form-check-label" for="ds-e">E-mail</label></div>
      <div class="form-check"><input class="form-check-input" type="checkbox" name="daily_whatsapp" value="1" id="ds-w" @checked($ns->daily_whatsapp)><label class="form-check-label" for="ds-w">WhatsApp</label></div>
      <input type="text" name="whatsapp_to" value="{{ $ns->whatsapp_to }}" class="form-control form-control-sm my-1" placeholder="{{ __('Your WhatsApp number, with country code') }}">
      <hr class="my-2">
      <div class="form-check"><input class="form-check-input" type="checkbox" name="alerts_enabled" value="1" id="al-on" @checked($ns->alerts_enabled)><label class="form-check-label" for="al-on">{{ __('Warn me when something slips') }}</label></div>
      <div class="form-check"><input class="form-check-input" type="checkbox" name="alerts_email" value="1" id="al-e" @checked($ns->alerts_email)><label class="form-check-label" for="al-e">{{ __('Also by e-mail') }}</label></div>
      <div class="d-flex gap-2 align-items-center my-1"><label for="al-c">{{ __('Leads waiting more than') }}</label><input type="number" min="1" max="500" name="alert_cold_over" id="al-c" value="{{ $ns->alert_cold_over }}" class="form-control form-control-sm w-auto"></div>
      @if ($ns->daily_last_error)<div class="text-danger">{{ $ns->daily_last_error }}</div>@endif
      <button class="btn btn-sm btn-primary mt-2">{{ __('Save') }}</button>
    </form>
  </details>
  @endif
</div>
</div>
