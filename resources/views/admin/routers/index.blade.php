<x-layouts.admin title="Routers" heading="Routers" subheading="MikroTik NAS devices synced into FreeRADIUS.">
    <x-app.switcher :items="[['Routers', 'admin.routers.index', 'admin.routers.*'], ['Topology', 'admin.topology.index', 'admin.topology.*']]" />
    <livewire:admin.routers-index :filters="$filters ?? []" />
</x-layouts.admin>
