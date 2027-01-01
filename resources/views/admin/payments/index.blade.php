<x-layouts.admin title="{{ __('Payments') }}" heading="{{ __('Payments') }}" subheading="{{ __('Customer hotspot payment attempts, confirmations, and provisioning status.') }}">
    @include('admin.partials.nav-group-tabs', ['group' => 'transactions'])
    <livewire:admin.payments-index :filters="$filters ?? []" />
</x-layouts.admin>
