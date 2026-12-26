@extends('layouts.app-master')

@section('template_title', __('Website visitors'))

@section('content')
<div class="container py-4" style="max-width:980px">
  <h4 class="mb-1"><i class="bi bi-globe me-1"></i> {{ __('Website visitors') }}</h4>
  <p class="text-muted small">{{ __('See who came back to your website and which pages they read. Tell your visitors about it in your cookie notice.') }}</p>
  @include('layouts.partials.messages')
  <form method="POST" action="{{ route('visitors.update') }}" class="card p-3 mb-3">@csrf @method('PUT')
    <div class="row g-2"><div class="col-md-8"><input name="domain" class="form-control" value="{{ $tracker['domain'] }}" placeholder="example.com"></div>
      <div class="col-md-4 d-flex align-items-center gap-3"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="enabled" value="1" id="on" @checked($tracker['enabled'])><label class="form-check-label" for="on">{{ __('Online') }}</label></div><button class="btn btn-primary btn-sm">{{ __('Save') }}</button></div></div>
    <div class="small mt-2">{{ __('Paste this code on your website') }}: <code class="text-break">{{ $tracker['snippet'] }}</code></div>
  </form>
  @if ($views !== null)
    <div class="card p-3 mb-3 small">@foreach ($views as $p)<div class="text-break">{{ \Illuminate\Support\Carbon::parse($p['created_at'])->format('d/m H:i') }} — {{ $p['title'] }} <span class="text-muted">{{ $p['url'] }}</span></div>@endforeach</div>
  @endif
  <div class="card"><div class="table-responsive"><table class="table mb-0">
    <thead><tr><th>{{ __('Contact') }}</th><th>{{ __('Visits') }}</th><th>{{ __('Pages') }}</th><th>{{ __('Last page') }}</th></tr></thead><tbody>
    @forelse ($visitors as $v)
      <tr><td><a href="{{ route('visitors.index', ['visitor' => $v['id']]) }}">{{ $v['contact'] ?: __('Anonymous') . ' #' . $v['id'] }}</a></td><td>{{ $v['visits'] }}</td><td>{{ $v['pageviews'] }}</td><td class="text-break small">{{ $v['last_page'] }}</td></tr>
    @empty
      <tr><td colspan="4" class="text-center text-muted py-4">{{ __('No visitors yet.') }}</td></tr>
    @endforelse
    </tbody></table></div></div>
</div>
@endsection
