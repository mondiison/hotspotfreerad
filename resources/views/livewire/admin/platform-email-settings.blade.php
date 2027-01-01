<div class="max-w-2xl rounded-lg border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
    <p class="text-sm text-zinc-600 dark:text-zinc-400">
        {{ __('Turn off a kind of email for everyone to cut down how much mail the platform sends. In-app and push notifications keep working either way, and each person\'s own email switch still applies on top of this.') }}
        {{ __('Service alerts (RADIUS or the queue worker down) and account emails (new tenant passwords, password resets) are always sent.') }}
    </p>

    @if ($savedMessage)
        <p class="mt-3 text-sm text-emerald-600 dark:text-emerald-400">{{ $savedMessage }}</p>
    @endif

    <form wire:submit="save" class="mt-4 space-y-4">
        @foreach ($catalog as $key => $meta)
            <flux:switch wire:model="emails.{{ $key }}" label="{{ $meta['label'] }}" description="{{ $meta['description'] }}" />
        @endforeach
        <flux:button type="submit" variant="primary">{{ __('Save') }}</flux:button>
    </form>
</div>
