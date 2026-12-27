@extends('layouts.app-master')

@section('template_title', __('Customer assets'))

@section('content')
<div class="container py-4" style="max-width:980px">
  <h4 class="mb-1"><i class="bi bi-shield-check me-1"></i> {{ __('Customer assets') }}</h4>
  <p class="text-muted small">{{ __("What each customer bought and until when it is under warranty. A task is created 30 days before it ends.") }}</p>
  @include('layouts.partials.messages')
  <form method="POST" action="{{ route('assets.store') }}" class="card p-3 mb-3">@csrf
    <div class="row g-2">
      <div class="col-md-4"><input name="contact" class="form-control" required placeholder="{{ __('Contact phone or e-mail') }}"></div>
      <div class="col-md-4"><input name="name" class="form-control" required maxlength="160" placeholder="{{ __('Product') }}"></div>
      <div class="col-md-4"><input name="serial" class="form-control" maxlength="80" placeholder="{{ __('Serial number') }}"></div>
      <div class="col-md-4"><label class="small">{{ __('Purchased on') }}</label><input type="date" name="purchased_on" class="form-control"></div>
      <div class="col-md-4"><label class="small">{{ __('Warranty until') }}</label><input type="date" name="warranty_until" class="form-control"></div>
      <div class="col-md-4 d-flex align-items-end"><button class="btn btn-primary">{{ __('Save') }}</button></div>
    </div>
  </form>
  <div class="card"><div class="table-responsive"><table class="table mb-0"><tbody>
    @foreach ($assets as $a)
      <tr><td>{{ $a['name'] }} <span class="text-muted small">{{ $a['serial'] }}</span></td><td>{{ $a['contact'] }}</td><td>{{ $a['warranty_until'] }}</td>
        <td class="text-end"><form method="POST" action="{{ route('assets.destroy', $a['id']) }}">@csrf @method('DELETE')<button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button></form></td></tr>
    @endforeach
  </tbody></table></div></div>
</div>
@endsection
