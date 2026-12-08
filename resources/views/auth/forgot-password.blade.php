@extends('layouts.auth-master')

@section('title', __('Forgot your password?'))

@section('content')
<div class="card shadow-lg border-0 rounded-lg">
    <div class="card-body p-5">
        <div class="text-center mb-4">
            <h2 class="fw-bold">{{ __('Forgot your password?') }}</h2>
            <p class="text-muted">{{ __('Enter your account email and we will send you a link to choose a new password.') }}</p>
        </div>

        <form method="post" action="{{ route('password.email') }}">
            @csrf

            @include('layouts.partials.messages')

            <div class="form-floating mb-4">
                <input type="email" class="form-control border-0 bg-light" id="resetEmail" name="email"
                       value="{{ old('email') }}" placeholder="{{ __('Email') }}" required autofocus autocomplete="email">
                <label for="resetEmail">{{ __('Email') }}</label>
                @if ($errors->has('email'))
                    <small class="text-danger">{{ $errors->first('email') }}</small>
                @endif
            </div>

            <button class="btn btn-primary btn-lg w-100 shadow-sm fw-bold py-3" type="submit">{{ __('Send reset link') }}</button>
        </form>
    </div>
    <div class="card-footer bg-white border-0 text-center pb-4">
        <a href="{{ route('login') }}">{{ __('Back to sign in') }}</a>
    </div>
</div>
@endsection
