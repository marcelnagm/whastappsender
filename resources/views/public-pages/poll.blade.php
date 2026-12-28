<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex">
  <title>{{ $poll->title }}</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<main class="container py-4" style="max-width:640px">
  <h1 class="h3">{{ $poll->title }}</h1>
  @if ($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
  @if ($poll->chosen)<div class="alert alert-success">{{ $poll->chosen->format('d/m/Y H:i') }}</div>
  @elseif (session('done'))<div class="alert alert-success">{{ __('Thank you for your answer.') }}</div>
  @else
    <form method="POST" class="card card-body gap-2">@csrf
      <input name="name" class="form-control" required maxlength="120" placeholder="{{ __('Name') }}">
      @foreach ($poll->options as $i => $o)<label><input type="checkbox" name="choices[]" value="{{ $i }}"> {{ \Illuminate\Support\Carbon::parse($o)->format('d/m/Y H:i') }}</label>@endforeach
      <button class="btn btn-primary">{{ __('Send') }}</button>
    </form>
  @endif
</main>
</body>
</html>
