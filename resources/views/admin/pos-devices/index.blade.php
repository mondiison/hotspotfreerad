<x-layouts.admin
    title="{{ __('POS Devices') }}"
    heading="{{ __('POS Devices') }}"
    subheading="{{ __('Register POS terminals for password Wi-Fi, app-managed renewal, and RADIUS MAC authentication.') }}"
>
    @include('admin.partials.nav-group-tabs', ['group' => 'access'])
    <livewire:admin.pos-devices-index :filters="$filters ?? []" />
</x-layouts.admin>
