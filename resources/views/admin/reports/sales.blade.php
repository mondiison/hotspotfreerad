<x-layouts.admin title="{{ __('Sales Report') }}" heading="{{ __('Sales Report') }}" subheading="{{ __('Successful hotspot sales by date range and period.') }}">
    @include('admin.partials.nav-group-tabs', ['group' => 'transactions'])
    <livewire:admin.sales-report :filters="$filters ?? []" />
</x-layouts.admin>
