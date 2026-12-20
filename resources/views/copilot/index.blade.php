@extends('layouts.app-master')

@section('template_title', __('Sales copilot'))

@section('content')
<div class="container py-4" style="max-width:1040px">
  <h4 class="mb-1"><i class="bi bi-stars me-1"></i> {{ __('Sales copilot') }}</h4>
  <p class="text-muted small">{{ __('An AI agent that follows up on quiet deals inside rules you set, a lead score that learns from your own sales, and an early warning for customers drifting away.') }}</p>
  <p class="small"><a href="{{ route('copilot.tools') }}">{{ __('Copilot tools') }} &rarr;</a> <span class="text-muted">{{ __('payment reminders, privacy, campaign return, coaching, industry packs') }}</span></p>
  @include('layouts.partials.messages')

  <div class="row g-3 mb-3">
    <div class="col-6 col-md-3"><div class="card p-3 text-center"><div class="fs-3 fw-bold">{{ $pending->count() }}</div><div class="small text-muted">{{ __('Waiting for approval') }}</div></div></div>
    <div class="col-6 col-md-3"><div class="card p-3 text-center"><div class="fs-3 fw-bold">{{ $counts['sent'] ?? 0 }}</div><div class="small text-muted">{{ __('Sent (30 days)') }}</div></div></div>
    <div class="col-6 col-md-3"><div class="card p-3 text-center"><div class="fs-3 fw-bold">{{ $counts['blocked'] ?? 0 }}</div><div class="small text-muted">{{ __('Blocked by a rule (30 days)') }}</div></div></div>
    <div class="col-6 col-md-3"><div class="card p-3 text-center"><div class="fs-3 fw-bold">{{ $left }}</div><div class="small text-muted">{{ __('Messages left today') }}</div></div></div>
  </div>

  @if ($pending->isNotEmpty())
  <div class="card p-3 mb-3">
    <h6 class="mb-2">{{ __('Drafts to approve') }}</h6>
    @foreach ($pending as $a)
      <form method="POST" action="{{ route('copilot.approve', $a->id) }}" class="border-top pt-2 mt-2">
        @csrf
        <div class="small text-muted mb-1">{{ $a->chat->name ?? '#'.$a->chat_id }}@if($a->deal) · {{ $a->deal->title }}@endif · {{ $a->created_at->format('d/m H:i') }}</div>
        <textarea name="body" class="form-control form-control-sm" rows="3" maxlength="1000">{{ $a->body }}</textarea>
        <div class="mt-1">
          <button class="btn btn-sm btn-primary">{{ __('Approve and send') }}</button>
          <button class="btn btn-sm btn-outline-secondary" formaction="{{ route('copilot.reject', $a->id) }}">{{ __('Discard') }}</button>
        </div>
      </form>
    @endforeach
  </div>
  @endif

  <form method="POST" action="{{ route('copilot.update') }}" class="card p-3 mb-3">
    @csrf @method('PUT')
    <h6>{{ __('Autonomous follow-up') }}</h6>
    <div class="form-check form-switch mb-2"><input class="form-check-input" type="checkbox" name="followup_enabled" value="1" id="cpOn" @checked(old('followup_enabled', $cfg->followup_enabled))><label class="form-check-label fw-semibold" for="cpOn">{{ __('Let the AI agent follow up on deals that went quiet') }}</label></div>
    <div class="small text-muted mb-2">{{ __('It only writes when YOU spoke last and the customer has been silent, never to someone who opted out, and never above the limits below. Needs an enabled AI agent and a plan with AI replies.') }}</div>
    <div class="form-check form-switch mb-1"><input class="form-check-input" type="checkbox" name="auto_transcribe" value="1" id="cpTr" @checked(old('auto_transcribe', $cfg->auto_transcribe))><label class="form-check-label" for="cpTr">{{ __('Transcribe inbound WhatsApp voice notes automatically (needs an agent on Groq or OpenAI)') }}</label></div>
    <div class="form-check form-switch mb-1"><input class="form-check-input" type="checkbox" name="voice_summary" value="1" id="cpVs" @checked(old('voice_summary', $cfg->voice_summary))><label class="form-check-label" for="cpVs">{{ __('Summarize long voice notes and create follow-up tasks from them (needs automatic transcription)') }}</label></div>
    <div class="form-check form-switch mb-2"><input class="form-check-input" type="checkbox" name="track_links" value="1" id="cpLk" @checked(old('track_links', $cfg->track_links))><label class="form-check-label" for="cpLk">{{ __('Track links: replace links in campaigns and copilot messages by short links that count clicks') }}</label></div>
    <div class="form-check form-switch mb-2"><input class="form-check-input" type="checkbox" name="smart_timing" value="1" id="cpSt" @checked(old('smart_timing', $cfg->smart_timing))><label class="form-check-label" for="cpSt">{{ __('Smart timing: follow up only around the hours when the customer usually writes') }}</label></div>
    <div class="form-check form-switch mb-2"><input class="form-check-input" type="checkbox" name="read_proofs" value="1" id="cpRp" @checked(old('read_proofs', $cfg->read_proofs))><label class="form-check-label" for="cpRp">{{ __('Read images from customers as payment proofs and suggest the matching deal (needs an agent on Groq or OpenAI; a person always confirms)') }}</label></div>
    <div class="form-check form-switch mb-2"><input class="form-check-input" type="checkbox" name="urgency_alerts" value="1" id="cpUg" @checked(old('urgency_alerts', $cfg->urgency_alerts))><label class="form-check-label" for="cpUg">{{ __('Urgency alerts: flag customers who are angry, threaten to sue or want to cancel, the moment they write') }}</label></div>
    <div class="form-check form-switch mb-2"><input class="form-check-input" type="checkbox" name="sentiment_alerts" value="1" id="cpSe" @checked(old('sentiment_alerts', $cfg->sentiment_alerts))><label class="form-check-label" for="cpSe">{{ __('Sentiment alerts: read how active customers feel every day and warn me when one gets unhappy') }}</label></div>
    <div class="form-check form-switch mb-2"><input class="form-check-input" type="checkbox" name="track_objections" value="1" id="cpOb" @checked(old('track_objections', $cfg->track_objections))><label class="form-check-label" for="cpOb">{{ __('Track objections: note when a customer says it is expensive, wants to think, has to ask someone, and so on') }}</label></div>
    <div class="mb-2"><label class="form-label" for="cpCo">{{ __('Competitors to watch (one per line)') }}</label><textarea class="form-control" name="competitors" id="cpCo" rows="2" maxlength="1000">{{ old('competitors', $cfg->competitors) }}</textarea></div>
    <div class="mb-2"><label class="form-label" for="cpDg">{{ __('Summary of the business') }}</label><select class="form-select" name="digest_frequency" id="cpDg"><option value="">{{ __('Off') }}</option><option value="daily" @selected(old('digest_frequency', $cfg->digest_frequency) === 'daily')>{{ __('Every day') }}</option><option value="weekly" @selected(old('digest_frequency', $cfg->digest_frequency) === 'weekly')>{{ __('Every Monday') }}</option></select></div>
    <div class="mb-2" style="max-width:340px"><label class="form-label small">{{ __('Language the team reads (translations go to it, e.g. pt-BR, en, es)') }}</label><input type="text" name="agent_language" maxlength="12" class="form-control" value="{{ old('agent_language', $cfg->agent_language) }}" placeholder="{{ app()->getLocale() }}"></div>
    <div class="form-check mb-3"><input class="form-check-input" type="checkbox" name="autonomous" value="1" id="cpAuto" @checked(old('autonomous', !$cfg->require_approval))><label class="form-check-label" for="cpAuto">{{ __('Send without my approval (otherwise every message waits for you)') }}</label></div>
    <div class="row g-2 mb-2">
      <div class="col-md-3"><label class="form-label small">{{ __('Silent for at least (hours)') }}</label><input type="number" name="min_silence_hours" min="1" max="720" class="form-control" value="{{ old('min_silence_hours', $cfg->min_silence_hours) }}"></div>
      <div class="col-md-3"><label class="form-label small">{{ __('Follow-ups in a row') }}</label><input type="number" name="max_per_contact" min="1" max="5" class="form-control" value="{{ old('max_per_contact', $cfg->max_per_contact) }}"></div>
      <div class="col-md-3"><label class="form-label small">{{ __('Messages per day') }}</label><input type="number" name="max_per_day" min="1" max="500" class="form-control" value="{{ old('max_per_day', $cfg->max_per_day) }}"></div>
      <div class="col-md-3"><label class="form-label small">{{ __('Minimum chance to close (%)') }}</label><input type="number" name="min_chance" min="0" max="99" class="form-control" value="{{ old('min_chance', $cfg->min_chance) }}"></div>
    </div>
    <div class="row g-2 mb-2">
      <div class="col-md-3"><label class="form-label small">{{ __('Quiet hours: from') }}</label><input type="number" name="quiet_start" min="0" max="23" class="form-control" value="{{ old('quiet_start', $cfg->quiet_start) }}"></div>
      <div class="col-md-3"><label class="form-label small">{{ __('Quiet hours: until') }}</label><input type="number" name="quiet_end" min="0" max="23" class="form-control" value="{{ old('quiet_end', $cfg->quiet_end) }}"></div>
      <div class="col-md-3"><label class="form-label small">{{ __('Largest discount it may mention (%)') }}</label><input type="number" name="max_discount_pct" min="0" max="100" class="form-control" value="{{ old('max_discount_pct', $cfg->max_discount_pct) }}"><div class="form-text">{{ __('0 = no discounts at all') }}</div></div>
      <div class="col-md-3"><label class="form-label small">{{ __('Forbidden words (comma separated)') }}</label><input name="forbidden_words" class="form-control" maxlength="1000" value="{{ old('forbidden_words', $cfg->forbidden_words) }}"></div>
    </div>
    <label class="form-label small">{{ __('Guidance for the agent (tone, offer)') }}</label>
    <textarea name="instructions" class="form-control mb-3" rows="2" maxlength="1500">{{ old('instructions', $cfg->instructions) }}</textarea>
    @if ($errors->any())<div class="text-danger small mb-2">{{ $errors->first() }}</div>@endif
    <div><button class="btn btn-primary">{{ __('Save') }}</button></div>
  </form>

  <div class="row g-3 mb-3">
    <div class="col-md-6"><div class="card p-3 h-100">
      <h6>{{ __('Hottest leads') }}</h6>
      @forelse ($hot as $d)
        @php($f = $scores[$d->id])
        <div class="border-top pt-2 mt-2 small">
          <strong>{{ $d->title }}</strong> <span class="badge bg-{{ $f['level'] === 'hot' ? 'danger' : 'warning text-dark' }}">{{ $f['score'] }}%</span>
          <div class="text-muted">{{ $f['next'] }}</div>
          @php($why = collect($f['reasons'])->last(fn ($r) => str_starts_with($r['text'], __('History of this account'))))
          @if ($why)<div class="text-muted fst-italic">{{ $why['text'] }}</div>@endif
        </div>
      @empty <div class="text-muted small">{{ __('No open deals yet.') }}</div> @endforelse
    </div></div>
    <div class="col-md-6"><div class="card p-3 h-100">
      <h6>{{ __('Customers at risk of leaving') }}</h6>
      @forelse ($atRisk as $c)
        <div class="border-top pt-2 mt-2 small">
          <strong>{{ $c->name ?: $c->contact }}</strong> <span class="badge bg-{{ $c->churn_risk >= 60 ? 'danger' : 'warning text-dark' }}">{{ $c->churn_risk }}</span>
          <div class="text-muted">{{ collect($c->churn_reasons)->pluck('text')->implode(' · ') }}</div>
        </div>
      @empty <div class="text-muted small">{{ __('Nobody at risk right now.') }}</div> @endforelse
    </div></div>
  </div>

  @if ($recent->isNotEmpty())
  <div class="card p-3">
    <h6>{{ __('History') }}</h6>
    @foreach ($recent as $a)
      <div class="border-top pt-2 mt-2 small">
        <span class="badge bg-secondary">{{ __($a->status) }}</span> {{ $a->chat->name ?? '#'.$a->chat_id }} · {{ $a->created_at->format('d/m H:i') }}
        @if ($a->reason)<span class="text-danger">· {{ $a->reason }}</span>@endif
        <div class="text-muted">{{ \Illuminate\Support\Str::limit($a->body, 160) }}</div>
      </div>
    @endforeach
  </div>
  @endif
</div>
@endsection
