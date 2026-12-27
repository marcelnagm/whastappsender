@extends('layouts.app-master')

@section('template_title', __('Surveys'))

@section('content')
<div class="container py-4" style="max-width:980px">
  <h4 class="mb-1"><i class="bi bi-ui-checks me-1"></i> {{ __('Surveys') }}</h4>
  <p class="text-muted small">{{ __("Ask your customers anything with a public link.") }}</p>
  @include('layouts.partials.messages')
  <form method="POST" action="{{ route('surveys.store') }}" class="card p-3 mb-3">@csrf
    <input name="title" class="form-control mb-2" required maxlength="160" placeholder="{{ __('Title') }}">
    <textarea name="questions" rows="4" class="form-control mb-2" required placeholder="{{ __('One question per line. Add | rating, or | A; B; C') }}"></textarea>
    <div><button class="btn btn-primary btn-sm">{{ __('Save') }}</button></div>
  </form>
  @foreach ($surveys as $s)
    <details class="card p-2 mb-2"><summary>{{ $s['title'] }} <span class="badge bg-secondary">{{ $s['responses'] }}</span></summary>
      <div class="small text-break"><a href="{{ $s['url'] }}" target="_blank">{{ $s['url'] }}</a></div>
      @foreach ($s['results'] as $q)<div class="mt-2"><b>{{ $q['question'] }}</b> {{ $q['average'] }}
        @foreach ((array) $q['counts'] as $o => $n)<span class="badge bg-light text-dark">{{ $o }}: {{ $n }}</span>@endforeach
        @foreach ((array) $q['latest'] as $t)<div class="small text-muted">{{ $t }}</div>@endforeach</div>@endforeach
    </details>
  @endforeach
</div>
@endsection
