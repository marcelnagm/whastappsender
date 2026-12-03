@extends('layouts.app-master')

@section('content')
<link rel="stylesheet" href="{{ url('assets/css/chat.css') }}?v=5">

@if ($instances->isEmpty())
    <div class="alert alert-warning">
        {{ __('You have no WhatsApp instance yet.') }}
        <a href="{{ route('instances.create') }}" class="alert-link">{{ __('Create one') }}</a>
    </div>
@else
<div id="wa-app"
     class="wa-app"
     data-csrf="{{ csrf_token() }}"
     data-instance="{{ $current->id }}"
     data-connected="{{ $current->isConnected() ? 1 : 0 }}"
     data-poll-messages="{{ config('chat.poll_messages_ms') }}"
     data-poll-chats="{{ config('chat.poll_chats_ms') }}"
     data-max-kb="{{ config('chat.max_upload_kb') }}"
     data-url-chats="{{ route('chat.api.chats') }}"
     data-url-open="{{ route('chat.api.open') }}"
     data-url-contacts="{{ route('chat.api.contacts') }}"
     data-url-sync="{{ route('chat.api.sync', $current->id) }}"
     data-url-sync-status="{{ route('chat.api.sync-status', $current->id) }}"
     data-url-instances="{{ url('chat/api/instances') }}"
     data-url-signature="{{ route('chat.api.signature') }}"
     data-signature="{{ $signature }}"
     data-signature-suffix="{{ config('chat.signature_suffix') }}"
     data-url-chat-base="{{ url('chat/api/chats') }}"
     data-url-api-base="{{ url('chat/api') }}"
     data-url-tasks="{{ url('tasks') }}"
     data-url-replies="{{ url('replies') }}"
     data-url-kb="{{ url('kb') }}"
     data-url-message-base="{{ url('chat/api/messages') }}"
     data-url-index="{{ route('chat.index') }}">

    {{-- ============ Sidebar ============ --}}
    <aside class="wa-side" id="wa-side">
        <header class="wa-side-header">
            <div class="wa-instance">
                <i class="bi bi-{{ $current->channelKey() }}"></i>
                @if ($instances->count() > 1)
                    <select id="wa-instance-select" class="form-select form-select-sm" aria-label="{{ __('Instance') }}">
                        @foreach ($instances as $ins)
                            <option value="{{ $ins->id }}" @if($ins->id === $current->id) selected @endif>
                                {{ $ins->channelLabel() }} · {{ $ins->name }}@if($ins->isWhatsapp()) · {{ $ins->instance_name }}@endif
                            </option>
                        @endforeach
                    </select>
                @else
                    <span class="wa-instance-name">{{ $current->name }}@if($current->isWhatsapp()) · {{ $current->instance_name }}@endif</span>
                @endif
            </div>
            <div class="wa-side-actions">
                <div class="wa-sync-wrap">
                    <button type="button" class="wa-icon-btn {{ $signature ? 'wa-on' : '' }}" id="wa-sign" title="{{ __('Signature') }}" aria-haspopup="true"><i class="bi bi-person-badge"></i></button>
                    <div id="wa-sign-menu" class="wa-sync-menu wa-sign-menu d-none">
                        <div class="wa-sync-menu-title">{{ __('Signature on messages sent from the CRM') }}</div>
                        <input type="text" id="wa-sign-input" class="form-control form-control-sm" maxlength="40" value="{{ $signature }}" placeholder="{{ __('Your name (empty = no signature)') }}">
                        <div id="wa-sign-preview" class="wa-sign-preview"></div>
                        <button type="button" id="wa-sign-save" class="btn btn-sm btn-success mt-2 w-100">{{ __('Save') }}</button>
                    </div>
                </div>
                <div class="wa-sync-wrap">
                    <button type="button" class="wa-icon-btn" id="wa-sync" title="{{ __('Import history') }}" aria-haspopup="true"><i class="bi bi-arrow-repeat"></i></button>
                    <div id="wa-sync-menu" class="wa-sync-menu d-none" role="menu">
                        <div class="wa-sync-menu-title">{{ __('Import history from') }}</div>
                        @foreach ($instances->filter->isWhatsapp() as $ins)
                            <button type="button" class="wa-sync-item" role="menuitem" data-instance="{{ $ins->id }}">
                                <i class="bi bi-whatsapp"></i>
                                <span>{{ $ins->name }} · {{ $ins->instance_name }}</span>
                                @if (! $ins->isConnected())<small class="text-muted">{{ __('disconnected') }}</small>@endif
                            </button>
                        @endforeach
                    </div>
                </div>
                <button type="button" class="wa-icon-btn" id="wa-new" title="{{ __('New chat') }}"><i class="bi bi-chat-left-text"></i></button>
            </div>
        </header>

        <div class="wa-search">
            <i class="bi bi-search"></i>
            <input type="search" id="wa-search" placeholder="{{ __('Search or start a new chat') }}" autocomplete="off">
        </div>

        <div class="wa-filter">
            <select id="wa-filter" class="form-select form-select-sm" aria-label="{{ __('Filter conversations') }}">
                <option value="all">{{ __('All conversations') }}</option>
                <option value="mine">{{ __('Assigned to me') }}</option>
                <option value="unassigned">{{ __('Unassigned') }}</option>
                <option value="human">{{ __('Needs a person') }}</option>
                <option value="pending">{{ __('Pending reply') }}</option>
                <option value="waiting">{{ __('Waiting for our answer') }}</option>
                <option value="snoozed">{{ __('Snoozed') }}</option>
            </select>
        </div>

        <div id="wa-newchat" class="wa-newchat d-none">
            <div class="wa-newchat-title">{{ __('New chat') }}</div>
            <input type="search" id="wa-newchat-q" class="form-control form-control-sm" placeholder="{{ __('Name or phone (with country code)') }}" autocomplete="off">
            <div id="wa-newchat-results" class="wa-newchat-results"></div>
            <div class="wa-newchat-hint">{{ __('Example: 5511999990000') }}</div>
        </div>

        <div id="wa-sync-bar" class="wa-sync-bar d-none" role="status" aria-live="polite"></div>

        <div id="wa-chat-list" class="wa-chat-list" role="list"></div>
        <div id="wa-chat-empty" class="wa-empty-list d-none">{{ __('No conversations yet.') }}</div>
    </aside>

    {{-- ============ Conversation ============ --}}
    <section class="wa-main" id="wa-main">
        <div id="wa-placeholder" class="wa-placeholder">
            <i class="bi bi-whatsapp"></i>
            <h2>{{ __('WhatsApp CRM') }}</h2>
            <p>{{ __('Select a conversation to start.') }}</p>
        </div>

        <div id="wa-conversation" class="wa-conversation d-none">
            <header class="wa-conv-header">
                <button type="button" class="wa-icon-btn wa-back" id="wa-back" aria-label="{{ __('Back') }}"><i class="bi bi-arrow-left"></i></button>
                <div class="wa-avatar" id="wa-conv-avatar"></div>
                <div class="wa-conv-title" id="wa-conv-title-box">
                    <div class="wa-conv-name" id="wa-conv-name"></div>
                    <div class="wa-conv-sub" id="wa-conv-sub"></div>
                </div>
                <button type="button" class="wa-icon-btn" id="wa-info-btn" title="{{ __('Contact info') }}"><i class="bi bi-person-lines-fill"></i></button>
            </header>

            <div id="wa-messages" class="wa-messages">
                <div id="wa-load-more" class="wa-load-more d-none">
                    <button type="button" class="btn btn-sm btn-light">{{ __('Load older messages') }}</button>
                </div>
                <div id="wa-messages-inner"></div>
            </div>

            <button type="button" id="wa-scroll-down" class="wa-scroll-down d-none" aria-label="{{ __('Scroll to latest') }}">
                <i class="bi bi-chevron-double-down"></i><span id="wa-scroll-badge" class="d-none"></span>
            </button>

            <div id="wa-reply-bar" class="wa-reply-bar d-none">
                <div class="wa-reply-quote">
                    <div class="wa-reply-who" id="wa-reply-who"></div>
                    <div class="wa-reply-text" id="wa-reply-text"></div>
                </div>
                <button type="button" class="wa-icon-btn" id="wa-reply-cancel" aria-label="{{ __('Cancel') }}"><i class="bi bi-x-lg"></i></button>
            </div>

            <div id="wa-attach-bar" class="wa-attach-bar d-none">
                <div class="wa-attach-preview" id="wa-attach-preview"></div>
                <div class="wa-attach-name" id="wa-attach-name"></div>
                <button type="button" class="wa-icon-btn" id="wa-attach-cancel" aria-label="{{ __('Cancel') }}"><i class="bi bi-x-lg"></i></button>
            </div>

            <footer class="wa-composer">
                <div class="wa-emoji-wrap">
                    <button type="button" class="wa-icon-btn" id="wa-emoji-btn" title="{{ __('Emoji') }}"><i class="bi bi-emoji-smile"></i></button>
                    <div id="wa-emoji-panel" class="wa-emoji-panel d-none"></div>
                </div>
                <button type="button" class="wa-icon-btn" id="wa-attach-btn" title="{{ __('Attach') }}"><i class="bi bi-paperclip"></i></button>
                <input type="file" id="wa-file" class="d-none">

                <div id="wa-recording" class="wa-recording d-none">
                    <button type="button" class="wa-icon-btn text-danger" id="wa-rec-cancel" title="{{ __('Cancel') }}"><i class="bi bi-trash"></i></button>
                    <span class="wa-rec-dot"></span><span id="wa-rec-time">0:00</span>
                </div>

                <textarea id="wa-input" rows="1" placeholder="{{ __('Type a message') }}" maxlength="4096"></textarea>

                <button type="button" class="wa-send" id="wa-mic" title="{{ __('Voice message') }}"><i class="bi bi-mic-fill"></i></button>
                <button type="button" class="wa-send d-none" id="wa-send" title="{{ __('Send') }}"><i class="bi bi-send-fill"></i></button>
            </footer>
        </div>
    </section>

    {{-- ============ CRM side panel ============ --}}
    <aside class="wa-info d-none" id="wa-info">
        <header class="wa-info-header">
            <button type="button" class="wa-icon-btn" id="wa-info-close" aria-label="{{ __('Close') }}"><i class="bi bi-x-lg"></i></button>
            <span>{{ __('Contact info') }}</span>
        </header>
        <div class="wa-info-body" id="wa-info-body"></div>
    </aside>

    <div id="wa-toast" class="wa-toast d-none"></div>
