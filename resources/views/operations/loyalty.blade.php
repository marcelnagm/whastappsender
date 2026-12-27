@extends('layouts.app-master')

@section('template_title', __('Loyalty points'))

@section('content')
<div class="container py-4" style="max-width:980px">
  <h4 class="mb-1"><i class="bi bi-star me-1"></i> {{ __('Loyalty points') }}</h4>
  <p class="text-muted small">{{ __("Customers earn points when a deal is won and you redeem them for rewards.") }}</p>
  @include('layouts.partials.messages')
  @php($s = $report['settings'])
  @teamcan('automations')
  <form method="POST" action="{{ route('loyalty.update') }}" class="card p-3 mb-3">@csrf @method('PUT')
    <div class="row g-2 align-items-end">
      <div class="col-md-3"><label class="small">{{ __('Points per currency unit') }}</label><input type="number" step="0.0001" min="0" name="points_per_unit" class="form-control" value="{{ $s['points_per_unit'] }}"></div>
      <div class="col-md-5"><label class="small">{{ __('Reward') }}</label><input name="reward" class="form-control" maxlength="200" value="{{ $s['reward'] }}"></div>
      <div class="col-md-4 d-flex gap-3 align-items-center"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="enabled" value="1" id="on" @checked($s['enabled'])><label class="form-check-label" for="on">{{ __('Online') }}</label></div><button class="btn btn-primary btn-sm">{{ __('Save') }}</button></div>
    </div>
  </form>
  @endteamcan
  <form method="POST" action="{{ route('loyalty.redeem') }}" class="card p-3 mb-3">@csrf
    <div class="row g-2"><div class="col-md-5"><input name="contact" class="form-control" required placeholder="{{ __('Contact phone or e-mail') }}"></div>
    <div class="col-md-3"><input type="number" min="1" name="points" class="form-control" required placeholder="{{ __('Points') }}"></div>
    <div class="col-md-4"><button class="btn btn-outline-primary">{{ __('Redeem') }}</button></div></div>
  </form>
  <div class="card"><table class="table mb-0"><tbody>@foreach ($report['balances'] as $b)<tr><td>{{ $b['contact'] }}</td><td class="text-end fw-bold">{{ $b['points'] }}</td></tr>@endforeach</tbody></table></div>
</div>
@endsection
