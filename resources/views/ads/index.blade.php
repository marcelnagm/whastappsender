@extends('layouts.app-master')

@section('template_title', __('Ad leads'))

@section('content')
<div class="container py-4" style="max-width:980px">
  <h4 class="mb-1"><i class="bi bi-badge-ad me-1"></i> {{ __('Ad leads') }}</h4>
  <p class="text-muted small">{{ __('Leads from Meta and Google Ads forms enter the CRM as contacts and deals; sales go back to the ad platforms.') }}</p>
  @include('layouts.partials.messages')
  <div class="card p-3 mb-3 small">
    <div><b>Meta</b> — {{ __('Webhook URL') }}: <code class="text-break">{{ $ads['meta_webhook_url'] }}</code></div>
    <div>{{ __('Verify token') }}: <code>{{ $ads['meta_verify_token'] }}</code></div>
    <div class="mt-2"><b>Google Ads</b> — {{ __('Webhook URL') }}: <code class="text-break">{{ $ads['google_webhook_url'] }}</code></div>
    <div>{{ __('Key') }}: <code>{{ $ads['google_key'] }}</code></div>
  </div>
  <form method="POST" action="{{ route('ads.update') }}" class="card p-3 mb-3" autocomplete="off">@csrf @method('PUT')
    <div class="row g-2">
      @foreach (['meta_app_secret' => 'App Secret', 'meta_page_token' => 'Page Access Token', 'meta_capi_token' => 'Conversions API Token'] as $field => $label)
        <div class="col-md-4"><input type="password" name="{{ $field }}" class="form-control" autocomplete="new-password" placeholder="{{ $label }}{{ $ads[$field . '_set'] ? ' ✓' : '' }}"></div>
      @endforeach
      <div class="col-md-4"><input name="meta_pixel_id" class="form-control" value="{{ $ads['meta_pixel_id'] }}" placeholder="Pixel / Dataset ID"></div>
    </div>
    <div class="form-check mt-2"><input class="form-check-input" type="checkbox" name="grant_consent" value="1" id="gc" @checked($ads['grant_consent'])><label class="form-check-label" for="gc">{{ __('My lead forms ask for marketing consent') }}</label></div>
    <div class="form-check"><input class="form-check-input" type="checkbox" name="send_conversions" value="1" id="sc" @checked($ads['send_conversions'])><label class="form-check-label" for="sc">{{ __('Report won deals to Meta') }}</label></div>
    <div class="d-flex gap-2 mt-2"><button class="btn btn-primary">{{ __('Save') }}</button><a class="btn btn-outline-secondary" href="{{ route('ads.google-csv') }}">{{ __('Download Google conversions (CSV)') }}</a></div>
  </form>
  <div class="card"><div class="table-responsive"><table class="table mb-0">
    <thead><tr><th>{{ __('Date') }}</th><th>{{ __('Source') }}</th><th>{{ __('Contact') }}</th><th>{{ __('Deal') }}</th><th>{{ __('Conversion') }}</th></tr></thead>
    <tbody>
    @forelse ($leads as $l)
      <tr><td>{{ $l->created_at?->format('d/m H:i') }}</td><td>{{ $l->provider === 'meta' ? 'Meta' : 'Google' }}{{ $l->test ? ' (test)' : '' }}</td><td>{{ $l->contact_id ? '#' . $l->contact_id : '—' }}</td><td>{{ $l->deal_id ? '#' . $l->deal_id : '—' }}</td><td title="{{ $l->conversion_error }}">{{ $l->conversion_status ?: '—' }}</td></tr>
    @empty
      <tr><td colspan="5" class="text-center text-muted py-4">{{ __('No leads yet.') }}</td></tr>
    @endforelse
    </tbody></table></div></div>
</div>
@endsection
