<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>{{ __('Unsubscribe') }}</title></head>
<body style="font-family:sans-serif;text-align:center;padding:3rem 1rem">
@if ($done)
  <p>{{ __('Done. You will not receive these messages any more.') }}</p>
@else
  <p>{{ __('Do you want to stop receiving these messages?') }}</p>
  <form method="POST" action="{{ route('email.track.unsubscribe', $token) }}"><button style="padding:.6rem 1.4rem">{{ __('Unsubscribe') }}</button></form>
@endif
</body>
</html>
