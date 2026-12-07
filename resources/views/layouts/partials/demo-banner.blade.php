@if (config('demo.enabled'))
    <div role="region" aria-label="{{ __('Demo mode') }}" style="position: relative; background: #fff3cd; color: #664d03; border-bottom: 1px solid #ffecb5; font-size: .85rem; padding: .35rem 1rem; text-align: center;">
        <strong>{{ __('Demo mode') }}</strong> — {{ __('made-up data; nothing is sent to real customers.') }}
        @guest
            <span class="d-block mt-1">{{ __('Sign in with') }} <code>demo@sama.demo</code> / <code>{{ config('demo.password') }}</code>
                ({{ __('owner') }}) · rafael, beatriz, camila, diego, fernanda, lucas, paulo <code>@sama.demo</code> ({{ __('one login for each team role') }})</span>
        @endguest
    </div>
@endif
