<x-layouts.client title="{{ __('Vouchers') }}">
    <h1 class="mb-1 text-xl font-semibold">{{ __('Vouchers') }}</h1>
    <p class="mb-5 text-sm text-zinc-500">{{ __('Generate and manage prepaid codes for walk-in customers.') }}</p>

    <livewire:client.vouchers-index />
</x-layouts.client>
