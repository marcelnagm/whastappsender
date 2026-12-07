@extends('layouts.app-master')

@section('template_title', __('Change password'))

@section('content')
<div class="container py-4">
  <div class="row justify-content-center"><div class="col-md-6 col-lg-5">
    <h1 class="h4 fw-bold mb-3"><i class="bi bi-key text-primary me-2" aria-hidden="true"></i>{{ __('Change password') }}</h1>
    <form method="POST" action="{{ route('account.password.update') }}" class="card shadow-sm p-3">
      @csrf
      <div class="mb-3">
        <label for="current_password" class="form-label">{{ __('Current password') }}</label>
        <input type="password" id="current_password" name="current_password" class="form-control @error('current_password') is-invalid @enderror" autocomplete="current-password" required aria-describedby="current_password_error">
        @error('current_password')<div id="current_password_error" class="invalid-feedback" role="alert">{{ $message }}</div>@enderror
      </div>
      <div class="mb-3">
        <label for="password" class="form-label">{{ __('New password') }}</label>
        <input type="password" id="password" name="password" class="form-control @error('password') is-invalid @enderror" autocomplete="new-password" minlength="8" required aria-describedby="password_error">
        @error('password')<div id="password_error" class="invalid-feedback" role="alert">{{ $message }}</div>@enderror
      </div>
      <div class="mb-3">
        <label for="password_confirmation" class="form-label">{{ __('Confirm new password') }}</label>
        <input type="password" id="password_confirmation" name="password_confirmation" class="form-control" autocomplete="new-password" minlength="8" required>
      </div>
      <button type="submit" class="btn btn-primary">{{ __('Save') }}</button>
    </form>
  </div></div>
</div>
@endsection
