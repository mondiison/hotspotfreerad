<x-layouts.admin title="{{ __('Shops') }}" heading="{{ __('Shops') }}" subheading="{{ __('Physical locations owned by tenants.') }}">
    <livewire:admin.shops-index :filters="$filters ?? []" />
</x-layouts.admin>
