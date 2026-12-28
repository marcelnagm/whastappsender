@extends('layouts.app-master')

@section('template_title', __('Purchasing'))

@section('content')
<div class="container py-4" style="max-width:980px">
  <h4 class="mb-1"><i class="bi bi-truck me-1"></i> {{ __('Purchasing') }}</h4>
  <p class="text-muted small">{{ __("Suppliers and purchase orders. Receiving an order adds to the stock.") }}</p>
  @include('layouts.partials.messages')
  <form method="POST" action="{{ route('purchasing.suppliers') }}" class="card p-2 mb-3 d-flex flex-row flex-wrap gap-2">@csrf
    <input name="name" class="form-control w-auto" required placeholder="{{ __('Supplier') }}"><input type="email" name="email" class="form-control w-auto" placeholder="E-mail"><input name="phone" class="form-control w-auto" placeholder="{{ __('Phone') }}">
    <button class="btn btn-outline-primary">{{ __('Add') }}</button>
  </form>
  @if ($report['suppliers'])
  <form method="POST" action="{{ route('purchasing.orders') }}" class="card p-3 mb-3">@csrf
    <div class="row g-2"><div class="col-md-3"><select name="supplier_id" class="form-select">@foreach ($report['suppliers'] as $s)<option value="{{ $s['id'] }}">{{ $s['name'] }}</option>@endforeach</select></div>
    <div class="col-md-4"><select name="product_id" class="form-select">@foreach ($products as $p)<option value="{{ $p->id }}">{{ $p->name }}</option>@endforeach</select></div>
    <div class="col-md-2"><input type="number" step="0.01" min="0.01" name="qty" class="form-control" required placeholder="{{ __('Quantity') }}"></div>
    <div class="col-md-2"><input type="number" step="0.01" min="0" name="cost" class="form-control" placeholder="{{ __('Unit cost') }}"></div>
    <div class="col-md-1"><button class="btn btn-primary">{{ __('Save') }}</button></div></div>
  </form>
  @endif
  <div class="card"><div class="table-responsive"><table class="table align-middle mb-0"><tbody>
    @foreach ($report['orders'] as $o)
      <tr><td>#{{ $o['id'] }} {{ $o['supplier'] }}<div class="small text-muted">@foreach ($o['items'] as $i){{ $i['qty'] + 0 }} × {{ $i['name'] }} @endforeach</div></td><td>{{ number_format($o['total'], 2) }}</td><td>{{ __(ucfirst($o['status'])) }}</td>
        <td class="text-end text-nowrap">@if ($o['status'] === 'open')
          <form method="POST" action="{{ route('purchasing.receive', $o['id']) }}" class="d-inline">@csrf<button class="btn btn-sm btn-success">{{ __('Receive') }}</button></form>
          <form method="POST" action="{{ route('purchasing.cancel', $o['id']) }}" class="d-inline">@csrf<button class="btn btn-sm btn-outline-danger">{{ __('Cancel') }}</button></form>@endif</td></tr>
    @endforeach
  </tbody></table></div></div>
</div>
@endsection
