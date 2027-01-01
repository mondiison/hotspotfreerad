<x-layouts.auth title="{{ __('Sign in') }}" heading="{{ __('Welcome back') }}" subheading="{{ __('Sign in to manage your Wi-Fi business.') }}">
    <div x-data="passkeyLogin()">
        <form method="POST" action="{{ route('login.store') }}" x-data="{ busy: false }" x-on:submit="busy = true" class="space-y-5">
            @csrf

            <x-auth.field name="email" type="email" label="{{ __('Email') }}" :value="old('email')" required autofocus autocomplete="email webauthn" />

            <x-auth.field name="password" type="password" label="{{ __('Password') }}" required autocomplete="current-password">
                <x-slot:aside>
                    <a href="{{ route('password.request') }}" class="link text-sm hover:underline">{{ __('Forgot password?') }}</a>
                </x-slot:aside>
            </x-auth.field>

            <label class="flex items-center gap-2.5 text-sm text-zinc-700 dark:text-zinc-300">
                <input type="checkbox" name="remember" value="1" class="size-4 rounded border-zinc-300 dark:border-zinc-600">
                {{ __('Remember this device') }}
            </label>

            <x-auth.submit>{{ __('Sign in') }}</x-auth.submit>
        </form>

        <div class="my-6 flex items-center gap-3">
            <div class="h-px flex-1 bg-zinc-200 dark:bg-zinc-700"></div>
            <span class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('or') }}</span>
            <div class="h-px flex-1 bg-zinc-200 dark:bg-zinc-700"></div>
        </div>

        <button type="button" x-bind:disabled="! supported || loading" x-on:click="verify" class="inline-flex w-full items-center justify-center gap-2 rounded-xl border border-zinc-300 bg-white px-4 py-3 text-sm font-semibold text-zinc-800 transition hover:bg-zinc-50 disabled:cursor-not-allowed disabled:opacity-60 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-200 dark:hover:bg-zinc-800">
            <flux:icon name="key" class="size-4" />
            <span x-show="! loading">{{ __('Sign in with a passkey') }}</span>
            <span x-show="loading" x-cloak>{{ __('Waiting for your device...') }}</span>
        </button>
        <p x-cloak x-show="error" x-text="error" class="mt-2 text-center text-sm text-red-600"></p>
        <p x-cloak x-show="! supported" class="mt-2 text-center text-xs text-zinc-500 dark:text-zinc-400">{{ __('Passkeys are not available in this browser.') }}</p>
    </div>
</x-layouts.auth>
