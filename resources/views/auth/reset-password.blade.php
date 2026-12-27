<x-layouts.auth title="Choose a new password" heading="Choose a new password" subheading="Use at least 8 characters.">
    <form method="POST" action="{{ route('password.update') }}" x-data="{ busy: false }" x-on:submit="busy = true" class="space-y-5">
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">

        <x-auth.field name="email" type="email" label="Email" :value="old('email', $email)" required autocomplete="email" />
        <x-auth.field name="password" type="password" label="New password" required autofocus autocomplete="new-password" />
        <x-auth.field name="password_confirmation" type="password" label="Confirm new password" required autocomplete="new-password" />

        <x-auth.submit>Update password</x-auth.submit>
    </form>

    <p class="mt-6 text-center text-sm text-zinc-600 dark:text-zinc-400">
        <a href="{{ route('login') }}" class="link hover:underline">Back to sign in</a>
    </p>
</x-layouts.auth>
