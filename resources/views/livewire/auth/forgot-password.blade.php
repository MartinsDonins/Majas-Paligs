{{-- /login/forgot (ADR 0009): the same answer for every address; the link in the mail is valid once, 60 minutes. --}}
<div class="stack-lg">
    <section class="stack">
        <h1 class="page-title">{{ __('auth.password.forgot_title') }}</h1>
        <p class="lead">{{ __('auth.password.forgot_lead') }}</p>
    </section>

    @if (! $sent)
        <form wire:submit="send" class="card stack" novalidate wire:key="forgot-form">
            <x-ui.field id="email" :label="__('auth.email.label')" :error="$errors->first('email')">
                <input id="email" type="email" wire:model="email" class="input" autocomplete="email" inputmode="email" maxlength="254"
                       autocapitalize="none" spellcheck="false"
                       @error('email') aria-invalid="true" aria-describedby="email-error" @enderror>
            </x-ui.field>
            <button type="submit" class="btn btn-primary btn-block" data-requires-online wire:loading.attr="disabled" wire:target="send">{{ __('auth.password.forgot_send') }}</button>
        </form>
    @else
        <section class="card stack" role="status" wire:key="forgot-sent" data-testid="forgot-sent">
            <x-lucide-mail class="size-10 text-(--color-accent)" aria-hidden="true" />
            <h2 class="text-xl">{{ __('auth.email.sent_title') }}</h2>
            <p>{{ __('auth.password.forgot_sent', ['minutes' => $minutes]) }}</p>
        </section>
        <button type="button" wire:click="again" class="btn-link self-start">{{ __('auth.email.other_address') }}</button>
    @endif

    <div class="card stack">
        <p class="text-sm muted">{{ __('auth.password.forgot_other') }}</p>
        <a href="{{ route('login.email') }}" class="btn btn-block"><x-lucide-mail class="size-5" aria-hidden="true" /> {{ __('auth.email_code_way') }}</a>
        <a href="{{ route('login') }}" class="btn-link self-center">{{ __('auth.password.back_to_login') }}</a>
    </div>
</div>
