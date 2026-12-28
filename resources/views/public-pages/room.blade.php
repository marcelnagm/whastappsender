<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex">
  <title>{{ $title }}</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<main class="container py-4" style="max-width:640px">
  <h1 class="h3">{{ $title }}</h1>
  @if ($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
  <p style="white-space:pre-line">{{ $room->message }}</p>
  <div class="card card-body mb-3">
    @foreach ($room->steps as $i => $s)
      <div class="d-flex gap-2 align-items-center">{{ $s['done'] ? '✅' : '⬜' }} <span>{{ $s['title'] }}</span>
        @if ($s['owner'] === 'you')<form method="POST" action="{{ route('rooms.step', [$room->token, $i]) }}" class="ms-auto">@csrf<button class="btn btn-sm btn-outline-primary">{{ $s['done'] ? __('Undo') : __('Done') }}</button></form>@endif</div>
    @endforeach
  </div>
  @foreach ($documents as $d)<a class="btn btn-outline-secondary w-100 mb-2" href="{{ $d['url'] }}">{{ $d['name'] }}</a>@endforeach
</main>
</body>
</html>
