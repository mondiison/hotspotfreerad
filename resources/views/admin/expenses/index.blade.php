<x-layouts.admin title="{{ __('Expenses') }}" heading="{{ __('Expenses') }}" subheading="{{ __('Track operating costs so sales reports can show practical profit.') }}">
    <livewire:admin.expenses-index :filters="request()->query()" />
</x-layouts.admin>
