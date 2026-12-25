<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>{{ $article ? $article->title . ' · ' : '' }}{{ $center->title }}</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<main class="container py-4" style="max-width:760px">
  <h1 class="h3"><a class="text-decoration-none text-dark" href="{{ route('help.index', $center->slug) }}">{{ $center->title }}</a></h1>
  @if ($center->intro)<p class="text-muted">{{ $center->intro }}</p>@endif
  @if ($article)
    <article class="card card-body">
      <h2 class="h4">{{ $article->title }}</h2>
      <div style="white-space:pre-line">{{ $article->body }}</div>
    </article>
    <a class="d-inline-block mt-3" href="{{ route('help.index', $center->slug) }}">{{ __('All articles') }}</a>
  @else
    <form method="GET" class="mb-3"><input name="q" value="{{ $q }}" class="form-control form-control-lg" placeholder="{{ __('Search') }}" maxlength="100"></form>
    <div class="list-group">
      @forelse ($articles as $a)
        <a class="list-group-item list-group-item-action" href="{{ route('help.show', [$center->slug, $a->id]) }}">{{ $a->title }}</a>
      @empty
        <div class="list-group-item text-muted">{{ __('No articles found.') }}</div>
      @endforelse
    </div>
    <div class="mt-3">{{ $articles->links() }}</div>
  @endif
</main>
</body>
</html>
