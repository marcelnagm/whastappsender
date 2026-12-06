@extends('layouts.app-master')

@section('content')
<div class="container py-4" style="max-width: 720px">
    <a href="{{ route('instances.index') }}" class="small text-decoration-none"><i class="bi bi-arrow-left"></i> {{ __('My instances') }}</a>
    <div class="card border-0 shadow-sm mt-3" style="border-radius: 12px">
        <div class="card-body p-4">
            <div class="d-flex justify-content-between align-items-start mb-3">
                <div>
                    <h4 class="fw-bold mb-1">{{ $instance->name }}</h4>
                    <small class="text-muted font-monospace">{{ $instance->instance_name }}</small>
                </div>
                <span class="badge rounded-pill {{ $instance->status === 'connected' ? 'bg-success' : 'bg-warning text-dark' }}">{{ strtoupper($instance->status) }}</span>
            </div>

            <dl class="row mb-4 small">
                <dt class="col-5 col-md-4 text-muted">{{ __('Channel') }}</dt>
                <dd class="col-7 col-md-8">{{ ucfirst($instance->channel ?: 'whatsapp') }}</dd>
                <dt class="col-5 col-md-4 text-muted">{{ __('Created') }}</dt>
                <dd class="col-7 col-md-8">{{ optional($instance->created_at)->format('d/m/Y H:i') }}</dd>
                @if ($instance->disconnected_at)
                    <dt class="col-5 col-md-4 text-muted">{{ __('Disconnected since') }}</dt>
                    <dd class="col-7 col-md-8 text-danger">{{ $instance->disconnected_at->format('d/m/Y H:i') }}</dd>
                @endif
                <dt class="col-5 col-md-4 text-muted">{{ __('WARMUP ON') }}</dt>
                <dd class="col-7 col-md-8">{{ $instance->warmup ? __('Yes') : __('No') }}</dd>
            </dl>

            @if (($instance->channel ?: 'whatsapp') === 'whatsapp')
                <a href="{{ route('whatsapp.index', $instance->id) }}" class="btn btn-dark btn-sm"><i class="bi bi-qr-code-scan"></i> {{ __('Connect') }}</a>
            @endif
            <a href="{{ route('instances.index') }}" class="btn btn-outline-secondary btn-sm">{{ __('Back') }}</a>
        </div>
    </div>
</div>
@endsection
