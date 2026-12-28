@extends('layouts.app-master')

@section('template_title', __('Meeting polls'))

@section('content')
<div class="container py-4" style="max-width:980px">
  <h4 class="mb-1"><i class="bi bi-calendar2-week me-1"></i> {{ __('Meeting polls') }}</h4>
  <p class="text-muted small">{{ __("Propose times and let people mark the ones they can make.") }}</p>
  @include('layouts.partials.messages')
  <form method="POST" action="{{ route('polls.store') }}" class="card p-3 mb-3">@csrf
    <input name="title" class="form-control mb-2" required maxlength="160" placeholder="{{ __('Title') }}">
    <div class="row g-2">@for ($i = 0; $i < 4; $i++)<div class="col-md-3"><input type="datetime-local" name="options[]" class="form-control" @if ($i < 2) required @endif></div>@endfor</div>
    <div><button class="btn btn-primary btn-sm mt-2">{{ __('Save') }}</button></div>
  </form>
  @foreach ($polls as $p)
    <div class="card p-3 mb-2"><b>{{ $p['title'] }}</b><div class="small text-break"><a href="{{ $p['url'] }}" target="_blank">{{ $p['url'] }}</a></div>
      @foreach ($p['options'] as $o)
        <form method="POST" action="{{ route('polls.choose', $p['id']) }}" class="d-flex gap-2 align-items-center mt-1">@csrf<input type="hidden" name="option" value="{{ $o['index'] }}">
          <span class="{{ $p['chosen'] === $o['at'] ? 'fw-bold text-success' : '' }}">{{ $o['at'] }} ({{ count($o['names']) }})</span> <span class="small text-muted">{{ implode(', ', $o['names']) }}</span>
          <button class="btn btn-sm btn-outline-success ms-auto">{{ __('Choose') }}</button></form>
      @endforeach
    </div>
  @endforeach
</div>
@endsection
