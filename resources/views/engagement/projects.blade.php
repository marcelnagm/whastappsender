@extends('layouts.app-master')

@section('template_title', __('Projects'))

@section('content')
<div class="container py-4" style="max-width:980px">
  <h4 class="mb-1"><i class="bi bi-diagram-3 me-1"></i> {{ __('Projects') }}</h4>
  <p class="text-muted small">{{ __("Onboarding and delivery checklists that become tasks, also when a deal is won.") }}</p>
  @include('layouts.partials.messages')
  @teamcan('automations')
  <form method="POST" action="{{ route('projects.templates.store') }}" class="card p-3 mb-3">@csrf
    <input name="name" class="form-control mb-2" required maxlength="120" placeholder="{{ __('Template name') }}">
    <textarea name="steps" rows="4" class="form-control mb-2" required placeholder="{{ __('One step per line: title | days after the start') }}"></textarea>
    <label class="small"><input type="checkbox" name="auto_on_won" value="1"> {{ __('Start when a deal is won') }}</label>
    <div><button class="btn btn-primary btn-sm mt-2">{{ __('Save') }}</button></div>
  </form>
  @endteamcan
  @if ($report['templates'])
    <form method="POST" action="{{ route('projects.store') }}" class="d-flex gap-2 mb-3">@csrf
      <select name="template_id" class="form-select">@foreach ($report['templates'] as $t)<option value="{{ $t['id'] }}">{{ $t['name'] }}</option>@endforeach</select>
      <input name="contact" class="form-control" placeholder="{{ __('Contact phone or e-mail') }}"><button class="btn btn-success">{{ __('Start') }}</button>
    </form>
  @endif
  @foreach ($report['projects'] as $p)
    <details class="card p-2 mb-2"><summary>{{ $p['name'] }} <span class="badge bg-secondary">{{ $p['done'] }}/{{ $p['total'] }}</span></summary>
      @foreach ($p['tasks'] as $t)<form method="POST" action="{{ route('projects.steps.toggle', $t['id']) }}">@csrf<button class="btn btn-link btn-sm text-start text-decoration-none">{{ $t['done'] ? '✅' : '⬜' }} {{ $t['title'] }} <span class="text-muted">{{ $t['due_at'] }}</span></button></form>@endforeach
    </details>
  @endforeach
</div>
@endsection
