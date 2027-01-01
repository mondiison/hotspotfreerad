<x-layouts.admin title="{{ __('Expense Categories') }}" heading="{{ __('Expense Categories') }}" subheading="{{ __('Group expenses into useful operating cost buckets.') }}">
    <livewire:admin.expense-categories-index :filters="$filters ?? []" />
</x-layouts.admin>
