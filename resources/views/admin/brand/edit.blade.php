<x-layouts.admin
    title="{{ __('Brand') }}"
    heading="{{ __('Public Site Brand') }}"
    subheading="{{ __('Customize the tenant public page customers see before they connect or contact support.') }}"
>
    <livewire:admin.tenant-brand-editor :tenant="$tenant" />
</x-layouts.admin>
