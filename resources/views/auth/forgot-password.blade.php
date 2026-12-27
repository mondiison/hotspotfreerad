<x-layouts.auth title="Reset password" heading="Reset your password" subheading="Enter your email and we'll send you a link to set a new password.">
    <form method="POST" action="{{ route('password.email') }}" x-data="{ busy: false }" x-on:submit="busy = true" class="space-y-5">
        @csrf

        <x-auth.field name="email" type="email" label="Email" :value="old('email')" required autofocus autocomplete="email" />

        <x-auth.submit>Send reset link</x-auth.submit>
    </form>

    <p class="mt-6 text-center text-sm text-zinc-600 dark:text-zinc-400">
        Remembered it? <a href="{{ route('login') }}" class="link hover:underline">Back to sign in</a>
    </p>
</x-layouts.auth>
