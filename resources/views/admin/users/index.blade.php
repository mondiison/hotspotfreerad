<x-layouts.admin title="{{ __('Users') }}" heading="{{ __('Users') }}" subheading="{{ __('Admin accounts that can sign in to manage the platform or tenant workspace.') }}">
    <livewire:admin.users-index :filters="$filters ?? []" />
</x-layouts.admin>
