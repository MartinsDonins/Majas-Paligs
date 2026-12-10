{{-- /login/reset#t=TOKEN (ADR 0009). The token is read from the fragment by Alpine (fragmentAction), the address bar is
     cleared, and it goes to open() as an action argument — it never appears in a URL the server sees. --}}
<div class="stack-lg" x-data="fragmentAction" data-param="t" data-method="open">
    <section class="stack">
        <h1 class="page-title">{{ $setup ? __('auth.password.setup_title') : __('auth.password.reset_title') }}</h1>
    </section>

    @if ($state === 'loading')
        <section class="card stack" role="status" aria-busy="true">
            <p class="muted">{{ __('auth.password.reset_checking') }}</p>
        </section>
    @elseif ($state === 'invalid')
        <x-ui.banner variant="warning" icon="circle-alert">
            <p data-testid="reset-invalid">{{ __('auth.password.reset_invalid') }}</p>
        </x-ui.banner>
        <a href="{{ route('login.forgot') }}" class="btn btn-primary btn-block">{{ __('auth.password.forgot_send') }}</a>
        <a href="{{ route('login') }}" class="btn btn-block">{{ __('auth.password.back_to_login') }}</a>
    @else
        <p class="lead">{{ __('auth.password.reset_lead', ['min' => \App\Auth\WeakPasswordRule::min()]) }}</p>
        <form wire:submit="save" class="card stack" novalidate wire:key="reset-form" data-testid="reset-form">
            <x-auth.password-field id="password" wire:model="password" :label="__('auth.password.new_label')"
                                   autocomplete="new-password" :help="__('auth.password.rules', ['min' => \App\Auth\WeakPasswordRule::min()])"
                                   :error="$errors->first('password')" />
            <x-auth.password-field id="password_confirmation" wire:model="password_confirmation" :label="__('auth.password.repeat_label')"
                                   autocomplete="new-password" />
            <label class="choice font-normal">
                <input type="checkbox" wire:model="remember" class="size-5 accent-(--color-accent)">
                <span>{{ \App\Auth\RememberDefault::label(request()) }}</span>
            </label>
            <button type="submit" class="btn btn-primary btn-block" data-requires-online wire:loading.attr="disabled" wire:target="save">{{ __('auth.password.save_and_login') }}</button>
        </form>
    @endif
</div>
