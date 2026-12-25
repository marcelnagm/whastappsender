@extends('layouts.app-master')

@section('template_title', __('CRM suggestions'))

@section('content')
<div class="container py-4" style="max-width:980px">
  <h4 class="mb-1"><i class="bi bi-magic me-1"></i> {{ __('CRM suggestions') }}</h4>
  <p class="text-muted small">{{ __('The AI reads a conversation and proposes what to update. Nothing changes until you apply it.') }}</p>
  @include('layouts.partials.messages')
  <form method="POST" action="{{ route('crm-suggestions.store') }}" class="row g-2 mb-3">@csrf
    <div class="col-md-9"><select name="chat_id" class="form-select" required>@foreach ($chats as $c)<option value="{{ $c->id }}">{{ $c->contact?->name ?: $c->name ?: '#' . $c->id }}</option>@endforeach</select></div>
    <div class="col-md-3"><button class="btn btn-primary w-100">{{ __('Read conversation') }}</button></div>
  </form>
  @forelse ($rows as $row)
    <form method="POST" action="{{ route('crm-suggestions.decide', $row['model']->id) }}" class="card p-3 mb-2">@csrf
      <strong class="mb-2">{{ $row['chat']?->contact?->name ?: $row['chat']?->name ?: '#' . $row['model']->chat_id }}</strong>
      @foreach ($row['items'] as $i)
        <div class="form-check">
          <input class="form-check-input" type="checkbox" name="fields[]" value="{{ $i['key'] }}" id="s{{ $row['model']->id }}_{{ $loop->index }}" checked>
          <label class="form-check-label" for="s{{ $row['model']->id }}_{{ $loop->index }}">{{ $i['label'] }}: @if ($i['current'] !== null)<del class="text-muted">{{ $i['current'] }}</del> → @endif<b>{{ $i['proposed'] }}</b></label>
        </div>
      @endforeach
      <div class="d-flex gap-2 mt-2">
        <button class="btn btn-sm btn-success" name="action" value="apply">{{ __('Apply selected') }}</button>
        <button class="btn btn-sm btn-outline-danger" name="action" value="reject">{{ __('Discard') }}</button>
      </div>
    </form>
  @empty
    <p class="text-center text-muted py-4">{{ __('No suggestions waiting.') }}</p>
  @endforelse
</div>
@endsection
