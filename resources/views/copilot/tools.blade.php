@extends('layouts.app-master')

@section('template_title', __('Copilot tools'))

@section('content')
<div class="container py-4" style="max-width:1040px">
  <h4 class="mb-1"><i class="bi bi-tools me-1"></i> {{ __('Copilot tools') }}</h4>
  <p class="text-muted small"><a href="{{ route('copilot.index') }}">&larr; {{ __('Sales copilot') }}</a> · {{ __('Everything here is also available through the API and the MCP tools.') }}</p>
  @include('layouts.partials.messages')

  <div class="card p-3 mb-3">
    <h6><i class="bi bi-chat-square-dots me-1"></i>{{ __('Ask your CRM') }}</h6>
    <p class="small text-muted">{{ __('Ask in plain language, for example: which deals are most likely to close? how many customers are waiting for an answer? Answers come from your own numbers; nothing is changed.') }}</p>
    <form method="POST" action="{{ route('copilot.tools.ask') }}" class="d-flex gap-2">
      @csrf
      <input name="question" maxlength="500" class="form-control" value="{{ old('question') }}" placeholder="{{ __('Your question') }}" required>
      <button class="btn btn-primary btn-sm">{{ __('Ask') }}</button>
    </form>
    @error('question')<div class="text-danger small mt-2">{{ $message }}</div>@enderror
    @if (session('ask_answer'))<div class="border rounded p-2 mt-2 small" style="white-space:pre-wrap">{{ session('ask_answer') }}</div>@endif
  </div>

  <div class="card p-3 mb-3">
    <h6><i class="bi bi-receipt me-1"></i>{{ __('Payment proofs to review') }}</h6>
    <p class="small text-muted">{{ __('The AI only reads the image and compares the amount with the deals of that customer. Check your bank statement before confirming: images can be edited or old.') }}</p>
    @forelse ($proofs as $p)
      <form method="POST" class="border-top pt-2 mt-2 small d-flex flex-wrap align-items-center gap-2">
        @csrf
        <a href="{{ route('chat.index', ['chat' => $p['chat_id']]) }}"><strong>{{ $p['customer'] }}</strong></a>
        <span>{{ number_format((float) $p['amount'], 2, ',', '.') }} {{ $p['currency'] }}</span>
        <span class="text-muted">{{ implode(' · ', array_filter([$p['paid_on'], $p['payer'], $p['bank'], $p['reference']])) }}</span>
        @if ($p['deal_title'])<span class="badge bg-success">{{ __('matches ":t"', ['t' => $p['deal_title']]) }}</span>@elseif ($p['match'] === 'multiple')<span class="badge bg-warning text-dark">{{ __('several deals match') }}</span>@else<span class="badge bg-secondary">{{ __('no deal matches') }}</span>@endif
        <span class="ms-auto">
          @if ($p['deal_id'])<button class="btn btn-sm btn-success" formaction="{{ route('copilot.tools.proof', $p['id']) }}" name="action" value="confirm">{{ __('Confirm payment') }}</button>@endif
          <button class="btn btn-sm btn-outline-secondary" formaction="{{ route('copilot.tools.proof', $p['id']) }}" name="action" value="dismiss">{{ __('Dismiss') }}</button>
        </span>
      </form>
    @empty <div class="text-muted small">{{ __('No payment proof waiting. Turn on proof reading in the copilot settings.') }}</div> @endforelse
  </div>

  <div class="card p-3 mb-3">
    <h6><i class="bi bi-telephone me-1"></i>{{ __('Call notes') }}</h6>
    <p class="small text-muted">{{ __('Paste a transcript or send a recording (needs an agent on Groq or OpenAI): you get the summary, decisions and action items. Tell the other person when you record a call.') }}</p>
    <form method="POST" action="{{ route('copilot.tools.call') }}" enctype="multipart/form-data">
      @csrf
      <input name="title" maxlength="160" class="form-control mb-2" value="{{ old('title') }}" placeholder="{{ __('Title (optional)') }}">
      <textarea name="transcript" class="form-control mb-2" rows="4" maxlength="100000" placeholder="{{ __('Transcript') }}">{{ old('transcript') }}</textarea>
      <input type="file" name="audio" accept="audio/*,.mp3,.m4a,.wav,.ogg,.webm,.flac" class="form-control mb-2">
      <div class="form-check mb-2"><input class="form-check-input" type="checkbox" name="create_tasks" value="1" id="cnT"><label class="form-check-label" for="cnT">{{ __('Create follow-up tasks from the action items that are ours') }}</label></div>
      @error('transcript')<div class="text-danger small mb-2">{{ $message }}</div>@enderror
      @error('audio')<div class="text-danger small mb-2">{{ $message }}</div>@enderror
      <button class="btn btn-primary btn-sm">{{ __('Summarize') }}</button>
    </form>
    @foreach ($calls as $c)
      <div class="border-top pt-2 mt-2 small"><strong>{{ $c['title'] }}</strong> · {{ \Illuminate\Support\Carbon::parse($c['created_at'])->format('d/m H:i') }}
        <div>{{ $c['summary'] }}</div>
        @foreach ($c['decisions'] as $d)<div class="text-muted">✔ {{ $d }}</div>@endforeach
        @foreach ($c['action_items'] as $i)<div class="text-muted">• {{ $i['title'] }} ({{ $i['owner'] === 'us' ? __('us') : __('customer') }})</div>@endforeach
      </div>
    @endforeach
  </div>

  <div class="card p-3 mb-3">
    <h6><i class="bi bi-exclamation-triangle me-1"></i>{{ __('Urgent conversations') }}</h6>
    @forelse ($urgent as $u)
      <form method="POST" action="{{ route('copilot.tools.urgent', $u['id']) }}" class="border-top pt-2 mt-2 small d-flex flex-wrap align-items-center gap-2">
        @csrf
        <a href="{{ route('chat.index', ['chat' => $u['chat_id']]) }}"><strong>{{ $u['name'] }}</strong></a>
        <span class="badge bg-{{ $u['level'] === 'high' ? 'danger' : 'warning text-dark' }}">{{ $u['score'] }}</span>
        <span class="text-muted">{{ implode(' · ', array_map(fn ($r) => \App\Services\Copilot\UrgencyWatch::label($r), $u['reasons'])) }}</span>
        <button class="btn btn-sm btn-outline-secondary ms-auto">{{ __('Mark as handled') }}</button>
      </form>
    @empty <div class="text-muted small">{{ __('No urgent conversation waiting. Turn on urgency alerts in the copilot settings.') }}</div> @endforelse
  </div>

  <div class="card p-3 mb-3">
    <h6>{{ __('Payment reminders in the chat') }}</h6>
    <p class="small text-muted">{{ __('Subscription customers get a message in their own chat before and after the renewal date, with your payment instructions. You confirm the payment on the deal (renewal) and the reminders stop.') }}</p>
    <form method="POST" action="{{ route('copilot.tools.payments') }}">
      @csrf
      <div class="form-check form-switch mb-2"><input class="form-check-input" type="checkbox" name="dunning_enabled" value="1" id="dnOn" @checked(old('dunning_enabled', $commerce->dunning_enabled))><label class="form-check-label" for="dnOn">{{ __('Send payment reminders') }}</label></div>
      <label class="form-label small">{{ __('How to pay (Pix copy-and-paste, payment link...)') }}</label>
      <textarea name="payment_instructions" class="form-control mb-2" rows="3" maxlength="1500">{{ old('payment_instructions', $commerce->payment_instructions) }}</textarea>
      <label class="form-label small">{{ __('Days from the renewal date (negative = before)') }}</label>
      <input name="dunning_days" class="form-control mb-2" style="max-width:240px" value="{{ old('dunning_days', $commerce->dunning_days) }}">
      @if ($errors->any())<div class="text-danger small mb-2">{{ $errors->first() }}</div>@endif
      <button class="btn btn-primary btn-sm">{{ __('Save') }}</button>
    </form>
    @foreach ($reminders as $r)
      <div class="border-top pt-2 mt-2 small"><strong>{{ $r['title'] }}</strong> · {{ $r['renews_at'] }} @if($r['days_overdue'] > 0)<span class="badge bg-danger">{{ __(':n day(s) overdue', ['n' => $r['days_overdue']]) }}</span>@endif</div>
    @endforeach
  </div>

  <div class="card p-3 mb-3">
    <h6>{{ __('Privacy') }}</h6>
    <form method="POST" action="{{ route('copilot.tools.privacy') }}">
      @csrf
      <div class="row g-2 mb-2">
        <div class="col-md-4"><label class="form-label small">{{ __('Wipe message texts older than (months)') }}</label><input type="number" min="1" max="120" name="message_retention_months" class="form-control" value="{{ old('message_retention_months', $privacy->message_retention_months) }}"><div class="form-text">{{ __('Empty = keep') }}</div></div>
        <div class="col-md-4"><label class="form-label small">{{ __('Anonymise contacts inactive for (months)') }}</label><input type="number" min="6" max="240" name="inactive_contact_months" class="form-control" value="{{ old('inactive_contact_months', $privacy->inactive_contact_months) }}"><div class="form-text">{{ __('Never touches open deals or active subscriptions') }}</div></div>
      </div>
      <div class="form-check form-switch mb-2"><input class="form-check-input" type="checkbox" name="mask_pii_for_ai" value="1" id="mkOn" @checked(old('mask_pii_for_ai', $privacy->mask_pii_for_ai))><label class="form-check-label" for="mkOn">{{ __('Mask e-mails, phones, CPF/CNPJ and card numbers before sending text to AI providers') }}</label></div>
      <button class="btn btn-primary btn-sm">{{ __('Save') }}</button>
      <button class="btn btn-outline-secondary btn-sm" formaction="{{ route('copilot.tools.retention') }}">{{ __('Preview what would be wiped') }}</button>
    </form>
    <div class="small text-muted mt-2">{{ __('Sent to AI providers in 30 days: :c call(s), :m identifier(s) masked.', ['c' => $disclosure['calls'], 'm' => $disclosure['masked']]) }}
      @foreach ($disclosure['by_provider'] as $p) · {{ $p['provider'] }} {{ $p['model'] }}: {{ $p['calls'] }} @endforeach</div>
  </div>

  @if ($suggestions)
  <div class="card p-3 mb-3">
    <h6>{{ __('Same person on another channel?') }}</h6>
    @foreach ($suggestions as $s)
      <form method="POST" action="{{ route('copilot.tools.link') }}" class="border-top pt-2 mt-2 small d-flex flex-wrap align-items-center gap-2">
        @csrf <input type="hidden" name="channel_contact_id" value="{{ $s['channel_contact_id'] }}"><input type="hidden" name="whatsapp_contact_id" value="{{ $s['whatsapp_contact_id'] }}">
        <span><strong>{{ $s['channel_contact'] }}</strong> ({{ $s['channel'] }}) = <strong>{{ $s['whatsapp_contact'] }}</strong></span>
        <span class="badge bg-{{ $s['confidence'] === 'high' ? 'success' : 'secondary' }}">{{ $s['confidence'] }}</span> <span class="text-muted">{{ implode(' · ', $s['reasons']) }}</span>
        <button class="btn btn-sm btn-outline-primary ms-auto">{{ __('Link') }}</button>
      </form>
    @endforeach
  </div>
  @endif

  <div class="card p-3 mb-3">
    <h6>{{ __('Campaign return') }} <span class="text-muted small">({{ __(':d-day window', ['d' => $roi['window_days']]) }})</span></h6>
    @forelse ($roi['campaigns'] as $c)
      <div class="border-top pt-2 mt-2 small"><strong>{{ $c['name'] }}</strong> · {{ __('sent') }} {{ $c['sent'] }} · {{ __('replied') }} {{ $c['replied'] }} ({{ $c['reply_rate'] }}%) · {{ __('clicks') }} {{ $c['clicks'] }} · {{ __('won') }} {{ $c['won_deals'] }} · {{ number_format($c['revenue'], 2, ',', '.') }}@if($c['roi_pct'] !== null) · ROI {{ $c['roi_pct'] }}%@endif</div>
    @empty <div class="text-muted small">{{ __('No campaign sent in the period.') }}</div> @endforelse
  </div>

  <div class="card p-3 mb-3">
    <h6>{{ __('Sales coaching') }}</h6>
    @forelse ($coaching as $m)
      <div class="border-top pt-2 mt-2 small"><strong>{{ $m['name'] }}</strong> · {{ __('won') }} {{ $m['won'] }} / {{ __('lost') }} {{ $m['lost'] }}@if($m['median_reply_minutes'] !== null) · {{ __('median reply') }} {{ $m['median_reply_minutes'] }} min @endif
        @foreach ($m['tips'] as $t)<div class="text-muted">• {{ $t }}</div>@endforeach</div>
    @empty <div class="text-muted small">{{ __('No closed deals with an owner in the period.') }}</div> @endforelse
  </div>

  <div class="card p-3 mb-3">
    <h6>{{ __('Industry packs') }}</h6>
    <p class="small text-muted">{{ __('Adds a pipeline, custom fields, lost reasons, quick replies and an inactive follow-up sequence. Only adds what is missing.') }}</p>
    @foreach ($packs as $p)
      <form method="POST" action="{{ route('copilot.tools.pack', $p['key']) }}" class="d-inline">@csrf<button class="btn btn-outline-secondary btn-sm me-1 mb-1">{{ $p['name'] }}</button></form>
    @endforeach
  </div>

  <div class="card p-3">
    <h6>{{ __('Results delivered by the AI') }} ({{ $outcomes['month'] }})</h6>
    <div class="small">{{ __('Conversations resolved by AI') }}: <strong>{{ $outcomes['resolved_by_ai'] }}</strong> · {{ __('AI messages') }}: <strong>{{ $outcomes['ai_messages'] }}</strong> · {{ __('Deals won') }}: <strong>{{ $outcomes['won_deals'] }}</strong>
      @if ($outcomes['estimate_cents'] > 0) · {{ __('Estimate by result') }}: <strong>{{ $outcomes['currency'] }} {{ number_format($outcomes['estimate_cents'] / 100, 2, ',', '.') }}</strong>@endif</div>
  </div>
</div>
@endsection
