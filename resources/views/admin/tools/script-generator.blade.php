<x-layouts.admin title="{{ __('Script Generator') }}" heading="{{ __('Tools') }}" subheading="{{ __('Configure any MikroTik router for a standalone hotspot -- no MMS Radius account, RADIUS, or WireGuard involved.') }}">
    <x-admin.tools-tabs active="hotspot" />

    <livewire:admin.standalone-script-generator />
</x-layouts.admin>
