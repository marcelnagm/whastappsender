<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex">
  <title>{{ $event->name }}</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<main class="container py-4" style="max-width:640px">
  <h1 class="h3">{{ $event->name }}</h1>
  @if ($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
  <p class="text-muted">{{ $event->starts_at->format('d/m/Y H:i') }} · {{ $event->location }}</p>
  <p style="white-space:pre-line">{{ $event->description }}</p>
  @if (session('done'))<div class="alert alert-success">{{ __('You are signed up.') }}</div>
  @elseif (!$event->open)<div class="alert alert-warning">{{ __('Sign-up is closed.') }}</div>
  @else
    <form method="POST" class="card card-body gap-2">@csrf
      <input name="name" class="form-control" required maxlength="120" placeholder="{{ __('Name') }}">
      <input type="email" name="email" class="form-control" required maxlength="160" placeholder="E-mail">
      <input name="phone" class="form-control" maxlength="30" placeholder="{{ __('Phone') }}">
      <div class="small text-muted">{{ __('Your details are used to organise this event.') }}</div>
      <button class="btn btn-primary">{{ __('Sign up') }}</button>
    </form>
  @endif
</main>
</body>
</html>
