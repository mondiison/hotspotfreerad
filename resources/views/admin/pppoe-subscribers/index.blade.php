<x-layouts.admin title="PPPoE Customers" heading="PPPoE Customers" subheading="Username and password accounts for wired (PPPoE) customers.">
    @include('admin.partials.nav-group-tabs', ['group' => 'access'])
    <livewire:admin.pppoe-subscribers-index :filters="$filters ?? []" />
</x-layouts.admin>
