@extends('layouts.app-master')

@section('template_title', __('Data quality'))

@section('content')
<div class="container py-4" style="max-width:980px">
  <h4 class="mb-1"><i class="bi bi-clipboard-check me-1"></i> {{ __('Data quality') }}</h4>
  <p class="text-muted small">{{ __("What is missing or doubtful in your records.") }}</p>
  @include('layouts.partials.messages')
  @php($labels = \App\Services\Contacts\DataQuality::labels())
  @foreach ($report['checks'] as $c)
    <details class="card p-2 mb-2"><summary>{{ $labels[$c['key']] }} <span class="badge bg-{{ $c['count'] ? 'warning text-dark' : 'success' }}">{{ $c['count'] }}</span></summary>
      @foreach ($c['sample'] as $row)<div class="small">#{{ $row['id'] }} {{ $row['label'] }}</div>@endforeach
    </details>
  @endforeach
</div>
@endsection
