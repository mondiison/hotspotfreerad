<div class="rounded-lg border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
    <h2 class="font-semibold">{{ __('Pay by bank transfer (for tenants)') }}</h2>
    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
        {{ __('Tenants whose subscription is ending or has lapsed see these details on their Home and Billing pages and in the app, with a button to send you proof of payment on WhatsApp. When they\'ve paid, record it from the tenant\'s page under Tenants.') }}
        {{ __('Leave the bank fields blank to use your platform settlement account, and the WhatsApp number blank to use your website\'s WhatsApp number.') }}
    </p>

    @if ($savedMessage)
        <p class="mt-3 text-sm text-emerald-600 dark:text-emerald-400">{{ $savedMessage }}</p>
    @endif

    <form wire:submit="save" class="mt-4 grid gap-4 md:grid-cols-2">
        <flux:checkbox wire:model="enabled" label="{{ __('Show transfer details to tenants') }}" class="md:col-span-2" />
        <flux:input wire:model="bank_name" label="{{ __('Bank') }}" placeholder="{{ __('e.g. GTBank') }}" />
        <flux:input wire:model="account_number" label="{{ __('Account number') }}" />
        <flux:input wire:model="account_name" label="{{ __('Account name') }}" />
        <flux:input wire:model="whatsapp_number" label="{{ __('WhatsApp number') }}" placeholder="e.g. 08012345678" />
        <flux:textarea wire:model="note" label="{{ __('Note to tenants (optional)') }}" rows="2" class="md:col-span-2" placeholder="{{ __('e.g. Use your business name as the transfer narration.') }}" />
        <div class="md:col-span-2">
            <flux:button type="submit" variant="primary">{{ __('Save') }}</flux:button>
        </div>
    </form>

    <div class="mt-5 border-t border-zinc-100 pt-4 dark:border-zinc-800">
        <p class="text-xs font-semibold uppercase tracking-wide text-zinc-500">{{ __('What tenants see now') }}</p>
        @if ($preview)
            <p class="mt-2 text-sm">{{ $preview['bank_name'] }} · <span class="font-mono">{{ $preview['account_number'] }}</span> · {{ $preview['account_name'] }}</p>
            <p class="mt-1 text-sm text-zinc-500">{{ $preview['whatsapp_number'] ? 'WhatsApp: +'.$preview['whatsapp_number'] : 'No WhatsApp number yet, so no "send proof" button.' }}</p>
        @else
            <p class="mt-2 text-sm text-zinc-500">{{ __('Nothing: either it\'s switched off or no bank account is set (here or as your settlement account).') }}</p>
        @endif
    </div>
</div>
