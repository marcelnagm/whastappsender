@extends('layouts.app-master')

@section('template_title', __('Lead response'))

@section('content')
<div class="container py-4" style="max-width:980px">
  <h4 class="mb-1"><i class="bi bi-alarm me-1"></i> {{ __('Lead response') }}</h4>
  <p class="text-muted small">{{ __("How fast new leads get a first message, call or activity.") }}</p>
  @include('layouts.partials.messages')
  @php($s = $report['settings'])
  @teamcan('automations')
  <form method="POST" action="{{ route('lead-sla.update') }}" class="card p-3 mb-3 d-flex flex-row flex-wrap gap-3 align-items-center">@csrf @method('PUT')
    <label>{{ __('Deadline (hours)') }} <input type="number" min="1" max="720" name="hours" class="form-control d-inline-block" style="width:90px" value="{{ $s['hours'] }}"></label>
    <label><input type="checkbox" name="enabled" value="1" @checked($s['enabled'])> {{ __('Create a task when it passes') }}</label>
    <button class="btn btn-primary btn-sm">{{ __('Save') }}</button>
  </form>
  @endteamcan
  <p>{{ __('Average hours to first contact (30 days)') }}: <b>{{ $report['average_hours'] ?? '—' }}</b></p>
  <div class="card"><table class="table mb-0"><tbody>
    @foreach ($report['waiting'] as $w)<tr @class(['table-warning' => $w['late']])><td><a href="{{ route('deals.desk', $w['deal_id']) }}">{{ $w['title'] }}</a></td><td class="text-end">{{ $w['hours'] }} h</td></tr>@endforeach
  </tbody></table></div>
</div>
@endsection