</div>

{{-- Texts used by chat.js --}}
<script>
    window.WA_I18N = {
        today: @json(__('Today')),
        yesterday: @json(__('Yesterday')),
        you: @json(__('You')),
        aiGood: @json(__('Good AI answer')), aiGoodUndo: @json(__('Remove 👍')), aiBad: @json(__('Bad AI answer')), aiBadUndo: @json(__('Remove 👎')),
        aiBadPrompt: @json(__('What was wrong with this answer? (optional)')), aiThanks: @json(__('Thanks, feedback saved')),
        photo: @json(__('Photo')),
        video: @json(__('Video')),
        audio: @json(__('Voice message')),
        document: @json(__('Document')),
        sticker: @json(__('Sticker')),
        contactCard: @json(__('Contact')),
        location: @json(__('Location')),
        deleted: @json(__('This message was deleted')),
        unsupported: @json(__('Message not supported here')),
        retry: @json(__('Failed to send. Click to retry')),
        reply: @json(__('Reply')),
        react: @json(__('React')),
        remove: @json(__('Delete for everyone')),
        confirmDelete: @json(__('Delete this message for everyone?')),
        copy: @json(__('Copy')),
        copied: @json(__('Copied')),
        signOn: @json(__('Signature: :name')),
        signOff: @json(__('No signature')),
        signSaved: @json(__('Signature saved.')),
        signPreview: @json(__('Customers will see:')),
        syncFrom: @json(__('Import history from')),
        linkedTitle: @json(__('Same person on other channels')),
        linkedHelp: @json(__('Link this contact to its Telegram, Instagram, Facebook or TikTok conversation to see them together and reply through any channel.')),
        linkedOpen: @json(__('Open')),
        linkedUnlink: @json(__('Unlink')),
        linkedSearch: @json(__('Search contact by name or number')),
        linkedLink: @json(__('Link')),
        linkedSendVia: @json(__('Send a message through')),
        linkedSendPlaceholder: @json(__('Message')),
        linkedSend: @json(__('Send')),
        linkedSent: @json(__('Message queued.')),
        linkedClosed: @json(__('reply window closed')),
        linkedSaveFirst: @json(__('Save the person as a contact first.')),
        linkedNone: @json(__('No contact found.')),
        linkTitle: @json(__('Unidentified contact')),
        linkHelp: @json(__('WhatsApp did not reveal the phone number of this conversation. Enter it to merge the conversation with that contact; later messages follow automatically.')),
        linkPlaceholder: @json(__('Phone with country code, e.g. 5511999990000')),
        linkButton: @json(__('Link to this number')),
        linkDone: @json(__('Conversation linked.')),
        syncWaiting: @json(__('Import queued, waiting for a queue worker…')),
        syncWorkerHint: @json(__('Still waiting. The import runs in the queue: start the worker (php artisan queue:work --queue=default,disparos,warmup).')),
        syncRunning: @json(__('Importing history…')),
        syncProgress: @json(__(':done of :total conversations · :messages messages')),
        syncDone: @json(__('History imported: :chats conversation(s), :messages message(s).')),
        syncFailed: @json(__('Import failed')),
        syncEmpty: @json(__('Nothing to import: Evolution has no stored messages for this number. New messages will appear as they arrive; older ones only exist if WhatsApp delivered them when the number was paired.')),
        syncStalled: @json(__('The import stopped without finishing. Check the queue worker and try again.')),
        download: @json(__('Download')),
        fileTooBig: @json(__('File is too large.')),
        micDenied: @json(__('Microphone access denied.')),
        micUnsupported: @json(__('Your browser does not support audio recording.')),
        error: @json(__('Something went wrong. Try again.')),
        queued: @json(__('Import started. New conversations will appear shortly.')),
        noResults: @json(__('No results')),
        startChat: @json(__('Start a chat with')),
        inCrm: @json(__('In CRM')),
        notInCrm: @json(__('Not in CRM yet')),
        saveToCrm: @json(__('Save to CRM')),
        save: @json(__('Save')),
        name: @json(__('Name')),
        email: @json(__('Email')),
        phone: @json(__('Phone')),
        status: @json(__('Status')),
        score: @json(__('Score')),
        openContact: @json(__('Open contact')),
        editContact: @json(__('Edit contact')),
        optedOut: @json(__('Opted out (#sair)')),
        aiAuto: @json(__('AI auto-reply')),
        aiPaused: @json(__('Paused for this contact (human handling)')),
        aiActive: @json(__('Active')),
        aiOff: @json(__('Disabled in your profile')),
        pauseAi: @json(__('Pause AI here')),
        resumeAi: @json(__('Resume AI')),
        whatsappName: @json(__('WhatsApp name')),
        typing: @json(__('Type a message')),
        teamTitle: @json(__('Team')),
        followTitle: @json(__('Follow-ups')),
        followPlaceholder: @json(__('What to do (e.g. call back)')),
        followAdd: @json(__('Add follow-up')),
        followSaved: @json(__('Task created.')),
        schedTitle: @json(__('Scheduled messages')),
        schedPlaceholder: @json(__('Message to send later')),
        schedCancelOnReply: @json(__('Cancel if the customer replies first')),
        schedAdd: @json(__('Schedule')),
        schedSaved: @json(__('Message scheduled.')),
        schedMissing: @json(__('Type the message and choose a time.')),
        schedCancel: @json(__('Cancel this message')),
        markDone: @json(__('Mark as done')),
        unassigned: @json(__('Unassigned')),
        assignedTo: @json(__('Handled by')),
        assignToMe: @json(__('Assign to me')),
        cpTitle: @json(__('Sales copilot')),
        transcribe: @json(__('Transcribe audio')),
        transcribing: @json(__('Transcribing...')),
        readProof: @json(__('Read payment proof')),
        readingProof: @json(__('Reading the image...')),
        notProof: @json(__('This image does not look like a payment receipt.')),
        proofFound: @json(__('Payment proof of :a read: see Copilot tools to confirm.')),
        proofMatches: @json(__('matches a deal')),
        translate: @json(__('Translate')),
        translating: @json(__('Translating...')),
        hideTranslation: @json(__('Hide translation')),
        sameLanguage: @json(__('Already in your language')),
        cpCatalog: @json(__('Send catalog')),
        cpBriefing: @json(__('Customer briefing')),
        cpBriefingEmpty: @json(__('Nothing to highlight yet.')),
        cpCatalogSent: @json(__('Catalog sent.')),
        cpSummarize: @json(__('Summarize and suggest next action')),
        cpSentiment: @json(__('Sentiment')),
        cpSent: { positive: @json(__('Positive')), neutral: @json(__('Neutral')), negative: @json(__('Negative')) },
        cpObjections: @json(__('Objections')),
        cpChurn: @json(__('Risk of leaving')),
        cpNext: @json(__('Next action')),
        cpUse: @json(__('Use this reply')),
        cpCopied: @json(__('Reply copied.')),
        cpStale: @json(__('There are newer messages: summarize again to update.')),
        seqTitle: @json(__('Follow-up sequence')),
        seqChoose: @json(__('Choose a sequence')),
        seqStart: @json(__('Start')),
        seqStarted: @json(__('Sequence started.')),
        seqStop: @json(__('Stop this sequence')),
        seqNext: @json(__('next:')),
        optedOut: @json(__('Opted out: receives no campaigns or AI replies')),
        optOutBtn: @json(__('Customer asked to stop (opt out)')),
        optInBtn: @json(__('Opt back in')),
        copyOptOut: @json(__('Copy opt-out link')),
        copied: @json(__('Copied')),
        markPending: @json(__('Mark as pending reply')),
        clearPending: @json(__('Remove pending mark')),
        pendingTitle: @json(__('Pending reply')),
        needsHuman: @json(__('A person was requested')),
        dismissHuman: @json(__('Dismiss request')),
        snoozeTitle: @json(__('Snooze')),
        snoozedUntil: @json(__('Snoozed until')),
        unsnooze: @json(__('Bring back now')),
        closeChat: @json(__('Close conversation')),
        reopenChat: @json(__('Reopen conversation')),
        closedSurvey: @json(__('Conversation closed. Survey sent.')),
        saved: @json(__('Saved.')),
        tagsTitle: @json(__('Labels')),
        addTag: @json(__('Add a label…')),
        newTag: @json(__('New label (Enter)')),
        remove2: @json(__('Remove')),
        dealTitle: @json(__('Deal')),
        createDeal: @json(__('Create deal')),
        dealCreated: @json(__('Deal created.')),
        notesTitle: @json(__('Internal notes')),
        notePlaceholder: @json(__('Only your team sees this. Use @name to notify a colleague.')),
        addNote: @json(__('Add note')),
        confirmNote: @json(__('Delete this note?')),
        settingsTitle: @json(__('Inbox settings')),
        modeLabel: @json(__('New conversations')),
        modeManual: @json(__('Assigned by hand')),
        modeBalanced: @json(__('Distributed to whoever has fewer open')),
        seeLabel: @json(__('Attendants see')),
        seeAll: @json(__('All conversations')),
        seeAssigned: @json(__('Only theirs and unassigned')),
        autoDealChat: @json(__('Open a deal when a new customer writes')),
        autoDealForm: @json(__('Open a deal when a contact form arrives')),
    };
</script>
<script src="{{ url('assets/js/chat.js') }}?v=11"></script>
@endif
@endsection
