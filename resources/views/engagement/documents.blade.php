@extends('layouts.app-master')

@section('template_title', __('Documents'))

@section('content')
<div class="container py-4" style="max-width:980px">
  <h4 class="mb-1"><i class="bi bi-file-earmark-arrow-up me-1"></i> {{ __('Documents') }}</h4>
  <p class="text-muted small">{{ __("Send sales material as a link and know when it was opened.") }}</p>
  @include('layouts.partials.messages')
  <form method="POST" action="{{ route('documents.store') }}" enctype="multipart/form-data" class="card p-3 mb-3 d-flex flex-row gap-2">@csrf
    <input type="file" name="file" class="form-control" required><button class="btn btn-primary">{{ __('Send') }}</button>
  </form>
  @foreach ($documents as $d)
    <div class="card p-2 mb-2"><div class="d-flex justify-content-between"><b>{{ $d['name'] }}</b>
      <form method="POST" action="{{ route('documents.destroy', $d['id']) }}">@csrf @method('DELETE')<button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button></form></div>
      <form method="POST" action="{{ route('documents.link', $d['id']) }}" class="d-flex gap-2 my-1">@csrf<input name="contact" class="form-control form-control-sm" placeholder="{{ __('Contact phone or e-mail') }}"><button class="btn btn-sm btn-outline-primary">{{ __('Create link') }}</button></form>
      @foreach ($d['links'] as $l)<div class="small text-break">{{ $l['contact'] }} 👁 {{ $l['views'] }} — {{ $l['url'] }}</div>@endforeach
    </div>
  @endforeach
</div>
@endsection
