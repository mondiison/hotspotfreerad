<x-layouts.auth title="{{ __('Two-step sign in') }}" eyebrow="Two-step sign in" heading="{{ __('Enter your code') }}" subheading="{{ __('Open your authenticator app and enter the 6-digit code.') }}">
    <form method="POST" action="{{ route('two-factor.login') }}" x-data="{ busy: false, recovery: {{ $errors->has('recovery_code') ? 'true' : 'false' }} }" x-on:submit="busy = true" class="space-y-5">
        @csrf

        <div x-show="! recovery">
            <x-auth.field name="code" label="{{ __('Authenticator code') }}" inputmode="numeric" autocomplete="one-time-code" autofocus class="text-center font-mono text-lg tracking-[0.4em]" />
        </div>

        <div x-show="recovery" x-cloak>
            <x-auth.field name="recovery_code" label="{{ __('Recovery code') }}" autocomplete="one-time-code" />
        </div>

        <x-auth.submit>{{ __('Verify and continue') }}</x-auth.submit>

        <button type="button" x-on:click="recovery = ! recovery" class="link block w-full text-center text-sm hover:underline">
            <span x-show="! recovery">{{ __('Lost your phone? Use a recovery code') }}</span>
            <span x-show="recovery" x-cloak>{{ __('Use your authenticator code instead') }}</span>
        </button>
    </form>
</x-layouts.auth>
