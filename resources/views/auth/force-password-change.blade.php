<x-layouts.auth title="{{ __('Change password') }}" eyebrow="One more step" heading="{{ __('Set your own password') }}" subheading="{{ __('Replace the temporary password you were given with one only you know.') }}">
    <form method="POST" action="{{ route('password.force-update') }}" x-data="{ busy: false }" x-on:submit="busy = true" class="space-y-5">
        @csrf
        @method('PUT')

        <x-auth.field name="current_password" type="password" label="{{ __('Temporary password') }}" required autofocus autocomplete="current-password" />
        <x-auth.field name="password" type="password" label="{{ __('New password') }}" required autocomplete="new-password" />
        <x-auth.field name="password_confirmation" type="password" label="{{ __('Confirm new password') }}" required autocomplete="new-password" />

        <x-auth.submit>{{ __('Update password') }}</x-auth.submit>
    </form>
</x-layouts.auth>
