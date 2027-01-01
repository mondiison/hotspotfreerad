<x-layouts.admin title="{{ __('PPPoE Customers') }}" heading="{{ __('PPPoE Customers') }}" subheading="{{ __('Username and password accounts for wired (PPPoE) customers.') }}">
    @include('admin.partials.nav-group-tabs', ['group' => 'access'])
    <livewire:admin.pppoe-subscribers-index :filters="$filters ?? []" />
</x-layouts.admin>
