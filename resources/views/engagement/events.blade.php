@extends('layouts.app-master')

@section('template_title', __('Events'))

@section('content')
<div class="container py-4" style="max-width:980px">
  <h4 class="mb-1"><i class="bi bi-calendar-event me-1"></i> {{ __('Events') }}</h4>
  <p class="text-muted small">{{ __("Events and webinars with a public sign-up page and attendance list.") }}</p>
  @include('layouts.partials.messages')
  <form method="POST" action="{{ route('events.store') }}" class="card p-3 mb-3">@csrf
    <div class="row g-2"><div class="col-md-6"><input name="name" class="form-control" required maxlength="160" placeholder="{{ __('Name') }}"></div>
    <div class="col-md-4"><input type="datetime-local" name="starts_at" class="form-control" required></div>
    <div class="col-md-2"><input type="number" min="1" name="capacity" class="form-control" placeholder="{{ __('Seats') }}"></div>
    <div class="col-12"><input name="location" class="form-control" maxlength="255" placeholder="{{ __('Place or link') }}"></div>
    <div class="col-12"><textarea name="description" rows="2" class="form-control" placeholder="{{ __('Description') }}"></textarea></div></div>
    <div><button class="btn btn-primary btn-sm mt-2">{{ __('Save') }}</button></div>
  </form>
  @foreach ($events as $e)
    <details class="card p-2 mb-2"><summary>{{ $e['name'] }} <span class="badge bg-secondary">{{ count($e['registrations']) }}{{ $e['capacity'] ? '/' . $e['capacity'] : '' }}</span></summary>
      <div class="small text-break"><a href="{{ $e['url'] }}" target="_blank">{{ $e['url'] }}</a></div>
      @foreach ($e['registrations'] as $g)<form method="POST" action="{{ route('events.attend', $g['id']) }}">@csrf<button class="btn btn-link btn-sm text-decoration-none">{{ $g['attended'] ? '✅' : '⬜' }} {{ $g['name'] }} <span class="text-muted">{{ $g['email'] }}</span></button></form>@endforeach
    </details>
  @endforeach
</div>
@endsection
