@extends('layouts.app-master')

@section('template_title', __('Stock'))

@section('content')
<div class="container py-4" style="max-width:980px">
  <h4 class="mb-1"><i class="bi bi-boxes me-1"></i> {{ __('Stock') }}</h4>
  <p class="text-muted small">{{ __("Products with a stock quantity. Won deals take their items out automatically.") }}</p>
  @include('layouts.partials.messages')
  <div class="card"><div class="table-responsive"><table class="table align-middle mb-0"><tbody>
    @forelse ($products as $p)
      <tr @class(['table-warning' => $p['low']])><td>{{ $p['name'] }} <span class="text-muted small">{{ $p['sku'] }}</span></td><td class="fw-bold">{{ $p['stock'] + 0 }}</td>
        <td><form method="POST" action="{{ route('stock.adjust', $p['id']) }}" class="d-flex gap-1">@csrf
          <input type="number" step="0.01" name="qty" class="form-control form-control-sm" style="width:90px" placeholder="+/-">
          <input type="number" step="0.01" min="0" name="min_stock" class="form-control form-control-sm" style="width:90px" value="{{ $p['min_stock'] }}" placeholder="min">
          <button class="btn btn-sm btn-outline-primary">{{ __('Save') }}</button></form></td></tr>
    @empty
      <tr><td class="text-center text-muted py-4">{{ __('Fill in the stock of a product to control it here.') }}</td></tr>
    @endforelse
  </tbody></table></div></div>
</div>
@endsection
