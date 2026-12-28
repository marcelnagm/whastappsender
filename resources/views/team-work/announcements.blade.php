@extends('layouts.app-master')

@section('template_title', __('Announcements'))

@section('content')
<div class="container py-4" style="max-width:980px">
  <h4 class="mb-1"><i class="bi bi-megaphone me-1"></i> {{ __('Announcements') }}</h4>
  <p class="text-muted small">{{ __("Notices to the team, showing who has read them.") }}</p>
  @include('layouts.partials.messages')
  @teamcan('team')
  <form method="POST" action="{{ route('announcements.store') }}" class="card p-3 mb-3">@csrf
    <input name="title" class="form-control mb-2" required maxlength="160" placeholder="{{ __('Title') }}"><textarea name="body" rows="3" class="form-control mb-2" required></textarea>
    <div><button class="btn btn-primary btn-sm">{{ __('Publish') }}</button></div>
  </form>
  @endteamcan
  @foreach ($announcements as $a)
    <div class="card p-3 mb-2 {{ $a['read'] ? '' : 'border-primary' }}"><b>{{ $a['title'] }}</b><div style="white-space:pre-line">{{ $a['body'] }}</div>
      <div class="small text-muted">👁 {{ implode(', ', $a['read_by']) }}</div>
      <div class="d-flex gap-2">@unless ($a['read'])<form method="POST" action="{{ route('announcements.read', $a['id']) }}">@csrf<button class="btn btn-sm btn-outline-primary">{{ __('Mark as read') }}</button></form>@endunless
      @teamcan('team')<form method="POST" action="{{ route('announcements.destroy', $a['id']) }}">@csrf @method('DELETE')<button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button></form>@endteamcan</div>
    </div>
  @endforeach
</div>
@endsection
