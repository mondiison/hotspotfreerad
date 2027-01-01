<x-layouts.admin title="{{ __('Packages') }}" heading="{{ __('Packages') }}" subheading="{{ __('Internet plans synced as RADIUS group profiles.') }}">
    <x-app.switcher :items="[['Vouchers', 'admin.vouchers.index', 'admin.vouchers.*'], ['Plans', 'admin.packages.index', 'admin.packages.*']]" />
    <livewire:admin.packages-index :filters="$filters ?? []" />
</x-layouts.admin>
