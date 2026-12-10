{{-- /login (ADR 0009): e-mail + password first, the other ways in clearly secondary under "Citi veidi". --}}
<div class="stack-lg">
    @if (session('status') === 'signed_out')
        <x-ui.banner variant="info" icon="log-in">{{ __('auth.email.signed_out') }}</x-ui.banner>
    @elseif (session('status') === 'form_expired')
        <x-ui.banner variant="info" icon="refresh-cw" data-testid="form-expired">{{ __('auth.password.form_expired') }}</x-ui.banner>
    @endif

    <section class="stack">
        <h1 class="page-title">{{ __('auth.login') }}</h1>
        <p class="lead">{{ __('auth.password.lead') }}</p>
    </section>

    {{-- Native POST: password managers, no JavaScript needed, the password never becomes a Livewire property. --}}
    <form method="POST" action="{{ route('login.password') }}" class="card stack" novalidate wire:key="login-password-form"
          data-testid="password-form">
        @csrf
        <x-ui.field id="email" :label="__('auth.email.label')">
            <input id="email" name="email" type="email" value="{{ $email }}" class="input" autocomplete="username webauthn"
                   inputmode="email" maxlength="254" required autocapitalize="none" spellcheck="false">
        </x-ui.field>
        <x-auth.password-field id="password" name="password" :label="__('auth.password.label')" :error="$errors->first('password')" required />
        {{-- An unchecked checkbox is not submitted at all: send 0 first so it never defaults to "remember". --}}
        <input type="hidden" name="remember" value="0">
        <label class="choice font-normal">
            <input type="checkbox" name="remember" value="1" @checked($remember) class="size-5 accent-(--color-accent)">
            <span>{{ \App\Auth\RememberDefault::label(request()) }}</span>
        </label>
        <button type="submit" class="btn btn-primary btn-block" data-requires-online>{{ __('auth.login') }}</button>
        <a href="{{ route('login.forgot') }}" class="btn-link self-center" data-testid="forgot-link">{{ __('auth.password.forgot') }}</a>
    </form>

    {{-- Clearly secondary: the other ways in. --}}
    <section class="stack" aria-labelledby="other-ways-h" data-testid="other-ways">
        <h2 id="other-ways-h" class="text-base font-semibold muted">{{ __('auth.other_ways') }}</h2>
        <div class="card stack">
            <x-auth.passkey-button :autofill="true" wire:key="login-passkey" />
            <a href="{{ route('login.email') }}" class="btn btn-block" data-testid="login-email-code">
                <x-lucide-mail class="size-5" aria-hidden="true" /> {{ __('auth.email_code_way') }}
            </a>
            <a href="{{ route('login.pin') }}" class="btn btn-block" data-testid="login-pin">
                <x-lucide-key-round class="size-5" aria-hidden="true" /> {{ __('auth.pin_way') }}
            </a>
            <a href="{{ route('join') }}" class="btn-link self-center">{{ __('landing.have_code') }}</a>
        </div>
    </section>
</div>
