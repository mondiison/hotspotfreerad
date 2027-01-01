<x-layouts.admin
    title="{{ __('Wallet') }}"
    heading="{{ __('Wallet') }}"
    subheading="{{ __('Customer payments collected through the platform gateway, and your withdrawal history.') }}"
>
    <livewire:admin.wallet-index :tenant="$tenant" />
</x-layouts.admin>
