<x-layouts.admin title="{{ __('PTP Radio Generator') }}" heading="{{ __('Tools') }}" subheading="{{ __('Configure a MikroTik point-to-point wireless bridge link -- generates a script for both radios, RouterOS 6 or 7, no MMS Radius account, RADIUS, or WireGuard involved.') }}">
    <x-admin.tools-tabs active="ptp" />

    <livewire:admin.standalone-ptp-generator />
</x-layouts.admin>
