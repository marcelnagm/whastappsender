@extends('layouts.app-master')

@section('template_title', 'Contact management')

@section('content')
<div class="container-fluid py-4">
    {{-- Sticky bulk actions bar --}}
    <div id="bulkActionsBar" class="card border-0 shadow-lg bg-dark text-white position-fixed bottom-0 start-50 translate-middle-x mb-4 d-none" style="z-index: 1050; min-width: 500px; border-radius: 50px;">
        <div class="card-body d-flex align-items-center justify-content-between py-2 px-4">
            <div class="small">
                <span id="selectedCount" class="fw-bold text-warning">0</span> {{ __('selected') }}
            </div>
            <div class="d-flex gap-2">
                <button type="button" class="btn btn-success btn-sm fw-bold rounded-pill" onclick="submitBulk('ativo')">
                    <i class="bi bi-check-circle me-1"></i> {{ __('ACTIVATE') }}
                </button>
                <button type="button" class="btn btn-secondary btn-sm fw-bold rounded-pill" onclick="submitBulk('inativo')">
                    <i class="bi bi-slash-circle me-1"></i> {{ __('DEACTIVATE') }}
                </button>
                @php $bulkCompanies = \App\Models\Company::where('user_id', auth()->id())->orderBy('name')->get(['id', 'name']); @endphp
                @if ($bulkCompanies->isNotEmpty())
                <select id="bulkCompany" class="form-select form-select-sm rounded-pill" style="width:140px" onchange="submitBulkUpdate('company')"><option value="">{{ __('Company') }}…</option><option value="0">— {{ __('none') }}</option>@foreach ($bulkCompanies as $bc)<option value="{{ $bc->id }}">{{ $bc->name }}</option>@endforeach</select>
                @endif
                <select id="bulkStage" class="form-select form-select-sm rounded-pill" style="width:140px" onchange="submitBulkUpdate('lifecycle')"><option value="">{{ __('Stage') }}…</option><option value="-">— {{ __('none') }}</option>@foreach (\App\Services\Contacts\Lifecycle::labels() as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select>
                <button type="button" class="btn btn-outline-warning btn-sm fw-bold rounded-pill" onclick="submitBulkUpdate('optout')" title="{{ __('Mark as opted out') }}"><i class="bi bi-slash-circle"></i></button>
                <button type="button" class="btn btn-danger btn-sm fw-bold rounded-pill" onclick="submitBulk('delete')">
                    <i class="bi bi-trash me-1"></i> {{ __('REMOVE') }}
                </button>
                <button type="button" class="btn btn-link btn-sm text-white text-decoration-none" onclick="toggleSelectAll(false)">
                    {{ __('Cancel') }}
                </button>
            </div>
        </div>
    </div>

    {{-- Hidden form for bulk actions --}}
    <form id="bulkActionForm" method="POST" action="" class="d-none">
        @csrf
        <input type="hidden" name="ids" id="bulkIdsInput">
        <input type="hidden" name="status_value" id="bulkStatusInput">
    </form>

    <div class="row">
        <div class="col-sm-12">
            <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-3">
                <h1 class="h3 mb-0 text-gray-800 fw-bold">
                    <i class="bi bi-people-fill text-primary me-2"></i>{{ __('Contacts') }}
                </h1>
                <div class="d-flex gap-2 align-items-center">
                    @include('partials.saved-views', ['scope' => 'contacts'])
                    <form method="GET" action="{{ route('contacts.index') }}" class="d-flex gap-1 shadow-sm rounded bg-white">
                        <input type="text" name="search" class="form-control form-control-sm border-0 px-3 shadow-none"
                            placeholder="{{ __('Name, WhatsApp or email...') }}" value="{{ request('search') }}" style="min-width: 250px;">
                        <button type="submit" class="btn btn-primary btn-sm">
                            <i class="bi bi-search"></i>
                        </button>
                    </form>
                    <a href="{{ route('contacts.duplicates') }}" class="btn btn-outline-secondary btn-sm" title="{{ __('Duplicates') }}"><i class="bi bi-intersect"></i></a>
                    <a href="{{ route('contacts.create') }}" class="btn btn-success btn-sm fw-bold px-3 shadow-sm">
                        <i class="bi bi-plus-lg"></i> {{ __('NEW') }}
                    </a>
                </div>
            </div>

            <div class="d-flex flex-wrap gap-1 align-items-center small mb-2">
                <a href="{{ route('contacts.birthdays') }}" class="btn btn-sm btn-outline-secondary me-2"><i class="bi bi-gift"></i> {{ __('Birthdays') }}</a><span class="text-muted me-1">{{ __('Lifecycle') }}:</span>
                @foreach (\App\Services\Contacts\Lifecycle::labels() as $k => $l)
                    <a href="{{ route('contacts.index', array_merge(request()->except('stage', 'page'), ['stage' => $k])) }}" class="btn btn-sm {{ request('stage') === $k ? 'btn-primary' : 'btn-outline-secondary' }}">{{ $l }} <span class="badge text-bg-light">{{ $lifecycle[$k] ?? 0 }}</span></a>
                @endforeach
                @if (request('stage'))<a href="{{ route('contacts.index', request()->except('stage', 'page')) }}" class="btn btn-sm btn-link">{{ __('Clear') }}</a>@endif
            </div>
            <div class="card border-0 shadow-sm rounded-4 overflow-hidden">
                <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center border-bottom">
                    <h6 class="m-0 font-weight-bold text-primary">{{ __('Leads (') }}{{ $contacts->total() }})</h6>
                    <div class="d-flex flex-wrap gap-1 align-items-center small">
                        <span class="text-muted me-1">{{ __('Ranking') }}:</span>
                        <a href="{{ route('contacts.index', array_merge(request()->except('tier', 'page'), ['sort' => 'score'])) }}" class="btn btn-sm {{ request('sort') === 'score' && !request('tier') ? 'btn-primary' : 'btn-outline-primary' }}">{{ __('By score') }}</a>
                        @foreach (['hot' => ['Hot', 'danger'], 'warm' => ['Warm', 'warning'], 'cold' => ['Cold', 'info'], 'frozen' => ['Frozen', 'secondary']] as $t => $m)
                            <a href="{{ route('contacts.index', array_merge(request()->except('page'), ['tier' => $t, 'sort' => 'score'])) }}" class="btn btn-sm {{ request('tier') === $t ? 'btn-' . $m[1] : 'btn-outline-' . $m[1] }}">{{ __($m[0]) }}</a>
                        @endforeach
                        @if (request('tier') || request('sort'))
                            <a href="{{ route('contacts.index', request()->except('tier', 'sort', 'page')) }}" class="btn btn-sm btn-link">{{ __('Clear') }}</a>
                        @endif
                    </div>
                </div>

                @if ($message = Session::get('success'))
                <div class="alert alert-success border-0 rounded-0 m-0">
                    <i class="bi bi-check-circle-fill me-2"></i> {{ $message }}
                </div>
                @endif

                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0" id="contactsTable">
                            <thead class="table-light x-small text-uppercase fw-bold text-muted">
                                <tr>
                                    <th class="ps-4" style="width: 40px;">
                                        <input type="checkbox" class="form-check-input shadow-none" id="selectAll" onclick="toggleSelectAll(this.checked)">
                                    </th>
                                    <th style="width: 60px;">{{ __('Photo') }}</th>
                                    <th>{{ __('Name / info') }}</th>
                                    <th>WhatsApp</th>
                                    <th class="text-center">{{ __('Score') }}</th>
                                    <th class="text-center">{{ __('Status') }}</th>
                                    <th class="text-center">{{ __('Actions') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($contacts as $contact)
                                <tr id="row-{{ $contact->id }}">
                                    <td class="ps-4">
                                        <input type="checkbox" class="form-check-input contact-checkbox shadow-none" value="{{ $contact->id }}" onclick="updateBulkBar()">
                                    </td>
                                    <td>
                                        {{-- Avatar cell + sync --}}
                                        <div class="position-relative d-inline-block" style="cursor: pointer;" onclick="syncProfileRow({{ $contact->id }})" id="avatar-container-{{ $contact->id }}">
                                            @if($contact->profile_url)
                                                <img alt="" src="{{ $contact->profile_url }}" id="img-{{ $contact->id }}" class="rounded-circle shadow-sm border" style="width: 40px; height: 40px; object-fit: cover;">
                                            @else
                                                <div class="bg-light rounded-circle d-flex align-items-center justify-content-center border" style="width: 40px; height: 40px;" id="placeholder-{{ $contact->id }}">
                                                    <i class="bi bi-person text-secondary" style="font-size: 1.2rem;"></i>
                                                </div>
                                            @endif
                                            {{-- Subtle row loader --}}
                                            <div id="loader-{{ $contact->id }}" class="position-absolute top-50 start-50 translate-middle d-none">
                                                <div class="spinner-border spinner-border-sm text-primary" role="status"></div>
                                            </div>
                                        </div>
                                    </td>
                                    <td>
                                        <div class="fw-bold text-dark d-block">{{ $contact->name }}</div>
                                        @if($contact->lid)
                                        <span class="badge bg-light text-primary border fw-normal" style="font-size: 0.65rem;">
                                            <i class="bi bi-tag-fill me-1"></i>{{ $contact->lid }}
                                        </span>
                                        @endif
                                    </td>
                                    <td>
                                        <div class="d-flex flex-column">
                                            <a href="https://wa.me/{{ preg_replace('/\D/', '', $contact->contact) }}" target="_blank" class="text-decoration-none small fw-bold text-success">
                                                <i class="bi bi-whatsapp me-1"></i>{{ $contact->contact }}
                                            </a>
                                            <span class="text-muted x-small">{{ $contact->email ?? '---' }}</span>
                                            <span class="x-small"><span class="badge text-bg-light border">{{ \App\Services\Contacts\Lifecycle::labels()[$contact->lifecycle_stage ?: 'lead'] }}</span></span>
                                        </div>
                                    </td>
                                    <td class="text-center">
                                        @php $tierColor = ['hot' => 'danger', 'warm' => 'warning', 'cold' => 'info', 'frozen' => 'secondary'][$contact->scoreTier()]; @endphp
                                        <span class="badge bg-{{ $tierColor }} rounded-pill" title="{{ $contact->score_locked ? __('Set manually') : __('Automatic score') }}">{{ (int) $contact->score }}@if($contact->score_locked) <i class="bi bi-lock-fill"></i>@endif</span>
                                    </td>
                                    <td class="text-center" id="status-cell-{{ $contact->id }}">
                                        @if($contact->status === 'ativo')
                                        <span class="badge bg-success-soft text-success rounded-pill px-3">{{ __('Active') }}</span>
                                        @elseif($contact->status === 'no-whatsapp')
                                        <span class="badge bg-danger-soft text-danger rounded-pill px-3">{{ __('No-WA') }}</span>
                                        @else
                                        <span class="badge bg-secondary-soft text-secondary rounded-pill px-3" @if($contact->deactivated_reason) title="{{ __('Deactivated automatically: messages were never delivered') }}" @endif>{{ $contact->status }}</span>
                                        @endif
                                    </td>
                                    <td class="text-center">
                                        <div class="btn-group btn-group-sm shadow-sm border rounded bg-white">
                                            <a class="btn btn-white border-end" href="{{ route('contacts.show',$contact->id) }}" title="View"><i class="bi bi-eye"></i></a>
                                            <a class="btn btn-white border-end text-primary" href="{{ route('contacts.edit',$contact->id) }}" title="Edit"><i class="bi bi-pencil"></i></a>
                                            <form action="{{ route('contacts.destroy',$contact->id) }}" method="POST" style="display:inline">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="btn btn-white text-danger" onclick="return confirm('Delete contact?')"><i class="bi bi-trash"></i></button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                                @empty
                                <tr><td colspan="7" class="text-center py-5 text-muted">{{ __('No contacts found.') }}</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="py-4 d-flex justify-content-center border-top bg-light">
                    {{ $contacts->appends(request()->query())->links('pagination::bootstrap-4') }}
                </div>
            </div>
        </div>
    </div>

    @teamcan('team')
    <details class="mt-4 border border-danger-subtle rounded p-3">
        <summary class="text-danger fw-semibold">{{ __('Danger zone') }}</summary>
        <form method="POST" action="{{ route('contacts.clear') }}" class="mt-3 d-flex flex-wrap gap-2 align-items-center" onsubmit="return confirm(@js(__('Delete every contact of the account?')))">
            @csrf
            <span class="small text-muted">{{ __('Removes every contact. Contacts with message history are kept.') }}</span>
            <input type="text" name="confirm" class="form-control form-control-sm" style="max-width: 11rem" placeholder="{{ __('Type DELETE to confirm.') }}" autocomplete="off" required>
            <button type="submit" class="btn btn-danger btn-sm"><i class="bi bi-trash"></i> {{ __('Clear all contacts') }}</button>
        </form>
        @error('confirm')<div class="text-danger small mt-2">{{ $message }}</div>@enderror
    </details>
    @endteamcan
</div>

<script>
    // Per-row photo sync
    async function syncProfileRow(id) {
        const loader = document.getElementById(`loader-${id}`);
        const container = document.getElementById(`avatar-container-${id}`);
        const statusCell = document.getElementById(`status-cell-${id}`);
        
        loader.classList.remove('d-none');
        container.style.opacity = '0.5';

        try {
            const response = await fetch(`/contact/photo/${id}`);
            const photoUrl = await response.text();

            if (photoUrl && photoUrl !== '') {
                container.innerHTML = `<img alt="" src="${photoUrl}" class="rounded-circle shadow-sm border" style="width: 40px; height: 40px; object-fit: cover;">`;
                statusCell.innerHTML = `<span class="badge bg-success-soft text-success rounded-pill px-3">Active</span>`;
            } else {
                statusCell.innerHTML = `<span class="badge bg-danger-soft text-danger rounded-pill px-3">No-WA</span>`;
            }
        } catch (error) {
            console.error('Error:', error);
        } finally {
            loader.classList.add('d-none');
            container.style.opacity = '1';
        }
    }

    function toggleSelectAll(checked) {
        document.querySelectorAll('.contact-checkbox').forEach(cb => cb.checked = checked);
        document.getElementById('selectAll').checked = checked;
        updateBulkBar();
    }

    function updateBulkBar() {
        const selected = document.querySelectorAll('.contact-checkbox:checked');
        const bar = document.getElementById('bulkActionsBar');
        const countSpan = document.getElementById('selectedCount');

        if (selected.length > 0) {
            bar.classList.remove('d-none');
            countSpan.innerText = selected.length;
        } else {
            bar.classList.add('d-none');
        }
    }

    function submitBulkUpdate(action) {
        const ids = Array.from(document.querySelectorAll('.contact-checkbox:checked')).map(cb => cb.value);
        if (ids.length === 0) return;
        const sel = document.getElementById('bulkCompany');
        if (action === 'company' && (!sel || sel.value === '')) return;
        const st = document.getElementById('bulkStage');
        if (action === 'lifecycle' && (!st || st.value === '')) return;
        if (action === 'optout' && !confirm(@json(__('Mark the selected contacts as opted out?')))) return;
        const f = document.getElementById('bulkActionForm');
        f.action = "{{ route('contacts.bulk-update') }}";
        document.getElementById('bulkIdsInput').value = JSON.stringify(ids);
        f.insertAdjacentHTML('beforeend', '<input type="hidden" name="action" value="' + action + '"><input type="hidden" name="company_id" value="' + (action === 'company' ? sel.value : '') + '"><input type="hidden" name="stage" value="' + (action === 'lifecycle' ? (st.value === '-' ? '' : st.value) : '') + '">');
        f.submit();
    }

    function submitBulk(action) {
        const ids = Array.from(document.querySelectorAll('.contact-checkbox:checked')).map(cb => cb.value);
        if (ids.length === 0) return;

        let confirmMsg = (action === 'delete') 
            ? `Remove ${ids.length} contacts?` 
            : `Change status for ${ids.length} contacts to '${action}'?`;

        if (!confirm(confirmMsg)) return;

        document.getElementById('bulkActionForm').action = (action === 'delete') 
            ? "{{ route('contacts.bulk-delete') }}" 
            : "{{ route('contacts.bulk-status') }}";
            
        document.getElementById('bulkIdsInput').value = JSON.stringify(ids);
        document.getElementById('bulkStatusInput').value = action;
        document.getElementById('bulkActionForm').submit();
    }
</script>

<style>
    .x-small { font-size: 0.7rem; }
    .bg-success-soft { background-color: #e8f5e9; color: #2e7d32; }
    .bg-danger-soft { background-color: #ffebee; color: #c62828; }
    .bg-secondary-soft { background-color: #f5f5f5; color: #757575; }
    .btn-white { background: white; border: none; }
    .btn-white:hover { background: #f8f9fa; }
    .spinner-border-sm { width: 1rem; height: 1rem; border-width: 0.15em; }
</style>
@endsection