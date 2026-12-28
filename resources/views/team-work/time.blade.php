@extends('layouts.app-master')

@section('template_title', __('Time tracking'))

@section('content')
<div class="container py-4" style="max-width:980px">
  <h4 class="mb-1"><i class="bi bi-stopwatch me-1"></i> {{ __('Time tracking') }}</h4>
  <p class="text-muted small">{{ __("Record hours worked on deals and tickets (last 30 days).") }}</p>
  @include('layouts.partials.messages')
  <form method="POST" action="{{ route('time.store') }}" class="card p-3 mb-3">@csrf
    <div class="row g-2"><div class="col-md-2"><input type="number" min="1" max="1440" name="minutes" class="form-control" required placeholder="{{ __('Minutes') }}"></div>
    <div class="col-md-3"><input type="date" name="worked_on" class="form-control" required value="{{ now()->toDateString() }}"></div>
    <div class="col-md-2"><input type="number" name="ticket_id" class="form-control" placeholder="Ticket #"></div>
    <div class="col-md-5"><input name="note" class="form-control" maxlength="300" placeholder="{{ __('Note') }}"></div></div>
    <div class="mt-2"><label class="small me-3"><input type="checkbox" name="billable" value="1" checked> {{ __('Billable') }}</label><button class="btn btn-primary btn-sm">{{ __('Save') }}</button></div>
  </form>
  <p><b>{{ number_format($report['total_minutes'] / 60, 1) }} h</b> · {{ __('Billable') }}: {{ number_format($report['billable_minutes'] / 60, 1) }} h
    @foreach ($report['by_person'] as $p)<span class="badge bg-light text-dark">{{ $p['name'] }}: {{ number_format($p['minutes'] / 60, 1) }} h</span>@endforeach</p>
  <div class="card"><table class="table mb-0"><tbody>@foreach ($report['entries'] as $e)<tr><td>{{ $e['worked_on'] }}</td><td>{{ $e['by'] }} <span class="text-muted small">{{ $e['note'] }}</span></td><td class="text-end">{{ $e['minutes'] }} min</td></tr>@endforeach</tbody></table></div>
</div>
@endsection
