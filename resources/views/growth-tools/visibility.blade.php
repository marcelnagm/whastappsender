@extends('layouts.app-master')

@section('template_title', __('AI visibility'))

@section('content')
<div class="container py-4" style="max-width:980px">
  <h4 class="mb-1"><i class="bi bi-robot me-1"></i> {{ __('AI visibility') }}</h4>
  <p class="text-muted small">{{ __('Ask your AI agents the questions your customers ask and see whether your brand is named. Each check uses your AI credits.') }}</p>
  @include('layouts.partials.messages')
  @php($s = $report['settings'])
  <form method="POST" action="{{ route('ai-visibility.update') }}" class="card p-3 mb-3">@csrf @method('PUT')
    <input name="brand" class="form-control mb-2" required maxlength="80" value="{{ $s['brand'] ?? '' }}" placeholder="{{ __('Brand') }}">
    <textarea name="questions" rows="4" class="form-control mb-2" required placeholder="{{ __('Questions, one per line') }}">{{ implode("\n", $s['questions'] ?? []) }}</textarea>
    <textarea name="competitors" rows="3" class="form-control mb-2" placeholder="{{ __('Competitors, one per line') }}">{{ implode("\n", $s['competitors'] ?? []) }}</textarea>
    <div class="form-check"><input class="form-check-input" type="checkbox" name="weekly" value="1" id="wk" @checked($s['weekly'] ?? false)><label class="form-check-label" for="wk">{{ __('Check every week') }}</label></div>
    <div class="mt-2"><button class="btn btn-primary">{{ __('Save') }}</button></div>
  </form>
  @if ($s)
    <form method="POST" action="{{ route('ai-visibility.run') }}" class="mb-3">@csrf<button class="btn btn-success">{{ __('Check now') }}</button></form>
    <p>{{ __('Brand named in answers (30 days)') }}: <b>{{ $report['mention_rate_30d'] === null ? '—' : $report['mention_rate_30d'] . '%' }}</b></p>
    @foreach ($report['competitor_mentions_30d'] as $name => $n)<span class="badge bg-secondary me-1">{{ $name }}: {{ $n }}</span>@endforeach
    <div class="list-group mt-2">
      @foreach ($report['checks'] as $c)
        <details class="list-group-item"><summary>{{ $c['mentioned'] ? '✅' : '❌' }} {{ $c['question'] }} <span class="text-muted small">{{ $c['provider'] }}</span></summary><div class="small mt-1" style="white-space:pre-line">{{ $c['error'] ?: $c['answer'] }}</div></details>
      @endforeach
    </div>
  @endif
</div>
@endsection
