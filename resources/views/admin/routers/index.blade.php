<x-layouts.admin title="{{ __('Routers') }}" heading="{{ __('Routers') }}" subheading="{{ __('MikroTik NAS devices synced into FreeRADIUS.') }}">
    <x-app.switcher :items="[['Routers', 'admin.routers.index', 'admin.routers.*'], ['Topology', 'admin.topology.index', 'admin.topology.*']]" />
    <livewire:admin.routers-index :filters="$filters ?? []" />
</x-layouts.admin>
