@extends('layouts.app-master')

@section('template_title', __('Expenses'))

@section('content')
<div class="container py-4" style="max-width:980px">
  <h4 class="mb-1"><i class="bi bi-receipt me-1"></i> {{ __('Expenses') }}</h4>
  <p class="text-muted small">{{ __("Record sales expenses; an administrator approves them.") }}</p>
  @include('layouts.partials.messages')
  <form method="POST" action="{{ route('expenses.store') }}" class="card p-3 mb-3">@csrf
    <div class="row g-2">
      <div class="col-md-3"><select name="category" class="form-select">@foreach (\App\Services\SalesOps\Expenses::CATEGORIES as $c)<option value="{{ $c }}">{{ __(ucfirst($c)) }}</option>@endforeach</select></div>
      <div class="col-md-2"><input type="number" step="0.01" min="0.01" name="amount" class="form-control" required placeholder="{{ __('Amount') }}"></div>
      <div class="col-md-2"><input type="date" name="spent_on" class="form-control" required value="{{ now()->toDateString() }}"></div>
      <div class="col-md-4"><input name="note" class="form-control" maxlength="300" placeholder="{{ __('Note') }}"></div>
      <div class="col-md-1"><button class="btn btn-primary">{{ __('Save') }}</button></div>
    </div>
  </form>
  <div class="card"><div class="table-responsive"><table class="table align-middle mb-0"><tbody>
    @foreach ($expenses as $e)
      <tr><td>{{ $e['spent_on'] }}</td><td>{{ __(ucfirst($e['category'])) }}<div class="small text-muted">{{ $e['by'] }} {{ $e['note'] }}</div></td><td>{{ number_format($e['amount'], 2) }}</td><td>{{ __(ucfirst($e['status'])) }}</td>
        <td class="text-end text-nowrap">@if ($admin && $e['status'] === 'pending')
          @foreach ([1 => 'success', 0 => 'danger'] as $ok => $color)<form method="POST" action="{{ route('expenses.decide', $e['id']) }}" class="d-inline">@csrf<input type="hidden" name="approve" value="{{ $ok }}"><button class="btn btn-sm btn-outline-{{ $color }}"><i class="bi {{ $ok ? 'bi-check' : 'bi-x' }}"></i></button></form>@endforeach
        @endif</td></tr>
    @endforeach
  </tbody></table></div></div>
</div>
@endsection
