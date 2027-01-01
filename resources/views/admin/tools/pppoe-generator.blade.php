<x-layouts.admin title="{{ __('PPPoE Bandwidth Generator') }}" heading="{{ __('Tools') }}" subheading="{{ __('Configure a RouterOS 6 PPPoE access router behind Starlink with per-client plans and fair sharing -- no MMS Radius account, RADIUS, or WireGuard involved.') }}">
    <x-admin.tools-tabs active="pppoe" />

    <livewire:admin.standalone-pppoe-generator />
</x-layouts.admin>
