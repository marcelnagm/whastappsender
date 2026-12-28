@extends('layouts.app-master')

@section('template_title', __('Work orders'))

@section('content')
<div class="container py-4" style="max-width:980px">
  <h4 class="mb-1"><i class="bi bi-tools me-1"></i> {{ __('Work orders') }}</h4>
  <p class="text-muted small">{{ __("Service orders for your customers, from opening to completion.") }}</p>
  @include('layouts.partials.messages')
  <form method="POST" action="{{ route('work-orders.store') }}" class="card p-3 mb-3">@csrf
    <div class="row g-2"><div class="col-md-4"><input name="contact" class="form-control" required placeholder="{{ __('Contact phone or e-mail') }}"></div>
    <div class="col-md-5"><input name="title" class="form-control" required maxlength="160" placeholder="{{ __('Title') }}"></div>
    <div class="col-md-3"><input type="datetime-local" name="scheduled_at" class="form-control"></div>
    <div class="col-12"><textarea name="description" rows="2" class="form-control" placeholder="{{ __('Description') }}"></textarea></div></div>
    <div><button class="btn btn-primary btn-sm mt-2">{{ __('Save') }}</button></div>
  </form>
  @foreach ($orders as $o)
    <details class="card p-2 mb-2"><summary>#{{ $o['id'] }} {{ $o['title'] }} — {{ $o['contact'] }} <span class="badge bg-secondary">{{ __(ucfirst($o['status'])) }}</span></summary>
      <form method="POST" action="{{ route('work-orders.update', $o['id']) }}" class="row g-2 mt-1">@csrf @method('PUT')
        <div class="col-md-3"><select name="status" class="form-select form-select-sm">@foreach (\App\Services\SalesOps\WorkOrders::STATUSES as $st)<option value="{{ $st }}" @selected($st === $o['status'])>{{ __(ucfirst($st)) }}</option>@endforeach</select></div>
        <div class="col-md-5"><input name="solution" class="form-control form-control-sm" maxlength="1000" value="{{ $o['solution'] }}" placeholder="{{ __('Solution') }}"></div>
        <div class="col-md-2"><input type="number" step="0.01" min="0" name="price" class="form-control form-control-sm" value="{{ $o['price'] }}"></div>
        <div class="col-md-2"><button class="btn btn-sm btn-outline-primary">{{ __('Save') }}</button></div>
      </form>
    </details>
  @endforeach
</div>
@endsection
