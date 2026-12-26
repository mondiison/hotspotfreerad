<x-layouts.admin title="Vouchers" heading="Vouchers" subheading="Generate, print, and track prepaid hotspot voucher codes.">
    <x-app.switcher :items="[['Vouchers', 'admin.vouchers.index', 'admin.vouchers.*'], ['Plans', 'admin.packages.index', 'admin.packages.*']]" />
    <livewire:admin.vouchers-index :filters="$filters ?? []" />
</x-layouts.admin>
