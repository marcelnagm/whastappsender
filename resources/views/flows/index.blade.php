@extends('layouts.app-master')

@section('template_title', __('Chatbot flows'))

@section('content')
<div class="container py-4" style="max-width:900px">
  <div class="d-flex justify-content-between align-items-center mb-2">
    <h4 class="mb-0"><i class="bi bi-bezier2 me-1"></i> {{ __('Chatbot flows') }}</h4>
    <a href="{{ route('flows.new') }}" class="btn btn-primary btn-sm">{{ __('New flow') }}</a>
  </div>
  <p class="text-muted small">{{ __('Build conversations without code with blocks: message, question, condition, tag, deal, AI answer and handoff to a person. A flow starts by a keyword or on the first message, and the AI agent waits while it runs.') }}</p>
  @include('layouts.partials.messages')
  <div class="list-group">
    @forelse ($flows as $f)
      <a href="{{ route('flows.edit', $f->id) }}" class="list-group-item list-group-item-action d-flex justify-content-between">
        <span>{{ $f->name }} <span class="text-muted small">· {{ count($f->nodes ?? []) }} {{ __('blocks') }}</span></span>
        <span class="badge {{ $f->active ? 'bg-success' : 'bg-secondary' }}">{{ $f->active ? __('On') : __('Off') }}</span>
      </a>
    @empty
      <div class="text-muted small p-3">{{ __('No flows yet.') }}</div>
    @endforelse
  </div>
</div>
@endsection
