@extends('layouts.app-master')

@section('template_title', __('Deal'))

@section('content')
<div class="container py-4" style="max-width:980px">
  <h4 class="mb-1"><i class="bi bi-briefcase me-1"></i> {{ __('Deal') }}</h4>
  <p class="text-muted small">{{ __("Internal comments and the page shared with the buyer.") }}</p>
  @include('layouts.partials.messages')
  <h5>{{ $deal->title }}</h5>
  <div class="card p-3 mb-3">
    @foreach ($comments as $c)<div class="mb-2"><b>{{ $c['author'] }}</b> <span class="small text-muted">{{ \Illuminate\Support\Carbon::parse($c['created_at'])->format('d/m H:i') }}</span><div style="white-space:pre-line">{{ $c['body'] }}</div></div>@endforeach
    <form method="POST" action="{{ route('deals.comments.store', $deal->id) }}">@csrf
      <textarea name="body" rows="2" class="form-control mb-2" required maxlength="4000" placeholder="{{ __('Comment (use @name to notify)') }}"></textarea>
      <button class="btn btn-primary btn-sm">{{ __('Send') }}</button></form>
  </div>
  @teamcan('deals')
  <form method="POST" action="{{ route('deals.room.save', $deal->id) }}" class="card p-3">@csrf @method('PUT')
    <b>{{ __('Deal room') }}</b>
    @if ($room)<div class="small text-break"><a href="{{ $room['url'] }}" target="_blank">{{ $room['url'] }}</a> · 👁 {{ $room['views'] }}</div>@endif
    <textarea name="message" rows="3" class="form-control my-2" placeholder="{{ __('Message') }}">{{ $room['message'] ?? '' }}</textarea>
    <textarea name="steps" rows="4" class="form-control mb-2" placeholder="{{ __('One step per line. Add | you for the buyer') }}">@foreach ($room['steps'] ?? [] as $st){{ $st['title'] }}{{ $st['owner'] === 'you' ? ' | you' : '' }}
@endforeach</textarea>
    @foreach ($documents as $d)<label class="small d-block"><input type="checkbox" name="document_ids[]" value="{{ $d->id }}" @checked(in_array($d->name, array_column($room['documents'] ?? [], 'name'), true))> {{ $d->name }}</label>@endforeach
    <label class="small"><input type="checkbox" name="active" value="1" @checked($room['active'] ?? true)> {{ __('Online') }}</label>
    <div><button class="btn btn-primary btn-sm mt-2">{{ __('Save') }}</button></div>
  </form>
  @endteamcan
</div>
@endsection
