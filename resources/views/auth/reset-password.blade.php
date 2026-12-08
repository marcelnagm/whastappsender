@extends('layouts.auth-master')

@section('title', __('Choose a new password'))

@section('content')
<div class="card shadow-lg border-0 rounded-lg">
    <div class="card-body p-5">
        <div class="text-center mb-4">
            <h2 class="fw-bold">{{ __('Choose a new password') }}</h2>
        </div>

        <form method="post" action="{{ route('password.store') }}">
            @csrf
            <input type="hidden" name="token" value="{{ $token }}">

            @include('layouts.partials.messages')

            <div class="form-floating mb-3">
                <input type="email" class="form-control border-0 bg-light" id="resetEmail" name="email"
                       value="{{ old('email', $email) }}" placeholder="{{ __('Email') }}" required autocomplete="email">
                <label for="resetEmail">{{ __('Email') }}</label>
                @if ($errors->has('email'))
                    <small class="text-danger">{{ $errors->first('email') }}</small>
                @endif
            </div>

            <div class="form-floating mb-3">
                <input type="password" class="form-control border-0 bg-light" id="resetPassword" name="password"
                       placeholder="{{ __('New password') }}" required minlength="8" autocomplete="new-password" autofocus>
                <label for="resetPassword">{{ __('New password') }}</label>
                @if ($errors->has('password'))
                    <small class="text-danger">{{ $errors->first('password') }}</small>
                @endif
            </div>

            <div class="form-floating mb-4">
                <input type="password" class="form-control border-0 bg-light" id="resetPasswordConfirm" name="password_confirmation"
                       placeholder="{{ __('Confirm new password') }}" required minlength="8" autocomplete="new-password">
                <label for="resetPasswordConfirm">{{ __('Confirm new password') }}</label>
            </div>

            <button class="btn btn-primary btn-lg w-100 shadow-sm fw-bold py-3" type="submit">{{ __('Reset password') }}</button>
        </form>
    </div>
    <div class="card-footer bg-white border-0 text-center pb-4">
        <a href="{{ route('login') }}">{{ __('Back to sign in') }}</a>
    </div>
</div>
@endsection
