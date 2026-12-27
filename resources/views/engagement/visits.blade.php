@extends('layouts.app-master')

@section('template_title', __('Visits'))

@section('content')
<div class="container py-4" style="max-width:980px">
  <h4 class="mb-1"><i class="bi bi-geo-alt me-1"></i> {{ __('Visits') }}</h4>
  <p class="text-muted small">{{ __("Plan visits to customers and check in when you arrive.") }}</p>
  @include('layouts.partials.messages')
  <form method="POST" action="{{ route('visits.store') }}" class="card p-3 mb-3">@csrf
    <div class="row g-2"><div class="col-md-4"><input name="contact" class="form-control" required placeholder="{{ __('Contact phone or e-mail') }}"></div>
    <div class="col-md-3"><input type="datetime-local" name="planned_at" class="form-control" required></div>
    <div class="col-md-4"><input name="notes" class="form-control" maxlength="1000" placeholder="{{ __('Note') }}"></div>
    <div class="col-md-1"><button class="btn btn-primary">{{ __('Save') }}</button></div></div>
  </form>
  <div class="card"><div class="table-responsive"><table class="table align-middle mb-0"><tbody>
    @foreach ($visits as $v)
      <tr><td>{{ $v['contact'] }}<div class="small text-muted">{{ \Illuminate\Support\Carbon::parse($v['planned_at'])->format('d/m H:i') }} {{ $v['notes'] }}</div></td>
        <td class="text-end">
          @if (!$v['checked_in_at'])<form method="POST" action="{{ route('visits.checkin', $v['id']) }}" class="js-checkin">@csrf<input type="hidden" name="lat"><input type="hidden" name="lng"><button class="btn btn-sm btn-success">{{ __('Check in') }}</button></form>
          @elseif (!$v['checked_out_at'])<form method="POST" action="{{ route('visits.checkout', $v['id']) }}">@csrf<button class="btn btn-sm btn-outline-primary">{{ __('Check out') }}</button></form>
          @else ✅ @endif
          @if ($v['lat'] !== null)<a class="small" target="_blank" rel="noopener" href="https://www.openstreetmap.org/?mlat={{ $v['lat'] }}&mlon={{ $v['lng'] }}">{{ __('Map') }}</a>@endif
        </td></tr>
    @endforeach
  </tbody></table></div></div>
  <script>
    document.querySelectorAll('.js-checkin').forEach(f => f.addEventListener('submit', e => {
      if (!navigator.geolocation) return;
      e.preventDefault();
      navigator.geolocation.getCurrentPosition(p => { f.lat.value = p.coords.latitude; f.lng.value = p.coords.longitude; f.submit(); }, () => f.submit(), {timeout: 8000});
    }));
  </script>
</div>
@endsection
