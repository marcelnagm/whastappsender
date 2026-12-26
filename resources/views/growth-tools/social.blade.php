@extends('layouts.app-master')

@section('template_title', __('Social posts'))

@section('content')
<div class="container py-4" style="max-width:980px">
  <h4 class="mb-1"><i class="bi bi-share me-1"></i> {{ __('Social posts') }}</h4>
  <p class="text-muted small">{{ __('Schedule posts for your Facebook Page and Instagram and follow likes and comments.') }}</p>
  @include('layouts.partials.messages')
  @if ($accounts->isEmpty())
    <div class="alert alert-warning">{{ __('Choose a connected Facebook Page or Instagram account.') }}</div>
  @else
    <form method="POST" action="{{ route('social.store') }}" class="card p-3 mb-3">@csrf
      <div class="row g-2">
        <div class="col-md-6"><select name="instance_id" class="form-select">@foreach ($accounts as $a)<option value="{{ $a->id }}">{{ ucfirst($a->channel) }} — {{ $a->name }}</option>@endforeach</select></div>
        <div class="col-md-6"><input type="datetime-local" name="scheduled_at" class="form-control"></div>
        <div class="col-12"><textarea name="text" rows="4" class="form-control" required maxlength="2200" placeholder="{{ __('Message') }}"></textarea></div>
        <div class="col-md-6"><input type="url" name="image_url" class="form-control" placeholder="{{ __('Image address (https)') }}"></div>
        <div class="col-md-6"><input type="url" name="link" class="form-control" placeholder="Link (Facebook)"></div>
      </div>
      <div class="mt-2"><button class="btn btn-primary">{{ __('Schedule') }}</button></div>
    </form>
  @endif
  <div class="card"><div class="table-responsive"><table class="table align-middle mb-0"><tbody>
    @forelse ($posts as $p)
      <tr><td>{{ \Illuminate\Support\Str::limit($p->text, 90) }}<div class="small text-muted">{{ $p->scheduled_at?->format('d/m H:i') }} · {{ __(ucfirst($p->status)) }} {{ $p->error }}</div></td>
        <td class="text-nowrap">👍 {{ $p->likes ?? '—' }} 💬 {{ $p->comments ?? '—' }}</td>
        <td class="text-end">@if ($p->status === 'scheduled')<form method="POST" action="{{ route('social.cancel', $p->id) }}">@csrf<button class="btn btn-sm btn-outline-danger">{{ __('Cancel') }}</button></form>@endif</td></tr>
    @empty
      <tr><td class="text-center text-muted py-4">{{ __('No posts yet.') }}</td></tr>
    @endforelse
    </tbody></table></div></div>
</div>
@endsection
