@extends('layouts.app-master')

@section('template_title', __('E-mail marketing'))

@section('content')
<div class="container py-4" style="max-width:980px">
  <h4 class="mb-1"><i class="bi bi-envelope-paper me-1"></i> {{ __('E-mail marketing') }}</h4>
  <p class="text-muted small">{{ __('Only contacts with recorded consent receive the e-mail. Every message has an unsubscribe link.') }}</p>
  @include('layouts.partials.messages')
  @if ($mailboxes->isEmpty())
    <div class="alert alert-warning">{{ __('Connect an e-mail account first.') }}</div>
  @else
    <form method="POST" action="{{ route('email-campaigns.store') }}" class="card p-3 mb-3">@csrf
      <div class="row g-2">
        <div class="col-md-6"><input name="name" class="form-control" required maxlength="120" placeholder="{{ __('Name') }}"></div>
        <div class="col-md-6"><select name="instance_id" class="form-select">@foreach ($mailboxes as $b)<option value="{{ $b->id }}">{{ $b->email_address }}</option>@endforeach</select></div>
        <div class="col-md-8"><input name="subject" class="form-control" required maxlength="180" placeholder="{{ __('Subject') }}"></div>
        <div class="col-md-4"><select name="segment_id" class="form-select"><option value="">{{ __('Everyone with consent') }}</option>@foreach ($segments as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach</select></div>
        <div class="col-12"><textarea name="body" rows="6" class="form-control" required maxlength="20000" placeholder="{{ __('Message') }}"></textarea></div>
      </div>
      <div class="mt-2"><button class="btn btn-primary">{{ __('Save draft') }}</button></div>
    </form>
  @endif
  <div class="card"><div class="table-responsive"><table class="table align-middle mb-0">
    <thead><tr><th>{{ __('Name') }}</th><th>{{ __('Status') }}</th><th>{{ __('Sent') }}</th><th>{{ __('Opened') }}</th><th>{{ __('Clicked') }}</th><th>{{ __('Unsubscribed') }}</th><th></th></tr></thead>
    <tbody>
    @forelse ($campaigns as $c)
      <tr><td>{{ $c['name'] }}<div class="small text-muted">{{ $c['subject'] }}</div></td><td>{{ __(ucfirst($c['status'])) }}</td><td>{{ $c['sent'] }}/{{ $c['recipients'] }}</td><td>{{ $c['opened'] }}</td><td>{{ $c['clicked'] }}</td><td>{{ $c['unsubscribed'] }}</td>
        <td class="text-end">
          @if ($c['status'] === 'draft')<form method="POST" action="{{ route('email-campaigns.send', $c['id']) }}" class="d-inline">@csrf<button class="btn btn-sm btn-success" onclick="return confirm('{{ __('Send now?') }}')">{{ __('Send') }}</button></form>@endif
          @if (in_array($c['status'], ['draft', 'sending'], true))<form method="POST" action="{{ route('email-campaigns.cancel', $c['id']) }}" class="d-inline">@csrf<button class="btn btn-sm btn-outline-danger">{{ __('Cancel') }}</button></form>@endif
        </td></tr>
    @empty
      <tr><td colspan="7" class="text-center text-muted py-4">{{ __('No campaigns yet.') }}</td></tr>
    @endforelse
    </tbody></table></div></div>
</div>
@endsection
