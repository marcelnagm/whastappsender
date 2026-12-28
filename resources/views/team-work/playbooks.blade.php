@extends('layouts.app-master')

@section('template_title', __('Playbooks'))

@section('content')
<div class="container py-4" style="max-width:980px">
  <h4 class="mb-1"><i class="bi bi-journal-check me-1"></i> {{ __('Playbooks') }}</h4>
  <p class="text-muted small">{{ __("What to say and do at each stage and against each competitor.") }}</p>
  @include('layouts.partials.messages')
  @teamcan('automations')
  <form method="POST" action="{{ route('playbooks.store') }}" class="card p-3 mb-3">@csrf
    <div class="row g-2"><div class="col-md-5"><input name="title" class="form-control" required maxlength="160" placeholder="{{ __('Title') }}"></div>
    <div class="col-md-4"><select name="stage_id" class="form-select"><option value="">{{ __('Any stage') }}</option>@foreach ($stages as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach</select></div>
    <div class="col-md-3"><input name="competitor" class="form-control" maxlength="80" placeholder="{{ __('Competitor') }}"></div>
    <div class="col-12"><textarea name="content" rows="4" class="form-control" required></textarea></div></div>
    <div><button class="btn btn-primary btn-sm mt-2">{{ __('Save') }}</button></div>
  </form>
  @endteamcan
  @foreach ($playbooks as $p)
    <details class="card p-2 mb-2"><summary>{{ $p['title'] }} <span class="text-muted small">{{ optional($stages->firstWhere('id', $p['stage_id']))->name }} {{ $p['competitor'] }}</span></summary>
      <div class="mt-1" style="white-space:pre-line">{{ $p['content'] }}</div>
      @teamcan('automations')<form method="POST" action="{{ route('playbooks.destroy', $p['id']) }}">@csrf @method('DELETE')<button class="btn btn-sm btn-outline-danger mt-1"><i class="bi bi-trash"></i></button></form>@endteamcan
    </details>
  @endforeach
</div>
@endsection
