@extends('layouts.app-master')

@section('template_title')
    {{ __('Profile:') }} {{ $contact->name }}
@endsection

@section('content')
<div class="container-fluid py-4">
    <div class="d-flex align-items-center justify-content-between mb-4">
        <div>
            <h1 class="h3 mb-0 text-gray-800 fw-bold">
                <i class="bi bi-person-badge text-primary me-2"></i>{{ __('Lead profile') }}
            </h1>
            <p class="text-muted small mb-0">{{ __('Profile and send history.') }}</p>
        </div>
        <div class="d-flex gap-2">
            <a class="btn btn-outline-secondary btn-sm fw-bold shadow-sm px-3" href="{{ route('contacts.index') }}">
                <i class="bi bi-arrow-left me-1"></i> {{ __('BACK') }}
            </a>
            {{-- Manual sync --}}
            <button class="btn btn-info btn-sm fw-bold shadow-sm px-3 text-white" onclick="syncProfile({{ $contact->id }})" id="btnSync">
                <i class="bi bi-arrow-clockwise me-1" id="syncIcon"></i> {{ __('SYNC') }}
            </button>
            <a class="btn btn-primary btn-sm fw-bold shadow-sm px-3" href="{{ route('contacts.edit', $contact->id) }}">
                <i class="bi bi-pencil me-1"></i> {{ __('EDIT') }}
            </a>
        </div>
    </div>

    <div class="row">
        <div class="col-lg-4 col-md-5">
            <div class="card border-0 shadow-sm rounded-4 mb-4 overflow-hidden">
                <div class="card-body p-4 text-center">
                    {{-- Clickable photo to sync --}}
                    <div class="position-relative d-inline-block cursor-pointer" onclick="syncProfile({{ $contact->id }})" style="cursor: pointer;" title="Click to refresh photo">
                        <div id="avatarContainer">
                            @if($contact->profile_url)
                                <img alt="" src="{{ $contact->profile_url }}" 
                                     id="profileImage"
                                     alt="{{ $contact->name }}" 
                                     class="rounded-circle shadow border border-4 border-white" 
                                     style="width: 120px; height: 120px; object-fit: cover;">
                            @else
                                <div class="bg-light d-flex align-items-center justify-content-center rounded-circle shadow-sm border border-4 border-white mx-auto" 
                                     id="profilePlaceholder"
                                     style="width: 120px; height: 120px;">
                                    <i class="bi bi-person-fill fs-1 text-secondary"></i>
                                </div>
                            @endif
                        </div>
                        
                        {{-- Loading overlay --}}
                        <div id="syncLoader" class="position-absolute top-50 start-50 translate-middle d-none">
                            <div class="spinner-border text-primary" role="status"></div>
                        </div>

                        <span class="position-absolute bottom-0 end-0 border border-3 border-white badge rounded-pill p-2 {{ $contact->status === 'ativo' ? 'bg-success' : 'bg-danger' }}" 
                              id="statusBadge"
                              style="transform: translate(-10%, -10%);">
                        </span>
                    </div>

                    <h4 class="fw-bold mt-3 mb-0 text-dark">{{ $contact->name }}</h4>
                    <p class="text-muted small mb-3">{{ __('Internal ID: #') }}{{ $contact->id }}</p>
                    
                    <div class="d-flex justify-content-center gap-2">
                        <span class="badge bg-primary-soft text-primary px-3 py-2 rounded-pill shadow-sm">
                            <i class="bi bi-star-fill me-1"></i> {{ __('SCORE:') }} {{ (int) $contact->score }} · {{ __(ucfirst($contact->scoreTier())) }}
                        </span>
                    </div>
                    @if ($contact->score_locked)
                        <p class="small text-muted mt-2 mb-0"><i class="bi bi-lock-fill me-1"></i>{{ __('Set manually: the automatic score does not change it.') }}</p>
                    @elseif (!empty($contact->score_breakdown))
                        <dl class="row small text-start mt-3 mb-0">
                            @foreach (['recency' => 'Recent activity', 'frequency' => 'Messages received', 'responsiveness' => 'Answers to our messages', 'receipts' => 'Delivered / read', 'conversation' => 'Two-way conversation', 'channels' => 'Linked channels', 'profile' => 'Profile data', 'penalties' => 'Penalties'] as $k => $label)
                                <dt class="col-8 fw-normal text-muted">{{ __($label) }}</dt><dd class="col-4 text-end mb-1 {{ ($contact->score_breakdown[$k] ?? 0) < 0 ? 'text-danger' : '' }}">{{ $contact->score_breakdown[$k] ?? 0 }}</dd>
                            @endforeach
                        </dl>
                    @endif

                    <div class="list-group list-group-flush border-top mt-4 pt-3 text-start">
                        <div class="list-group-item border-0 px-0 py-2">
                            <label class="x-small fw-bold text-muted text-uppercase d-block mb-1">WhatsApp</label>
                            <a href="https://wa.me/{{ preg_replace('/\D/', '', $contact->contact) }}" target="_blank" class="text-decoration-none fw-bold text-success">
                                <i class="bi bi-whatsapp me-2"></i>{{ $contact->contact }}
                            </a>
                        </div>
                        <div class="list-group-item border-0 px-0 py-2">
                            <label class="x-small fw-bold text-muted text-uppercase d-block mb-1">E-mail</label>
                            <span class="text-dark fw-medium small">{{ $contact->email ?? '---' }}</span>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-lg-8 col-md-7">
            @teamcan('contacts.manage')
            <div class="card border-0 shadow-sm rounded-4 mb-4"><div class="card-body p-4">
                <h6 class="fw-bold mb-2"><i class="bi bi-shield-lock me-1"></i> {{ __('Privacy (LGPD)') }}</h6>
                <p class="small text-muted">{{ __('Answer a data request: download everything kept about this person, or erase it. Erasing removes name, phone, e-mail, messages and notes, keeps deals and the consent history, and blocks future messages. It cannot be undone.') }}</p>
                <a href="{{ route('contacts.privacy.export', $contact->id) }}" class="btn btn-sm btn-outline-secondary me-2"><i class="bi bi-download"></i> {{ __('Download data') }}</a>
                <form method="POST" action="{{ route('contacts.privacy.erase', $contact->id) }}" class="d-inline-flex gap-2 align-items-center" onsubmit="return confirm(@json(__('Erase the personal data of this contact? This cannot be undone.')))">@csrf
                    <label class="small"><input type="checkbox" name="confirm" value="1" required> {{ __('I confirm') }}</label>
                    <button class="btn btn-sm btn-outline-danger"><i class="bi bi-eraser"></i> {{ __('Erase personal data') }}</button>
                </form>
            </div></div>
            @endteamcan
            @teamcan('tasks')
            <div class="card border-0 shadow-sm rounded-4 mb-4"><div class="card-body p-4">
                <h6 class="fw-bold mb-3"><i class="bi bi-telephone me-1"></i> {{ __('Log an activity') }}</h6>
                <form method="POST" action="{{ route('tasks.activities.store') }}" class="row g-2">@csrf
                    <input type="hidden" name="contact_id" value="{{ $contact->id }}">
                    <div class="col-6 col-md-3"><select name="type" class="form-select form-select-sm">@foreach (\App\Models\Activity::labels() as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></div>
                    <div class="col-6 col-md-3"><input name="duration_min" type="number" min="1" max="1440" class="form-control form-control-sm" placeholder="{{ __('Minutes') }}"></div>
                    <div class="col-12 col-md-6"><input name="outcome" maxlength="120" class="form-control form-control-sm" placeholder="{{ __('Outcome (e.g. no answer, interested)') }}"></div>
                    <div class="col-12"><textarea name="notes" rows="2" maxlength="2000" class="form-control form-control-sm" placeholder="{{ __('Notes') }}"></textarea></div>
                    <div class="col-12"><button class="btn btn-sm btn-primary">{{ __('Save') }}</button></div>
                </form>
            </div></div>
            @endteamcan
            @if (isset($timeline))
            <div class="card border-0 shadow-sm rounded-4 mb-4">
                <div class="card-body p-4">
                    <h6 class="fw-bold mb-3"><i class="bi bi-clock-history me-1"></i> {{ __('Timeline') }}</h6>
                    @forelse ($timeline as $ev)
                        <div class="d-flex gap-2 mb-2 small">
                            <i class="bi {{ $ev['icon'] }} text-primary"></i>
                            <div><span class="text-muted">{{ $ev['at']->format('d/m/Y H:i') }}</span> · {{ $ev['text'] }}</div>
                        </div>
                    @empty
                        <p class="text-muted small mb-0">{{ __('Nothing recorded yet.') }}</p>
                    @endforelse
                </div>
            </div>
            @endif

            @php
                $cfShow = app(\App\Services\Contacts\CustomFields::class)->for((int) $contact->user_id)->filter(fn ($f) => isset(($contact->custom ?? [])[$f->key]));
            @endphp
            @if ($cfShow->isNotEmpty())
                <div class="card border-0 shadow-sm rounded-4 mb-3"><div class="card-body">
                    <h6 class="fw-bold mb-2"><i class="bi bi-sliders me-1"></i>{{ __('Custom fields') }}</h6>
                    <div class="row g-2">
                        @foreach ($cfShow as $cf)
                            <div class="col-sm-6"><div class="small text-muted">{{ $cf->label }}</div><div>{{ \App\Services\Contacts\CustomFields::show($cf, $contact->custom[$cf->key]) }}</div></div>
                        @endforeach
                    </div>
                </div></div>
            @endif
            @php
                $cLogs = \Illuminate\Support\Facades\DB::table('consent_logs')->where('contact_id', $contact->id)->orderByDesc('id')->limit(5)->get();
                $cs = $contact->consent_status ?: 'unknown';
            @endphp
            <div class="card border-0 shadow-sm rounded-4 mb-4">
                <div class="card-body">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <h6 class="m-0 text-uppercase small fw-bold"><i class="bi bi-shield-check me-2 text-primary"></i>{{ __('Consent') }}
                            <span class="badge ms-2 {{ $cs === 'granted' ? 'bg-success' : ($cs === 'revoked' ? 'bg-danger' : 'bg-secondary') }}">{{ $cs === 'granted' ? __('Granted') : ($cs === 'revoked' ? __('Opted out') : __('No record')) }}</span></h6>
                        @teamcan('contacts.manage')
                        <form method="POST" action="{{ route('consent.contact', $contact->id) }}" class="d-flex gap-2">@csrf
                            <input name="evidence" class="form-control form-control-sm" maxlength="500" placeholder="{{ __('Note (optional)') }}">
                            <button name="action" value="granted" class="btn btn-sm btn-outline-success text-nowrap">{{ __('Record consent') }}</button>
                            <button name="action" value="revoked" class="btn btn-sm btn-outline-danger text-nowrap">{{ __('Opt out') }}</button>
                        </form>
                        @endteamcan
                    </div>
                    @if ($cLogs->isNotEmpty())
                        <ul class="small text-muted mt-3 mb-0 ps-3">
                            @foreach ($cLogs as $l)
                                <li>{{ \Illuminate\Support\Carbon::parse($l->created_at)->format('d/m/Y H:i') }} · <strong>{{ $l->action === 'granted' ? __('Granted') : __('Revoked') }}</strong> · {{ $l->source }}@if ($l->evidence) · {{ \Illuminate\Support\Str::limit($l->evidence, 120) }}@endif</li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </div>

            {{-- Recent jobs table --}}
            <div class="card border-0 shadow-sm rounded-4 overflow-hidden">
                <div class="card-header bg-white py-3 border-bottom">
                    <h6 class="m-0 font-weight-bold text-dark text-uppercase small">
                        <i class="bi bi-clock-history me-2 text-primary"></i>{{ __('Recent sends') }}
                    </h6>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="bg-light x-small text-muted text-uppercase fw-bold">
                                <tr>
                                    <th class="ps-4">{{ __('Job ID') }}</th>
                                    <th>{{ __('Job status') }}</th>
                                    <th>{{ __('Status WhatsApp') }}</th>
                                    <th class="text-end pe-4">{{ __('Action') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($contact->whatsappjobs()->orderBy('created_at', 'desc')->take(10)->get() as $job)
                                <tr>
                                    <td class="ps-4 text-muted">#{{ $job->id }}</td>
                                    <td>
                                        <span class="badge rounded-pill px-3 {{ $job->status == 'processado' ? 'bg-success-soft text-success' : 'bg-danger-soft text-danger' }}">
                                            {{ strtoupper($job->status) }}
                                        </span>
                                    </td>
                                    <td class="small fw-bold">{{ $job->evolution_status ?? 'PENDING' }}</td>
                                    <td class="text-end pe-4">
                                        @if($job->status == 'erro')
                                            <form action="{{ route('whatsapp-jobs.retry', $job->id) }}" method="POST">
                                                @csrf
                                                <button type="submit" class="btn btn-xs btn-outline-danger fw-bold rounded-pill">{{ __('RESEND') }}</button>
                                            </form>
                                        @endif
                                    </td>
                                </tr>
                                @empty
                                <tr><td colspan="4" class="text-center py-4 text-muted">{{ __('No history yet.') }}</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
async function syncProfile(id) {
    const btn = document.getElementById('btnSync');
    const icon = document.getElementById('syncIcon');
    const loader = document.getElementById('syncLoader');
    const img = document.getElementById('profileImage');
    const container = document.getElementById('avatarContainer');

    // Estado de carregamento
    btn.disabled = true;
    icon.classList.add('bi-spin'); // Add spin animation in CSS if desired
    loader.classList.remove('d-none');
    if(img) img.style.opacity = '0.3';

    try {
        const response = await fetch(`/contact/photo/${id}`);
        const photoUrl = await response.text();

        if (photoUrl && photoUrl !== '') {
            // Atualiza a imagem na tela sem refresh
            container.innerHTML = `<img alt="" src="${photoUrl}" id="profileImage" class="rounded-circle shadow border border-4 border-white" style="width: 120px; height: 120px; object-fit: cover;">`;
            
            // Atualiza o badge para ativo
            const badge = document.getElementById('statusBadge');
            badge.classList.remove('bg-danger');
            badge.classList.add('bg-success');
        } else {
            alert('The API did not return a photo for this number, or the contact does not exist on WhatsApp.');
        }
    } catch (error) {
        console.error('Sync error:', error);
        alert('Could not reach the server.');
    } finally {
        btn.disabled = false;
        icon.classList.remove('bi-spin');
        loader.classList.add('d-none');
    }
}
</script>

<style>
    .x-small { font-size: 0.68rem; letter-spacing: 0.5px; }
    .bg-success-soft { background-color: #e8f5e9; color: #2e7d32; }
    .bg-danger-soft { background-color: #ffebee; color: #c62828; }
    .bg-primary-soft { background-color: #eef2ff; }
    
    @keyframes spin {
        from { transform: rotate(0deg); }
        to { transform: rotate(360deg); }
    }
    .bi-spin { 
        display: inline-block;
        animation: spin 1s linear infinite; 
    }
</style>
@endsection