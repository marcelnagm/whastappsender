<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex">
  <title>{{ $survey->title }}</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<main class="container py-4" style="max-width:640px">
  <h1 class="h3">{{ $survey->title }}</h1>
  @if ($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
  @if (session('done'))<div class="alert alert-success">{{ __('Thank you for your answer.') }}</div>
  @else
    <form method="POST" class="card card-body gap-3">@csrf
      @foreach ($survey->questions as $i => $q)
        <div><label class="form-label">{{ $q['q'] }}</label>
          @if ($q['type'] === 'text')<textarea name="a[{{ $i }}]" class="form-control" maxlength="1000"></textarea>
          @else<div>@foreach ($q['type'] === 'rating' ? ['1', '2', '3', '4', '5'] : $q['options'] as $o)<label class="me-3"><input type="radio" name="a[{{ $i }}]" value="{{ $o }}" required> {{ $o }}</label>@endforeach</div>@endif
        </div>
      @endforeach
      <button class="btn btn-primary">{{ __('Send') }}</button>
    </form>
  @endif
</main>
</body>
</html>
