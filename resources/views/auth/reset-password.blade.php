<x-layouts.auth title="{{ __('Choose a new password') }}" heading="{{ __('Choose a new password') }}" subheading="{{ __('Use at least 8 characters.') }}">
    <form method="POST" action="{{ route('password.update') }}" x-data="{ busy: false }" x-on:submit="busy = true" class="space-y-5">
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">

        <x-auth.field name="email" type="email" label="{{ __('Email') }}" :value="old('email', $email)" required autocomplete="email" />
        <x-auth.field name="password" type="password" label="{{ __('New password') }}" required autofocus autocomplete="new-password" />
        <x-auth.field name="password_confirmation" type="password" label="{{ __('Confirm new password') }}" required autocomplete="new-password" />

        <x-auth.submit>{{ __('Update password') }}</x-auth.submit>
    </form>

    <p class="mt-6 text-center text-sm text-zinc-600 dark:text-zinc-400">
        <a href="{{ route('login') }}" class="link hover:underline">{{ __('Back to sign in') }}</a>
    </p>
</x-layouts.auth>
