@extends('layouts.app-master')

@section('template_title', __('Sales operations'))

@php
  $f = fn ($op) => route('salesops.act', $op);
  $money = fn ($v) => number_format((float) $v, 2);
@endphp

@section('content')
<div class="container py-4">
  <h1 class="h3 fw-bold mb-3"><i class="bi bi-briefcase me-2"></i>{{ __('Sales operations') }}</h1>
  <ul class="nav nav-pills mb-3 flex-wrap gap-1">
    @foreach ($tabs as $k => $t)
      <li class="nav-item"><a class="nav-link {{ $tab === $k ? 'active' : '' }}" href="{{ route('salesops.index', $k) }}"><i class="bi {{ $t[2] }} me-1"></i>{{ __($t[1]) }}</a></li>
    @endforeach
  </ul>
  @if (session('success'))<div class="alert alert-success border-0">{{ session('success') }}</div>@endif
  @if ($errors->any())<div class="alert alert-danger border-0">{{ $errors->first() }}</div>@endif

  {{-- ============================== TICKETS ============================== --}}
  @if ($tab === 'tickets')
    <p class="text-muted small">{{ __('Customer problems with a deadline by priority. The attendant who opens a ticket follows it until it is solved.') }}</p>
    <div class="row g-2 mb-3">
      @foreach (['open' => __('Open'), 'overdue' => __('Overdue'), 'solved' => __('Solved')] as $k => $l)
        <div class="col-4 col-md-2"><div class="card border-0 shadow-sm"><div class="card-body py-2"><div class="small text-muted">{{ $l }}</div><div class="h5 mb-0">{{ $stats[$k] ?? 0 }}</div></div></div></div>
      @endforeach
    </div>
    <div class="card border-0 shadow-sm mb-3"><div class="card-body">
      <form method="POST" action="{{ $f('ticket.create') }}" class="row g-2">@csrf
        <div class="col-md-5"><input name="subject" class="form-control" placeholder="{{ __('Subject') }}" required maxlength="200"></div>
        <div class="col-md-2"><select name="priority" class="form-select">@foreach (['low' => __('Low'), 'normal' => __('Normal'), 'high' => __('High'), 'urgent' => __('Urgent')] as $v => $l)<option value="{{ $v }}" @selected($v === 'normal')>{{ $l }}</option>@endforeach</select></div>
        <div class="col-md-3"><select name="assigned_to" class="form-select"><option value="">{{ __('Unassigned') }}</option>@foreach ($team as $u)<option value="{{ $u->id }}">{{ $u->name }}</option>@endforeach</select></div>
        <div class="col-md-2"><button class="btn btn-primary w-100">{{ __('Open ticket') }}</button></div>
        <div class="col-12"><textarea name="description" class="form-control" rows="2" placeholder="{{ __('Description') }}" maxlength="10000"></textarea></div>
      </form>
    </div></div>
    <div class="card border-0 shadow-sm"><div class="table-responsive"><table class="table align-middle mb-0">
      <thead><tr><th>#</th><th>{{ __('Subject') }}</th><th>{{ __('Priority') }}</th><th>{{ __('Status') }}</th><th>{{ __('Due') }}</th><th></th></tr></thead>
      <tbody>
      @forelse ($tickets as $t)
        <tr>
          <td>{{ $t['id'] }}</td><td>{{ $t['subject'] }}</td><td>{{ __(ucfirst($t['priority'])) }}</td>
          <td>
            <form method="POST" action="{{ $f('ticket.update') }}" class="d-flex gap-1">@csrf<input type="hidden" name="ticket" value="{{ $t['id'] }}">
              <select name="status" class="form-select form-select-sm">@foreach (['open' => __('Open'), 'pending' => __('Pending'), 'solved' => __('Solved'), 'closed' => __('Closed')] as $v => $l)<option value="{{ $v }}" @selected($t['status'] === $v)>{{ $l }}</option>@endforeach</select>
              <button class="btn btn-sm btn-outline-primary">{{ __('Save') }}</button>
            </form>
            @if (in_array($t['status'], ['solved', 'closed'], true))
              <form method="POST" action="{{ $f('ticket.article') }}" class="mt-1">@csrf<input type="hidden" name="ticket" value="{{ $t['id'] }}"><button class="btn btn-sm btn-link p-0">{{ __('Draft help article') }}</button></form>
            @endif
          </td>
          <td class="small text-muted">{{ $t['due_at'] ? \Illuminate\Support\Carbon::parse($t['due_at'])->format('d/m H:i') : '' }}</td>
          <td>
            <form method="POST" action="{{ $f('ticket.comment') }}" class="d-flex gap-1">@csrf<input type="hidden" name="ticket" value="{{ $t['id'] }}">
              <input name="body" class="form-control form-control-sm" placeholder="{{ __('Comment') }}" required maxlength="5000"><button class="btn btn-sm btn-outline-secondary"><i class="bi bi-chat-dots"></i></button>
            </form>
          </td>
        </tr>
      @empty
        <tr><td colspan="6" class="text-center text-muted py-4">{{ __('No tickets yet.') }}</td></tr>
      @endforelse
      </tbody></table></div></div>

  {{-- ============================== ORDERS ============================== --}}
  @elseif ($tab === 'orders')
    <p class="text-muted small">{{ __('Customers choose products on your public catalog page. Each order becomes a contact, a deal with items and a proposal.') }}</p>
    @if ($catalog)
      <div class="card border-0 shadow-sm mb-3"><div class="card-body">
        <h2 class="h6 fw-bold">{{ __('Online catalog') }}</h2>
        <form method="POST" action="{{ $f('catalog.update') }}" class="row g-2">@csrf
          <div class="col-md-4"><input name="title" class="form-control" value="{{ $catalog['title'] }}" required maxlength="120"></div>
          <div class="col-md-4"><input name="min_order" type="number" step="0.01" min="0" class="form-control" value="{{ $catalog['min_order'] }}" placeholder="{{ __('Minimum order') }}"></div>
          <div class="col-md-4"><button class="btn btn-primary w-100">{{ __('Save') }}</button></div>
          <div class="col-12"><textarea name="intro" class="form-control" rows="2" maxlength="2000" placeholder="{{ __('Welcome text (optional)') }}">{{ $catalog['intro'] ?? '' }}</textarea></div>
          <div class="col-auto form-check ms-2"><input type="hidden" name="enabled" value="0"><input type="checkbox" class="form-check-input" name="enabled" value="1" id="cen" @checked($catalog['enabled'])><label class="form-check-label" for="cen">{{ __('Catalog is public') }}</label></div>
          <div class="col-auto form-check"><input type="hidden" name="ask_address" value="0"><input type="checkbox" class="form-check-input" name="ask_address" value="1" id="cad" @checked($catalog['ask_address'])><label class="form-check-label" for="cad">{{ __('Ask for the delivery address') }}</label></div>
        </form>
        @if ($catalog['enabled'])<input class="form-control mt-2" readonly value="{{ $catalog['url'] }}" onclick="this.select()">@endif
      </div></div>
    @endif
    <div class="card border-0 shadow-sm"><div class="table-responsive"><table class="table align-middle mb-0">
      <thead><tr><th>#</th><th>{{ __('Customer') }}</th><th>{{ __('Total') }}</th><th>{{ __('Status') }}</th><th>{{ __('Deal') }}</th></tr></thead><tbody>
      @forelse ($orders as $o)
        <tr><td>{{ $o['number'] }}</td><td>{{ $o['customer_name'] }}<div class="small text-muted">{{ $o['customer_phone'] }} {{ $o['address'] }}</div></td><td>{{ $money($o['total']) }}</td>
          <td><form method="POST" action="{{ $f('order.update') }}" class="d-flex gap-1">@csrf<input type="hidden" name="order" value="{{ $o['id'] }}">
            <select name="status" class="form-select form-select-sm">@foreach (['new' => __('New'), 'paid' => __('Paid'), 'fulfilled' => __('Fulfilled'), 'cancelled' => __('Cancelled')] as $v => $l)<option value="{{ $v }}" @selected($o['status'] === $v)>{{ $l }}</option>@endforeach</select><button class="btn btn-sm btn-outline-primary">{{ __('Save') }}</button></form></td>
          <td>#{{ $o['deal_id'] }}</td></tr>
      @empty<tr><td colspan="5" class="text-center text-muted py-4">{{ __('No orders yet.') }}</td></tr>@endforelse
    </tbody></table></div></div>

  {{-- ============================== LANDING PAGES ============================== --}}
  @elseif ($tab === 'landing')
    <p class="text-muted small">{{ __('Hosted pages with a headline, text and one of your forms. Share the link with ?utm_source=...&utm_campaign=... to see which source brings the leads.') }}</p>
    <div class="card border-0 shadow-sm mb-3"><div class="card-body">
      <form method="POST" action="{{ $f('landing.create') }}" class="row g-2">@csrf
        <div class="col-md-3"><input name="name" class="form-control" placeholder="{{ __('Page name') }}" required maxlength="120"></div>
        <div class="col-md-3"><input name="slug" class="form-control" placeholder="{{ __('Address (optional)') }}" maxlength="60" pattern="[a-z0-9]+(-[a-z0-9]+)*"></div>
        <div class="col-md-3"><select name="contact_form_id" class="form-select" required><option value="">{{ __('Form') }}</option>@foreach ($forms as $fm)<option value="{{ $fm->id }}">{{ $fm->name }}</option>@endforeach</select></div>
        <div class="col-md-3"><input name="accent_color" class="form-control" placeholder="#0d6efd" maxlength="9"></div>
        <div class="col-md-6"><input name="headline" class="form-control" placeholder="{{ __('Headline') }}" required maxlength="160"></div>
        <div class="col-md-6"><input name="subheadline" class="form-control" placeholder="{{ __('Subheadline') }}" maxlength="300"></div>
        <div class="col-12"><textarea name="body" rows="3" class="form-control" maxlength="5000" placeholder="{{ __('Text (lines starting with - become a list)') }}"></textarea></div>
        <div class="col-12"><button class="btn btn-primary btn-sm">{{ __('Create page') }}</button></div>
      </form></div></div>
    @forelse ($pages as $p)
      <div class="card border-0 shadow-sm mb-3"><div class="card-body">
        <div class="d-flex justify-content-between flex-wrap gap-2"><div><strong>{{ $p['name'] }}</strong> @unless ($p['active'])<span class="badge bg-secondary">{{ __('Inactive') }}</span>@endunless<div class="small"><a href="{{ $p['url'] }}" target="_blank" rel="noopener">{{ $p['url'] }}</a></div></div>
          <div class="d-flex gap-2 align-items-start">
            <form method="POST" action="{{ $f('landing.update') }}">@csrf<input type="hidden" name="id" value="{{ $p['id'] }}"><input type="hidden" name="active" value="{{ $p['active'] ? 0 : 1 }}"><button class="btn btn-sm btn-outline-secondary">{{ $p['active'] ? __('Turn off') : __('Turn on') }}</button></form>
            <form method="POST" action="{{ $f('landing.delete') }}" onsubmit="return confirm('{{ __('Remove this page?') }}')">@csrf<input type="hidden" name="id" value="{{ $p['id'] }}"><button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button></form></div></div>
        <div class="small text-muted mt-2">{{ __('Last 30 days') }}: {{ $p['stats']['visits'] }} {{ __('visits') }} · {{ $p['stats']['leads'] }} {{ __('leads') }} · {{ $p['stats']['conversion_pct'] ?? '—' }}% · {{ $p['stats']['won_deals'] }} {{ __('deals won') }} ({{ number_format($p['stats']['won_value'], 2) }})</div>
        @foreach ($p['stats']['by_source'] as $r)<div class="d-flex justify-content-between small border-bottom py-1"><span>{{ $r['source'] }}</span><span>{{ $r['visits'] }} {{ __('visits') }} · {{ $r['leads'] }} {{ __('leads') }} · {{ $r['conversion_pct'] ?? '—' }}% · {{ number_format($r['won_value'], 2) }}</span></div>@endforeach
      </div></div>
    @empty<div class="text-muted small">{{ __('No landing pages yet.') }}</div>@endforelse

  {{-- ============================== QUOTAS ============================== --}}
  @elseif ($tab === 'quotas')
    <form method="GET" class="d-flex gap-2 align-items-end mb-3">
      <div><label class="form-label small">{{ __('Period') }}</label><input name="period" value="{{ $period }}" class="form-control form-control-sm" placeholder="2026-12 / 2026-Q4" pattern="\d{4}-(\d{2}|[Qq][1-4])"></div>
      <button class="btn btn-outline-secondary btn-sm">{{ __('Show') }}</button>
    </form>
    @php($rows = array_merge([['name' => __('Team')] + $att['team']], $att['people']))
    <div class="card border-0 shadow-sm mb-3"><div class="table-responsive"><table class="table table-sm align-middle mb-0">
      <thead class="table-light"><tr><th></th><th class="text-end">{{ __('Quota') }}</th><th class="text-end">{{ __('Won') }}</th><th class="text-end">{{ __('Projected') }}</th><th class="text-end">%</th><th>{{ __('Status') }}</th></tr></thead>
      <tbody>@foreach ($rows as $r)<tr><td>{{ $r['name'] }}</td><td class="text-end">{{ $r['target'] !== null ? number_format($r['target'], 2) : '—' }}</td><td class="text-end">{{ number_format($r['won'], 2) }}</td><td class="text-end">{{ number_format($r['projected'], 2) }}</td><td class="text-end">{{ $r['pct'] ?? '—' }}</td><td>@if ($r['status'] === 'no_goal')<span class="text-muted">—</span>@else<span class="badge bg-{{ ['reached' => 'success', 'on_track' => 'primary', 'behind' => 'warning'][$r['status']] ?? 'secondary' }}">{{ __(['reached' => 'Reached', 'on_track' => 'On track', 'behind' => 'Behind'][$r['status']] ?? $r['status']) }}</span>@endif</td></tr>@endforeach</tbody>
    </table></div></div>
    @if ($canConfig)
    <div class="card border-0 shadow-sm mb-3"><div class="card-body">
      <h2 class="h6 fw-bold">{{ __('Set a quota') }}</h2>
      <form method="POST" action="{{ $f('quota.set') }}" class="row g-2">@csrf
        <div class="col-md-3"><select name="member_id" class="form-select"><option value="0">{{ __('Team') }}</option>@foreach ($members as $m)<option value="{{ $m['id'] }}">{{ $m['name'] }}</option>@endforeach</select></div>
        <div class="col-md-3"><input name="period" value="{{ $period }}" class="form-control" required></div>
        <div class="col-md-3"><input type="number" step="0.01" min="0.01" name="target" class="form-control" placeholder="{{ __('Target') }}" required></div>
        <div class="col-md-2"><button class="btn btn-primary btn-sm">{{ __('Save') }}</button></div>
      </form>
      @foreach ($quotaList as $q)<form method="POST" action="{{ $f('quota.delete') }}" class="d-flex justify-content-between small border-bottom py-1">@csrf<input type="hidden" name="id" value="{{ $q['id'] }}"><span>{{ $q['name'] ?? __('Team') }} · {{ $q['period'] }} · {{ number_format($q['target'], 2) }}</span><button class="btn btn-sm btn-link text-danger p-0">{{ __('Remove') }}</button></form>@endforeach
    </div></div>
    @endif

  {{-- ============================== A/B TESTS ============================== --}}
  @elseif ($tab === 'abtests')
    <p class="text-muted small">{{ __('Compare 2 to 4 campaign messages on a random sample of the audience (WhatsApp) and send the winner to everyone else. Create tests by REST or MCP, choosing the messages, the sample and the metric.') }}</p>
    @forelse ($tests as $t)
      <div class="card border-0 shadow-sm mb-3"><div class="card-body">
        <div class="d-flex justify-content-between flex-wrap gap-2"><strong>{{ $t['name'] }}</strong><span class="badge bg-secondary">{{ __(ucfirst($t['status'])) }}</span></div>
        <div class="small text-muted mb-2">{{ __('Metric') }}: {{ $t['metric'] }} · {{ $t['sample_pct'] }}% · {{ $t['window_hours'] }}h</div>
        @if (!empty($t['results']))
          @foreach ($t['results']['variants'] as $v)<div class="d-flex justify-content-between small border-bottom py-1"><span>{{ $v['name'] }} @if ($t['results']['leader'] === $v['item_id'])<span class="badge bg-success">{{ __('Leading') }}</span>@endif</span><span>{{ $v['sent'] }} {{ __('sent') }} · {{ $v['replied'] }} {{ __('replies') }} · {{ $v['rate_pct'] ?? '—' }}%</span></div>@endforeach
          @if ($t['results']['significant'])<div class="small text-success mt-1">{{ __('The difference is statistically significant.') }}</div>@endif
        @endif
        @if ($canSend && $t['status'] === 'draft')<form method="POST" action="{{ $f('ab.start') }}" class="mt-2">@csrf<input type="hidden" name="id" value="{{ $t['id'] }}"><button class="btn btn-primary btn-sm">{{ __('Start test') }}</button></form>@endif
        @if ($canSend && $t['status'] === 'running')<div class="d-flex gap-2 mt-2"><form method="POST" action="{{ $f('ab.winner') }}">@csrf<input type="hidden" name="id" value="{{ $t['id'] }}"><button class="btn btn-success btn-sm">{{ __('Send the winner to the rest') }}</button></form><form method="POST" action="{{ $f('ab.cancel') }}">@csrf<input type="hidden" name="id" value="{{ $t['id'] }}"><button class="btn btn-outline-danger btn-sm">{{ __('Cancel') }}</button></form></div>@endif
      </div></div>
    @empty<div class="text-muted small">{{ __('No A/B tests yet.') }}</div>@endforelse

  {{-- ============================== CURRENCIES ============================== --}}
  @elseif ($tab === 'currencies')
    <p class="text-muted small">{{ __('Reports, forecast and goals always add up in the base currency. A deal in another currency keeps its own amount and is converted with the rate of the day; closed deals keep the rate of the day they closed.') }}</p>
    @if ($canConfig)
    <div class="card border-0 shadow-sm mb-3"><div class="card-body row g-2">
      <form method="POST" action="{{ $f('fx.base') }}" class="col-md-4 d-flex gap-2 align-items-end">@csrf
        <div><label class="form-label small">{{ __('Base currency') }}</label><input name="base" maxlength="3" class="form-control text-uppercase" value="{{ $fx['base'] }}" required></div>
        <button class="btn btn-outline-primary btn-sm">{{ __('Save') }}</button></form>
      <form method="POST" action="{{ $f('fx.rate') }}" class="col-md-8 d-flex gap-2 align-items-end flex-wrap">@csrf
        <div><label class="form-label small">{{ __('Currency') }}</label><input name="currency" maxlength="3" class="form-control text-uppercase" placeholder="USD" required></div>
        <div><label class="form-label small">{{ __('Rate (base per 1 unit)') }}</label><input name="rate" type="number" step="0.00000001" min="0.00000001" class="form-control" required></div>
        <div><label class="form-label small">{{ __('From') }}</label><input name="effective_on" type="date" class="form-control"></div>
        <button class="btn btn-primary btn-sm">{{ __('Set rate') }}</button></form>
      <form method="POST" action="{{ $f('fx.revalue') }}" class="col-12">@csrf<button class="btn btn-outline-secondary btn-sm">{{ __('Revalue open deals at the latest rates') }}</button></form>
    </div></div>
    @endif
    <div class="card border-0 shadow-sm mb-3"><div class="card-body">
      <h2 class="h6 fw-bold">{{ __('Rates') }}</h2>
      @forelse ($fx['rates'] as $r)<div class="d-flex justify-content-between small border-bottom py-1"><span>1 {{ $r['currency'] }} = {{ $r['rate'] }} {{ $fx['base'] }}</span><span class="text-muted">{{ $r['effective_on'] }}</span></div>@empty<div class="text-muted small">{{ __('No rates yet.') }}</div>@endforelse
    </div></div>
    <div class="card border-0 shadow-sm"><div class="card-body">
      <h2 class="h6 fw-bold">{{ __('Open deals in other currencies') }}</h2>
      @forelse ($fx['open_by_currency'] as $r)<div class="d-flex justify-content-between small border-bottom py-1"><span>{{ $r['currency'] }} {{ number_format($r['original'], 2) }} · {{ $r['deals'] }}</span><span>≈ {{ $fx['base'] }} {{ number_format($r['in_base'], 2) }}</span></div>@empty<div class="text-muted small">—</div>@endforelse
    </div></div>

  {{-- ============================== CALLS ============================== --}}
  @elseif ($tab === 'calls')
    <p class="text-muted small">{{ __('Calls from your phone provider appear on the customer timeline. A missed incoming call creates a call-back task. Click a number to start a call in your softphone.') }}</p>
    @if ($tel)
    <div class="card border-0 shadow-sm mb-3"><div class="card-body">
      <form method="POST" action="{{ $f('calls.settings') }}" class="row g-2">@csrf
        <div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="enabled" value="1" id="tlOn" @checked($tel['enabled'])><label class="form-check-label fw-semibold" for="tlOn">{{ __('Receive calls from the provider') }}</label></div></div>
        <div class="col-12"><label class="form-label small">{{ __('Webhook URL (give it to your provider; it carries a secret)') }}</label><input readonly class="form-control form-control-sm" value="{{ $tel['webhook_url'] }}"><div class="form-text">{{ __('The secret is hidden here; ask for it by REST with reveal=true or rotate it.') }}</div></div>
        <div class="col-md-6"><label class="form-label small">{{ __('Call link (use {phone})') }}</label><input name="dial_template" maxlength="200" class="form-control" value="{{ $tel['dial_template'] }}"></div>
        <div class="col-md-3 d-flex align-items-end"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="create_contacts" value="1" id="tlCc" @checked($tel['create_contacts'])><label class="form-check-label" for="tlCc">{{ __('Unknown callers become contacts') }}</label></div></div>
        <div class="col-md-3 d-flex align-items-end"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="task_on_missed" value="1" id="tlTm" @checked($tel['task_on_missed'])><label class="form-check-label" for="tlTm">{{ __('Missed call creates a task') }}</label></div></div>
        <div class="col-12"><button class="btn btn-primary btn-sm">{{ __('Save') }}</button></div>
      </form></div></div>
    @endif
    <div class="card border-0 shadow-sm mb-3"><div class="card-body"><h2 class="h6 fw-bold">{{ __('Log a call') }}</h2>
      <form method="POST" action="{{ $f('calls.log') }}" class="row g-2">@csrf
        <div class="col-md-2"><input type="number" name="contact_id" class="form-control" required placeholder="{{ __('Contact ID') }}"></div>
        <div class="col-md-2"><select name="direction" class="form-select"><option value="out">{{ __('Outgoing call') }}</option><option value="in">{{ __('Incoming call') }}</option></select></div>
        <div class="col-md-2"><select name="status" class="form-select"><option value="answered">{{ __('Answered') }}</option><option value="missed">{{ __('Missed') }}</option></select></div>
        <div class="col-md-2"><input type="number" name="duration_sec" min="0" class="form-control" placeholder="{{ __('Seconds') }}"></div>
        <div class="col-md-3"><input name="notes" maxlength="500" class="form-control" placeholder="{{ __('Notes') }}"></div>
        <div class="col-md-1"><button class="btn btn-outline-primary btn-sm">{{ __('Save') }}</button></div>
      </form></div></div>
    <div class="card border-0 shadow-sm"><div class="card-body">
      @forelse ($calls as $c)<div class="d-flex justify-content-between small border-bottom py-1"><span><i class="bi {{ $c['status'] === 'answered' ? 'bi-telephone' : 'bi-telephone-x' }}"></i> {{ $c['direction'] === 'in' ? __('Incoming call') : __('Outgoing call') }} · {{ $c['contact'] ?: '+' . $c['number'] }} · {{ $c['duration_sec'] ? gmdate('i:s', $c['duration_sec']) : '—' }} · {{ \Illuminate\Support\Carbon::parse($c['started_at'])->format('d/m H:i') }}@if ($c['recording_url']) · <a href="{{ $c['recording_url'] }}" rel="noopener noreferrer" target="_blank">{{ __('Recording') }}</a>@endif</span></div>@empty<div class="text-muted small">{{ __('No calls yet.') }}</div>@endforelse
    </div></div>

  {{-- ============================== COUPONS ============================== --}}
  @elseif ($tab === 'coupons')
    <p class="text-muted small">{{ __('Discount codes for the online catalog and for deals. The discount is applied to every item, so proposals, orders and charges show the same numbers.') }}</p>
    <div class="card border-0 shadow-sm mb-3"><div class="card-body">
      <form method="POST" action="{{ $f('coupon.create') }}" class="row g-2">@csrf
        <div class="col-md-3"><label class="form-label small">{{ __('Code') }}</label><input name="code" required minlength="3" maxlength="32" class="form-control text-uppercase"></div>
        <div class="col-md-3"><label class="form-label small">{{ __('Type') }}</label><select name="type" class="form-select"><option value="percent">{{ __('Percent') }}</option><option value="fixed">{{ __('Fixed amount') }}</option></select></div>
        <div class="col-md-2"><label class="form-label small">{{ __('Value') }}</label><input type="number" step="0.01" min="0.01" name="value" required class="form-control"></div>
        <div class="col-md-2"><label class="form-label small">{{ __('Minimum order') }}</label><input type="number" step="0.01" min="0" name="min_total" class="form-control"></div>
        <div class="col-md-2"><label class="form-label small">{{ __('Max uses') }}</label><input type="number" min="1" name="max_uses" class="form-control"></div>
        <div class="col-md-3"><label class="form-label small">{{ __('Valid from') }}</label><input type="date" name="starts_at" class="form-control"></div>
        <div class="col-md-3"><label class="form-label small">{{ __('Valid until') }}</label><input type="date" name="ends_at" class="form-control"></div>
        <div class="col-md-3"><label class="form-label small">{{ __('Uses per customer') }}</label><input type="number" min="0" name="per_contact" class="form-control" value="1"></div>
        <div class="col-md-3 d-flex align-items-end"><button class="btn btn-primary btn-sm">{{ __('Create coupon') }}</button></div>
      </form></div></div>
    <div class="card border-0 shadow-sm"><div class="card-body">
      @forelse ($coupons as $c)<div class="d-flex justify-content-between align-items-center small border-bottom py-1"><span><strong>{{ $c['code'] }}</strong> · {{ $c['type'] === 'percent' ? $c['value'] . '%' : number_format($c['value'], 2) }} · {{ $c['used_count'] }}{{ $c['max_uses'] ? '/' . $c['max_uses'] : '' }} {{ __('uses') }} · {{ number_format($c['discount_given'], 2) }} @if (! $c['active'])<span class="badge bg-secondary">{{ __('Off') }}</span>@endif</span>
        <span><form method="POST" action="{{ $f('coupon.update') }}" class="d-inline">@csrf<input type="hidden" name="coupon" value="{{ $c['id'] }}"><input type="hidden" name="active" value="{{ $c['active'] ? 0 : 1 }}"><button class="btn btn-link btn-sm p-0">{{ $c['active'] ? __('Turn off') : __('Turn on') }}</button></form>
        <form method="POST" action="{{ $f('coupon.delete') }}" class="d-inline ms-2" onsubmit="return confirm('{{ __('Delete this coupon?') }}')">@csrf<input type="hidden" name="coupon" value="{{ $c['id'] }}"><button class="btn btn-link btn-sm text-danger p-0">{{ __('Delete') }}</button></form></span></div>@empty<div class="text-muted small">{{ __('No coupons yet.') }}</div>@endforelse
    </div></div>

  {{-- ============================== REFERRALS ============================== --}}
  @elseif ($tab === 'referrals')
    <p class="text-muted small">{{ __('Customers share a personal link; a friend who leaves their data becomes a contact and a deal. When that deal is won the referral qualifies and you pay the reward.') }}</p>
    @if ($canConfig)
    <div class="card border-0 shadow-sm mb-3"><div class="card-body">
      <form method="POST" action="{{ $f('referral.update') }}" class="row g-2">@csrf
        <div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="enabled" value="1" id="rfOn" @checked($ref['enabled'])><label class="form-check-label fw-semibold" for="rfOn">{{ __('Referral program is on') }}</label></div></div>
        <div class="col-md-4"><label class="form-label small">{{ __('Reward') }}</label><select name="reward_type" class="form-select"><option value="fixed" @selected($ref['reward_type'] === 'fixed')>{{ __('Fixed amount') }}</option><option value="percent" @selected($ref['reward_type'] === 'percent')>{{ __('% of the deal') }}</option><option value="text" @selected($ref['reward_type'] === 'text')>{{ __('Other (text)') }}</option></select></div>
        <div class="col-md-3"><label class="form-label small">{{ __('Value') }}</label><input type="number" step="0.01" min="0" name="reward_value" class="form-control" value="{{ $ref['reward_value'] }}"></div>
        <div class="col-md-5"><label class="form-label small">{{ __('Reward text') }}</label><input name="reward_text" maxlength="200" class="form-control" value="{{ $ref['reward_text'] }}"></div>
        <div class="col-md-6"><label class="form-label small">{{ __('Title') }}</label><input name="title" maxlength="120" class="form-control" value="{{ $ref['title'] }}"></div>
        <div class="col-md-6"><label class="form-label small">{{ __('Terms') }}</label><textarea name="terms" rows="2" maxlength="2000" class="form-control">{{ $ref['terms'] }}</textarea></div>
        <div class="col-12"><button class="btn btn-primary btn-sm">{{ __('Save') }}</button></div>
      </form></div></div>
    @endif
    <div class="card border-0 shadow-sm mb-3"><div class="card-body">
      <h2 class="h6 fw-bold">{{ __('Personal link of a customer') }}</h2>
      <form method="POST" action="{{ $f('referral.link') }}" class="row g-2">@csrf
        <div class="col-md-4"><input type="number" name="contact_id" class="form-control" required placeholder="{{ __('Contact ID') }}"></div>
        <div class="col-md-5 d-flex align-items-center"><div class="form-check"><input class="form-check-input" type="checkbox" name="send" value="1" id="rfSend" checked><label class="form-check-label" for="rfSend">{{ __('Also send it in their conversation') }}</label></div></div>
        <div class="col-md-3"><button class="btn btn-outline-primary btn-sm">{{ __('Create link') }}</button></div>
      </form></div></div>
    <div class="card border-0 shadow-sm mb-3"><div class="card-body"><h2 class="h6 fw-bold">{{ __('Ranking') }}</h2>
      @forelse ($ranking as $r)<div class="d-flex justify-content-between small border-bottom py-1"><span>{{ $r['name'] }}</span><span>{{ $r['qualified'] }}/{{ $r['referrals'] }} · {{ number_format($r['reward_pending'], 2) }}</span></div>@empty<div class="text-muted small">—</div>@endforelse</div></div>
    <div class="card border-0 shadow-sm"><div class="card-body"><h2 class="h6 fw-bold">{{ __('Referrals') }}</h2>
      @forelse ($referrals as $r)<div class="d-flex justify-content-between align-items-center small border-bottom py-1"><span>{{ $r['referrer'] }} → {{ $r['referred'] }} <span class="badge bg-secondary">{{ __(ucfirst($r['status'])) }}</span>@if ($r['reward_amount']) · {{ number_format($r['reward_amount'], 2) }}@endif @if ($r['reward_text']) · {{ $r['reward_text'] }}@endif</span>
        <span>@if ($r['status'] === 'qualified')<form method="POST" action="{{ $f('referral.status') }}" class="d-inline">@csrf<input type="hidden" name="referral" value="{{ $r['id'] }}"><input type="hidden" name="status" value="rewarded"><button class="btn btn-link btn-sm p-0">{{ __('Mark as rewarded') }}</button></form>@endif
        @if (in_array($r['status'], ['new', 'qualified'], true))<form method="POST" action="{{ $f('referral.status') }}" class="d-inline ms-2">@csrf<input type="hidden" name="referral" value="{{ $r['id'] }}"><input type="hidden" name="status" value="rejected"><button class="btn btn-link btn-sm text-danger p-0">{{ __('Reject') }}</button></form>@endif</span></div>@empty<div class="text-muted small">{{ __('No referrals yet.') }}</div>@endforelse</div></div>

  {{-- ============================== PORTAL ============================== --}}
  @elseif ($tab === 'portal')
    <p class="text-muted small">{{ __('A private link (valid for some days) where the customer sees their tickets, contracts, proposals, payments and appointments, and can open or answer a ticket.') }}</p>
    <div class="card border-0 shadow-sm mb-3"><div class="card-body">
      <form method="POST" action="{{ $f('portal.update') }}" class="row g-2">@csrf
        <div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="enabled" value="1" id="poOn" @checked($portal['enabled'])><label class="form-check-label fw-semibold" for="poOn">{{ __('Customer portal is on') }}</label></div></div>
        <div class="col-md-6"><label class="form-label small">{{ __('Title') }}</label><input name="title" maxlength="120" class="form-control" value="{{ $portal['title'] }}"></div>
        <div class="col-md-3"><label class="form-label small">{{ __('Link valid for (days)') }}</label><input type="number" name="link_days" min="1" max="365" class="form-control" value="{{ $portal['link_days'] }}"></div>
        <div class="col-md-3 d-flex align-items-end"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="allow_tickets" value="1" id="poTk" @checked($portal['allow_tickets'])><label class="form-check-label" for="poTk">{{ __('Customers can open tickets') }}</label></div></div>
        <div class="col-12"><label class="form-label small">{{ __('Welcome text') }}</label><textarea name="welcome" rows="2" maxlength="1000" class="form-control">{{ $portal['welcome'] }}</textarea></div>
        <div class="col-12"><button class="btn btn-primary btn-sm">{{ __('Save') }}</button></div>
      </form></div></div>
    <div class="card border-0 shadow-sm"><div class="card-body">
      <h2 class="h6 fw-bold">{{ __('Send a link to a customer') }}</h2>
      <form method="POST" action="{{ $f('portal.link') }}" class="row g-2">@csrf
        <div class="col-md-4"><input type="number" name="contact_id" class="form-control" required placeholder="{{ __('Contact ID') }}"></div>
        <div class="col-md-5 d-flex align-items-center"><div class="form-check"><input class="form-check-input" type="checkbox" name="send" value="1" id="poSend" checked><label class="form-check-label" for="poSend">{{ __('Also send it in their conversation') }}</label></div></div>
        <div class="col-md-3"><button class="btn btn-outline-primary btn-sm">{{ __('Create link') }}</button></div>
      </form></div></div>

  {{-- ============================== PAYMENTS ============================== --}}
  @elseif ($tab === 'payments')
    <p class="text-muted small">{{ __('Charge customers by Pix or boleto with your own Asaas account: the money goes straight to you. Paid charges close the order or deal as won.') }}</p>
    @if (! $acct['connected'])
      @if (true)
      <div class="card border-0 shadow-sm mb-3"><div class="card-body">
        <h2 class="h6 fw-bold">{{ __('Connect Asaas') }}</h2>
        <form method="POST" action="{{ $f('payacct.connect') }}" class="row g-2">@csrf
          <div class="col-md-7"><input name="api_key" type="password" class="form-control" placeholder="{{ __('API key') }}" required autocomplete="new-password"></div>
          <div class="col-md-3 form-check pt-2 ms-2"><input type="hidden" name="sandbox" value="0"><input type="checkbox" class="form-check-input" name="sandbox" value="1" id="sbx"><label for="sbx" class="form-check-label">{{ __('Test mode (sandbox)') }}</label></div>
          <div class="col-md-2"><button class="btn btn-primary w-100">{{ __('Connect') }}</button></div>
        </form>
      </div></div>
      @endif
    @else
      <div class="card border-0 shadow-sm mb-3"><div class="card-body">
        <span class="badge text-bg-success">{{ __('Connected') }}</span> Asaas @if ($acct['sandbox'])<span class="badge text-bg-warning">sandbox</span>@endif
        @if ($acct['webhook_token'])<div class="small text-muted mt-2">{{ __('If payments are not confirmed automatically, register this webhook in Asaas (events PAYMENT_CONFIRMED and PAYMENT_RECEIVED):') }}<br><code>{{ $acct['webhook_url'] }}</code> · {{ __('Auth token') }}: <code>{{ $acct['webhook_token'] }}</code></div>@endif
        <form method="POST" action="{{ $f('payacct.disconnect') }}" class="mt-2" onsubmit="return confirm('{{ __('Disconnect the payment provider?') }}')">@csrf<button class="btn btn-sm btn-outline-danger">{{ __('Disconnect') }}</button></form>
      </div></div>
      <div class="card border-0 shadow-sm mb-3"><div class="card-body">
        <h2 class="h6 fw-bold">{{ __('New charge') }}</h2>
        <form method="POST" action="{{ $f('charge.create') }}" class="row g-2">@csrf
          <div class="col-md-2"><input name="contact_id" type="number" min="1" class="form-control" placeholder="{{ __('Contact #') }}" required></div>
          <div class="col-md-2"><input name="amount" type="number" step="0.01" min="5" class="form-control" placeholder="{{ __('Amount') }}" required></div>
          <div class="col-md-2"><select name="method" class="form-select"><option value="pix">Pix</option><option value="boleto">Boleto</option><option value="any">{{ __('Customer chooses') }}</option></select></div>
          <div class="col-md-2"><input name="due_days" type="number" min="1" max="60" class="form-control" placeholder="{{ __('Due in (days)') }}"></div>
          <div class="col-md-3"><input name="description" class="form-control" placeholder="{{ __('Description') }}" maxlength="200"></div>
          <div class="col-md-1"><button class="btn btn-primary w-100"><i class="bi bi-plus-lg"></i></button></div>
          <div class="col-md-4"><input name="document" class="form-control" placeholder="{{ __('CPF / CNPJ (required for boleto)') }}" maxlength="20"></div>
          <div class="col-auto form-check ms-2 pt-2"><input type="hidden" name="send" value="0"><input type="checkbox" class="form-check-input" name="send" value="1" id="snd" checked><label for="snd" class="form-check-label">{{ __('Send it in the conversation') }}</label></div>
        </form>
      </div></div>
    @endif
    <div class="card border-0 shadow-sm"><div class="table-responsive"><table class="table align-middle mb-0">
      <thead><tr><th>#</th><th>{{ __('Customer') }}</th><th>{{ __('Amount') }}</th><th>{{ __('Due') }}</th><th>{{ __('Status') }}</th><th></th></tr></thead><tbody>
      @forelse ($charges as $c)
        <tr><td>{{ $c['id'] }}</td><td>#{{ $c['contact_id'] }} <span class="small text-muted">{{ $c['description'] }}</span></td><td>{{ $money($c['amount']) }} <span class="small text-muted">{{ strtoupper($c['method']) }}</span></td><td>{{ \Illuminate\Support\Carbon::parse($c['due_date'])->format('d/m') }}</td><td>{{ __(ucfirst($c['status'])) }}</td>
          <td class="text-nowrap">@if (in_array($c['status'], ['pending', 'overdue']))
            <form method="POST" action="{{ $f('charge.send') }}" class="d-inline">@csrf<input type="hidden" name="charge" value="{{ $c['id'] }}"><button class="btn btn-sm btn-outline-primary">{{ __('Send') }}</button></form>
            <form method="POST" action="{{ $f('charge.cancel') }}" class="d-inline">@csrf<input type="hidden" name="charge" value="{{ $c['id'] }}"><button class="btn btn-sm btn-outline-danger">{{ __('Cancel') }}</button></form>
          @endif</td></tr>
      @empty<tr><td colspan="6" class="text-center text-muted py-4">{{ __('No charges yet.') }}</td></tr>@endforelse
    </tbody></table></div></div>

  {{-- ============================== PRICES ============================== --}}
  @elseif ($tab === 'prices')
    <div class="row g-3 mb-3">
      <div class="col-md-6"><div class="card border-0 shadow-sm h-100"><div class="card-body">
        <h2 class="h6 fw-bold">{{ __('Discount approval') }}</h2>
        <p class="small text-muted">{{ __('A proposal whose discount is above this limit needs approval before it can be sent.') }}</p>
        <form method="POST" action="{{ $f('policy.set') }}" class="d-flex gap-2">@csrf
          <div class="input-group"><input name="max_pct" type="number" step="0.01" min="0" max="100" class="form-control" value="{{ $policy['max_pct'] ?? 0 }}" required><span class="input-group-text">%</span></div>
          <button class="btn btn-primary">{{ __('Save') }}</button>
        </form>
      </div></div></div>
      <div class="col-md-6"><div class="card border-0 shadow-sm h-100"><div class="card-body">
        <h2 class="h6 fw-bold">{{ __('New price list') }}</h2>
        <form method="POST" action="{{ $f('pricelist.create') }}" class="row g-2">@csrf
          <div class="col-6"><input name="name" class="form-control" placeholder="{{ __('Name') }}" required maxlength="120"></div>
          <div class="col-3"><input name="discount_pct" type="number" step="0.01" min="0" max="100" class="form-control" placeholder="% {{ __('off') }}"></div>
          <div class="col-3"><button class="btn btn-primary w-100">{{ __('Create') }}</button></div>
        </form>
      </div></div></div>
    </div>
    @foreach ($lists as $l)
      <div class="card border-0 shadow-sm mb-3"><div class="card-body">
        <div class="d-flex justify-content-between align-items-center mb-2">
          <h2 class="h6 fw-bold mb-0">{{ $l['name'] }} @if ($l['is_default'] ?? false)<span class="badge text-bg-secondary">{{ __('Default') }}</span>@endif <span class="text-muted small">{{ $l['discount_pct'] }}%</span></h2>
          <form method="POST" action="{{ $f('pricelist.delete') }}" onsubmit="return confirm('{{ __('Remove this price list?') }}')">@csrf<input type="hidden" name="list" value="{{ $l['id'] }}"><button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button></form>
        </div>
        <ul class="small mb-2">@forelse ($l['items'] as $i)<li>{{ $products->firstWhere('id', $i['product_id'])->name ?? '#'.$i['product_id'] }} — {{ __('from') }} {{ $i['min_qty'] }}: {{ $money($i['price']) }}</li>@empty<li class="text-muted">{{ __('No special prices.') }}</li>@endforelse</ul>
        <form method="POST" action="{{ $f('pricelist.item') }}" class="row g-2">@csrf<input type="hidden" name="list" value="{{ $l['id'] }}">
          <div class="col-md-5"><select name="product_id" class="form-select form-select-sm" required>@foreach ($products as $p)<option value="{{ $p->id }}">{{ $p->name }} {{ $p->sku }}</option>@endforeach</select></div>
          <div class="col-md-2"><input name="min_qty" type="number" step="0.01" min="0.01" class="form-control form-control-sm" placeholder="{{ __('Min. qty') }}"></div>
          <div class="col-md-3"><input name="price" type="number" step="0.01" min="0" class="form-control form-control-sm" placeholder="{{ __('Price') }}" required></div>
          <div class="col-md-2"><button class="btn btn-sm btn-outline-primary w-100">{{ __('Set price') }}</button></div>
        </form>
      </div></div>
    @endforeach
    <h2 class="h6 fw-bold mt-4">{{ __('Discount approvals') }}</h2>
    <div class="card border-0 shadow-sm"><div class="table-responsive"><table class="table align-middle mb-0">
      <thead><tr><th>{{ __('Deal') }}</th><th>%</th><th>{{ __('Reason') }}</th><th>{{ __('Status') }}</th><th></th></tr></thead><tbody>
      @forelse ($approvals as $a)
        <tr><td>#{{ $a['deal_id'] }}</td><td>{{ $a['discount_pct'] }}</td><td class="small">{{ $a['reason'] }}</td><td>{{ __(ucfirst($a['status'])) }}</td>
          <td>@if ($a['status'] === 'pending')
            <form method="POST" action="{{ $f('approval.decide') }}" class="d-flex gap-1">@csrf<input type="hidden" name="approval" value="{{ $a['id'] }}">
              <button name="approve" value="1" class="btn btn-sm btn-success">{{ __('Approve') }}</button><button name="approve" value="0" class="btn btn-sm btn-outline-danger">{{ __('Reject') }}</button></form>
          @endif</td></tr>
      @empty<tr><td colspan="5" class="text-center text-muted py-3">{{ __('No approvals requested.') }}</td></tr>@endforelse
      </tbody></table></div></div>

  {{-- ============================== LEADS ============================== --}}
  @elseif ($tab === 'leads')
    <p class="text-muted small">{{ __('New conversations are handed to the team automatically. If nobody answers within the limit, the lead moves to the next person.') }}</p>
    <div class="card border-0 shadow-sm mb-3"><div class="card-body">
      <form method="POST" action="{{ $f('rule.create') }}" class="row g-2">@csrf
        <div class="col-md-3"><input name="name" class="form-control" placeholder="{{ __('Rule name') }}" required maxlength="120"></div>
        <div class="col-md-2"><input name="match_channel" class="form-control" placeholder="{{ __('Channel (optional)') }}" maxlength="30"></div>
        <div class="col-md-2"><input name="match_prefix" class="form-control" placeholder="{{ __('Phone prefix') }}" maxlength="20"></div>
        <div class="col-md-2"><select name="strategy" class="form-select"><option value="round_robin">{{ __('Round-robin') }}</option><option value="least_loaded">{{ __('Least loaded') }}</option></select></div>
        <div class="col-md-2"><input name="fallback_hours" type="number" min="1" max="720" class="form-control" placeholder="{{ __('Reassign after (h)') }}"></div>
        <div class="col-md-3"><input name="match_regions" class="form-control" placeholder="{{ __('Regions, comma separated (SP, RJ)') }}" maxlength="500"></div>
        <div class="col-md-2"><input name="region_field" class="form-control" placeholder="{{ __('Contact field (state)') }}" maxlength="40"></div>
        <div class="col-md-3"><select name="match_segment_id" class="form-select"><option value="">{{ __('Any segment') }}</option>@foreach ($segments as $sg)<option value="{{ $sg->id }}">{{ $sg->name }}</option>@endforeach</select></div>
        <div class="col-md-2"><input name="match_min_value" type="number" min="0" step="0.01" class="form-control" placeholder="{{ __('Deal value from') }}"></div>
        <div class="col-md-2"><input name="match_max_value" type="number" min="0" step="0.01" class="form-control" placeholder="{{ __('Deal value up to') }}"></div>
        <div class="col-md-8"><select name="agents[]" class="form-select" multiple required size="3">@foreach ($team as $u)<option value="{{ $u->id }}">{{ $u->name }}</option>@endforeach</select></div>
        <div class="col-md-2"><button class="btn btn-primary w-100">{{ __('Add rule') }}</button></div>
      </form>
    </div></div>
    <div class="card border-0 shadow-sm mb-3"><div class="table-responsive"><table class="table align-middle mb-0">
      <thead><tr><th>#</th><th>{{ __('Name') }}</th><th>{{ __('Matches') }}</th><th>{{ __('Strategy') }}</th><th>{{ __('Team') }}</th><th></th></tr></thead><tbody>
      @forelse ($rules as $r)
        <tr><td>{{ $r['priority'] }}</td><td>{{ $r['name'] }}</td>
          <td class="small">{{ collect([$r['match_channel'], $r['match_prefix'], $r['match_source'], $r['match_regions'] ? implode('/', $r['match_regions']) : null, $r['match_segment_id'] ? __('Segment') . ' #' . $r['match_segment_id'] : null, ($r['match_min_value'] !== null || $r['match_max_value'] !== null) ? (($r['match_min_value'] ?? 0) . '–' . ($r['match_max_value'] ?? '∞')) : null])->filter()->implode(' · ') ?: __('Everything') }}</td>
          <td>{{ $r['strategy'] === 'least_loaded' ? __('Least loaded') : __('Round-robin') }}</td>
          <td class="small">{{ $team->whereIn('id', $r['agents'] ?? [])->pluck('name')->implode(', ') }}</td>
          <td><form method="POST" action="{{ $f('rule.delete') }}" onsubmit="return confirm('{{ __('Remove this rule?') }}')">@csrf<input type="hidden" name="rule" value="{{ $r['id'] }}"><button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button></form></td></tr>
      @empty<tr><td colspan="6" class="text-center text-muted py-3">{{ __('No rules yet.') }}</td></tr>@endforelse
      </tbody></table></div></div>
    <div class="card border-0 shadow-sm mb-3"><div class="card-body"><h2 class="h6 fw-bold">{{ __('Territory coverage') }}</h2>
      @foreach ($coverage['territories'] as $c)<div class="d-flex justify-content-between small border-bottom py-1"><span>{{ $c['name'] }}</span><span>{{ $c['contacts'] }} {{ __('contacts') }} · {{ $c['open_deals'] }} {{ __('open deals') }} ({{ number_format($c['open_value'], 2) }}) · {{ $c['unassigned_deals'] }} {{ __('unassigned') }}</span></div>@endforeach
      <div class="small text-muted mt-1">{{ $coverage['contacts_uncovered'] }} / {{ $coverage['contacts_total'] }} {{ __('contacts are not covered by any rule.') }}</div></div></div>
    <div class="d-flex gap-2"><form method="POST" action="{{ $f('rule.run') }}">@csrf<button class="btn btn-outline-secondary">{{ __('Reassign stale leads now') }}</button></form>
    <form method="POST" action="{{ $f('rule.apply') }}">@csrf<button class="btn btn-outline-secondary">{{ __('Assign open deals without an owner') }}</button></form></div>

  {{-- ============================== CONTRACTS ============================== --}}
  @elseif ($tab === 'contracts')
    <p class="text-muted small">{{ __('A contract is created from a deal, sent as a link and signed online by the customer.') }}</p>
    <div class="card border-0 shadow-sm mb-3"><div class="card-body">
      <form method="POST" action="{{ $f('contract.create') }}" class="row g-2">@csrf
        <div class="col-md-2"><input name="deal_id" type="number" min="1" class="form-control" placeholder="{{ __('Deal #') }}" required></div>
        <div class="col-md-4"><input name="title" class="form-control" placeholder="{{ __('Title') }}" maxlength="200"></div>
        <div class="col-md-2"><input name="term_months" type="number" min="1" max="120" class="form-control" placeholder="{{ __('Months') }}"></div>
        <div class="col-md-2"><input name="adjustment_pct" type="number" step="0.01" min="0" max="100" class="form-control" placeholder="% {{ __('adjustment') }}"></div>
        <div class="col-md-2"><button class="btn btn-primary w-100">{{ __('Create contract') }}</button></div>
        <div class="col-12 form-check ms-2"><input type="hidden" name="auto_renew" value="0"><input type="checkbox" class="form-check-input" name="auto_renew" value="1" id="ar"><label for="ar" class="form-check-label">{{ __('Renew automatically') }}</label></div>
      </form>
    </div></div>
    <div class="card border-0 shadow-sm"><div class="table-responsive"><table class="table align-middle mb-0">
      <thead><tr><th>#</th><th>{{ __('Title') }}</th><th>{{ __('Total') }}</th><th>{{ __('Status') }}</th><th>{{ __('Link') }}</th><th></th></tr></thead><tbody>
      @forelse ($contracts as $c)
        <tr><td>{{ $c['id'] }}</td><td>{{ $c['title'] }}</td><td>{{ $money($c['total'] ?? 0) }}</td><td>{{ __(ucfirst($c['status'])) }}</td>
          <td class="small">@if (!empty($c["sign_url"]))<input class="form-control form-control-sm" readonly value="{{ $c["sign_url"] }}" onclick="this.select()">@endif</td>
          <td class="text-nowrap">
            @if (in_array($c['status'], ['draft', 'sent']))
              <form method="POST" action="{{ $f('contract.send') }}" class="d-inline">@csrf<input type="hidden" name="contract" value="{{ $c['id'] }}"><button class="btn btn-sm btn-outline-primary">{{ __('Send') }}</button></form>
              <form method="POST" action="{{ $f('contract.cancel') }}" class="d-inline">@csrf<input type="hidden" name="contract" value="{{ $c['id'] }}"><button class="btn btn-sm btn-outline-danger">{{ __('Cancel') }}</button></form>
            @endif
          </td></tr>
      @empty<tr><td colspan="6" class="text-center text-muted py-3">{{ __('No contracts yet.') }}</td></tr>@endforelse
      </tbody></table></div></div>

  {{-- ============================== OBJECTS ============================== --}}
  @elseif ($tab === 'objects')
    <p class="text-muted small">{{ __('Your own record types (for example vehicles or properties) with typed fields, available through the API and MCP.') }}</p>
    <div class="card border-0 shadow-sm mb-3"><div class="card-body">
      <form method="POST" action="{{ $f('object.define') }}" class="row g-2" id="objform">@csrf
        <div class="col-md-3"><input name="key" class="form-control" placeholder="{{ __('Key (e.g. vehicle)') }}" required maxlength="40" pattern="[a-z0-9_]+"></div>
        <div class="col-md-4"><input name="name" class="form-control" placeholder="{{ __('Name') }}" required maxlength="80"></div>
        <div class="col-md-3"><input id="flds" class="form-control" placeholder="{{ __('Fields: plate, model, year') }}" required></div>
        <div class="col-md-2"><button class="btn btn-primary w-100">{{ __('Save object') }}</button></div>
      </form>
    </div></div>
    <script>
      document.getElementById('objform').addEventListener('submit', function (e) {
        var f = this, v = document.getElementById('flds').value.split(',').map(function (s) { return s.trim(); }).filter(Boolean);
        f.querySelectorAll('input.gen').forEach(function (n) { n.remove(); });
        v.forEach(function (name, i) {
          [['key', name.toLowerCase().replace(/[^a-z0-9_]+/g, '_')], ['label', name], ['type', 'text']].forEach(function (p) {
            var n = document.createElement('input'); n.type = 'hidden'; n.className = 'gen'; n.name = 'fields[' + i + '][' + p[0] + ']'; n.value = p[1]; f.appendChild(n);
          });
        });
      });
    </script>
    <div class="card border-0 shadow-sm"><div class="table-responsive"><table class="table align-middle mb-0">
      <thead><tr><th>{{ __('Key') }}</th><th>{{ __('Name') }}</th><th>{{ __('Fields') }}</th><th></th></tr></thead><tbody>
      @forelse ($objects as $o)
        <tr><td><code>{{ $o['key'] }}</code></td><td>{{ $o['name'] }}</td><td class="small">{{ collect($o['fields'] ?? [])->pluck('label')->implode(', ') }}</td>
          <td><form method="POST" action="{{ $f('object.delete') }}" onsubmit="return confirm('{{ __('Remove this object and its records?') }}')">@csrf<input type="hidden" name="key" value="{{ $o['key'] }}"><button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button></form></td></tr>
      @empty<tr><td colspan="4" class="text-center text-muted py-3">{{ __('No custom objects yet.') }}</td></tr>@endforelse
      </tbody></table></div></div>

  {{-- ============================== PARTNERS ============================== --}}
  @elseif ($tab === 'partners')
    <div class="row g-3 mb-3">
      <div class="col-md-8"><div class="card border-0 shadow-sm h-100"><div class="card-body">
        <h2 class="h6 fw-bold">{{ __('New partner') }}</h2>
        <form method="POST" action="{{ $f('partner.create') }}" class="row g-2">@csrf
          <div class="col-md-4"><input name="name" class="form-control" placeholder="{{ __('Name') }}" required maxlength="120"></div>
          <div class="col-md-4"><input name="email" type="email" class="form-control" placeholder="E-mail" maxlength="160"></div>
          <div class="col-md-2"><input name="commission_pct" type="number" step="0.01" min="0" max="100" class="form-control" placeholder="%"></div>
          <div class="col-md-2"><button class="btn btn-primary w-100">{{ __('Add') }}</button></div>
        </form>
      </div></div></div>
      <div class="col-md-4"><div class="card border-0 shadow-sm h-100"><div class="card-body">
        <h2 class="h6 fw-bold">{{ __('Seller commission') }}</h2>
        <form method="POST" action="{{ $f('commission.settings') }}" class="d-flex gap-2">@csrf
          <div class="input-group"><input name="seller_pct" type="number" step="0.01" min="0" max="100" class="form-control" value="{{ $settings['seller_pct'] ?? 0 }}" required><span class="input-group-text">%</span></div>
          <button class="btn btn-primary">{{ __('Save') }}</button>
        </form>
      </div></div></div>
    </div>
    <div class="card border-0 shadow-sm mb-3"><div class="table-responsive"><table class="table align-middle mb-0">
      <thead><tr><th>{{ __('Partner') }}</th><th>%</th><th>{{ __('API key') }}</th></tr></thead><tbody>
      @forelse ($partners as $p)<tr><td>{{ $p['name'] }}</td><td>{{ $p['commission_pct'] }}</td><td><input class="form-control form-control-sm" readonly value="{{ $p['api_key'] ?? '' }}" onclick="this.select()"></td></tr>
      @empty<tr><td colspan="3" class="text-center text-muted py-3">{{ __('No partners yet.') }}</td></tr>@endforelse
    </tbody></table></div></div>
    <h2 class="h6 fw-bold">{{ __('Deal registrations') }}</h2>
    <div class="card border-0 shadow-sm mb-3"><div class="table-responsive"><table class="table align-middle mb-0"><tbody>
      @forelse ($registrations as $g)
        <tr><td>{{ $g['name'] }} <span class="text-muted small">{{ $g['phone'] }} {{ $g['company'] ?? '' }}</span></td><td>{{ __(ucfirst($g['status'])) }}</td>
          <td class="text-end">@if ($g['status'] === 'pending')
            <form method="POST" action="{{ $f('registration.approve') }}" class="d-inline">@csrf<input type="hidden" name="registration" value="{{ $g['id'] }}"><button class="btn btn-sm btn-success">{{ __('Approve') }}</button></form>
            <form method="POST" action="{{ $f('registration.reject') }}" class="d-inline">@csrf<input type="hidden" name="registration" value="{{ $g['id'] }}"><button class="btn btn-sm btn-outline-danger">{{ __('Reject') }}</button></form>
          @endif</td></tr>
      @empty<tr><td class="text-center text-muted py-3">{{ __('No registrations yet.') }}</td></tr>@endforelse
    </tbody></table></div></div>
    <h2 class="h6 fw-bold">{{ __('Commissions') }}</h2>
    <div class="card border-0 shadow-sm"><div class="table-responsive"><table class="table align-middle mb-0">
      <thead><tr><th>{{ __('Deal') }}</th><th>{{ __('Base') }}</th><th>%</th><th>{{ __('Amount') }}</th><th>{{ __('Status') }}</th><th></th></tr></thead><tbody>
      @forelse ($commissions as $c)
        <tr><td>#{{ $c['deal_id'] }}</td><td>{{ $money($c['base']) }}</td><td>{{ $c['pct'] }}</td><td>{{ $money($c['amount']) }}</td><td>{{ __(ucfirst($c['status'])) }}</td>
          <td>@if ($c['status'] === 'pending')<form method="POST" action="{{ $f('commission.pay') }}">@csrf<input type="hidden" name="commission" value="{{ $c['id'] }}"><button class="btn btn-sm btn-outline-primary">{{ __('Mark as paid') }}</button></form>@endif</td></tr>
      @empty<tr><td colspan="6" class="text-center text-muted py-3">{{ __('No commissions yet.') }}</td></tr>@endforelse
    </tbody></table></div></div>

  {{-- ============================== ERP ============================== --}}
  @elseif ($tab === 'erp')
    <p class="text-muted small">{{ __('SAP Business One: products and stock, customers and won deals as sales orders, synced every hour.') }}</p>
    @if ($erp)
      <div class="card border-0 shadow-sm mb-3"><div class="card-body">
        <div class="mb-2"><span class="badge {{ $erp['status'] === 'connected' ? 'text-bg-success' : 'text-bg-danger' }}">{{ $erp['status'] === 'connected' ? __('Connected') : __('Error') }}</span>
          <span class="ms-2">{{ $erp['base_url'] }} · {{ $erp['company_db'] }}</span></div>
        @if ($erp['last_error'])<div class="small text-danger mb-2">{{ $erp['last_error'] }}</div>@endif
        @if ($erp['last_sync_at'])<div class="small text-muted mb-2">{{ __('Last sync') }}: {{ \Illuminate\Support\Carbon::parse($erp['last_sync_at'])->format('d/m/Y H:i') }} — {{ __('products') }} {{ $erp['last_result']['products'] ?? 0 }}, {{ __('contacts') }} {{ $erp['last_result']['contacts'] ?? 0 }}, {{ __('orders') }} {{ $erp['last_result']['orders'] ?? 0 }}</div>@endif
        <form method="POST" action="{{ $f('erp.sync') }}" class="d-inline">@csrf<button class="btn btn-primary">{{ __('Sync now') }}</button></form>
        <form method="POST" action="{{ $f('erp.disconnect') }}" class="d-inline" onsubmit="return confirm('{{ __('Disconnect the ERP?') }}')">@csrf<button class="btn btn-outline-danger">{{ __('Disconnect') }}</button></form>
      </div></div>
    @endif
    <div class="card border-0 shadow-sm"><div class="card-body">
      <h2 class="h6 fw-bold">{{ $erp ? __('Change connection') : __('Connect') }}</h2>
      <form method="POST" action="{{ $f('erp.connect') }}" class="row g-2">@csrf
        <div class="col-md-6"><input name="base_url" type="url" class="form-control" placeholder="https://sap-host:50000" required></div>
        <div class="col-md-6"><input name="company_db" class="form-control" placeholder="CompanyDB" required maxlength="80"></div>
        <div class="col-md-5"><input name="username" class="form-control" placeholder="{{ __('User') }}" required maxlength="80" autocomplete="off"></div>
        <div class="col-md-5"><input name="password" type="password" class="form-control" placeholder="{{ __('Password') }}" required autocomplete="new-password"></div>
        <div class="col-md-2"><button class="btn btn-primary w-100">{{ __('Connect') }}</button></div>
      </form>
    </div></div>

  {{-- ============================== CALENDAR ============================== --}}
  @elseif ($tab === 'calendar')
    @include('salesops.calendar')
  @endif
</div>
@endsection
