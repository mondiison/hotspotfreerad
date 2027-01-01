<x-layouts.admin title="{{ __('Tenants') }}" heading="{{ __('Tenants') }}" subheading="{{ __('SaaS customers that own one or more hotspot shops.') }}">
    <livewire:admin.tenants-index :filters="$filters ?? []" />
</x-layouts.admin>
