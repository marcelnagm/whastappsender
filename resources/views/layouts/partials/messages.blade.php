@once
{{-- some pages pass their own plain-array $errors to the view: only the validation bag is shown here --}}
@if(isset($errors) && $errors instanceof \Illuminate\Support\ViewErrorBag && count($errors) > 0)
    <div class="alert alert-warning" role="alert">
        <ul class="list-unstyled mb-0">
            @foreach($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    </div>
@endif

@if(Session::get('success', false))
    <?php $data = Session::get('success'); ?>
    @if (is_array($data))
        @foreach ($data as $msg)
            <div class="alert alert-success" role="status">
                <i class="fa fa-check" aria-hidden="true"></i>
                {{ $msg }}
            </div>
        @endforeach
    @else
        <div class="alert alert-success" role="status">
            <i class="fa fa-check" aria-hidden="true"></i>
            {{ $data }}
        </div>
    @endif
@endif
@endonce
