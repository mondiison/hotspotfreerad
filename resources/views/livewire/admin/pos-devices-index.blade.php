<div>
    <div class="mb-4 flex flex-col justify-between gap-3 sm:flex-row sm:items-center">
        <p class="text-sm text-zinc-500 dark:text-zinc-400">{{ __('POS devices use the POS SSID/VLAN and are renewed from here without sharing customer hotspot passwords.') }}</p>
        <div class="flex flex-wrap gap-2">
            <flux:button href="{{ route('admin.packages.index', ['service' => 'hotspot_capable']) }}" wire:navigate variant="outline" icon="radio">
                {{ __('POS Plans') }}
            </flux:button>
            <flux:button type="button" wire:click="create" variant="primary" icon="plus" wire:loading.attr="disabled" wire:target="create">
                {{ __('Add POS Device') }}
            </flux:button>
        </div>
    </div>

    @if ($savedMessage)
        <div class="mb-4 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
            {{ $savedMessage }}
        </div>
    @endif

    {{-- 2026-12-14: one shared, auto-fitting rule replaces this page's own
         hand-tuned breakpoints -- see payments-index.blade.php's comment. --}}
    <section class="mb-4 grid gap-3 grid-cols-[repeat(auto-fit,minmax(170px,1fr))]">
        @foreach ([
            ['key' => '', 'label' => __('Devices'), 'value' => $summary['total'], 'hint' => __('All matching POS terminals')],
            ['key' => 'online', 'label' => __('Connected now'), 'value' => $summary['online'], 'hint' => __('Online on the POS network')],
            ['key' => 'active', 'label' => __('Active'), 'value' => $summary['active'], 'hint' => __('Can authenticate now')],
            ['key' => 'expiring_soon', 'label' => __('Due soon'), 'value' => $summary['expiring_soon'], 'hint' => __('Expires within 7 days')],
            ['key' => 'expired', 'label' => __('Expired'), 'value' => $summary['expired'], 'hint' => __('Needs renewal')],
            ['key' => 'disabled', 'label' => __('Disabled'), 'value' => $summary['disabled'], 'hint' => __('Blocked from RADIUS')],
            ['key' => 'unsynced', 'label' => __('Unsynced'), 'value' => $summary['unsynced'], 'hint' => __('Not pushed to RADIUS')],
        ] as $stat)
            <button
                type="button"
                wire:click="$set('status', '{{ $stat['key'] }}')"
                wire:loading.attr="disabled"
                wire:target="status"
                class="rounded-lg border px-4 py-3 text-left shadow-sm transition hover:border-zinc-400 dark:hover:border-zinc-500 {{ $status === $stat['key'] ? 'border-zinc-950 bg-zinc-950 text-white dark:border-zinc-700 dark:bg-zinc-800' : 'border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 text-zinc-950 dark:text-zinc-100' }}"
            >
                <span class="block text-xs font-medium uppercase {{ $status === $stat['key'] ? 'text-zinc-300 dark:text-zinc-600' : 'text-zinc-500 dark:text-zinc-400' }}">{{ $stat['label'] }}</span>
                <span class="mt-2 block text-2xl font-semibold">{{ number_format($stat['value']) }}</span>
                <span class="mt-1 block text-xs {{ $status === $stat['key'] ? 'text-zinc-300 dark:text-zinc-600' : 'text-zinc-500 dark:text-zinc-400' }}">{{ $stat['hint'] }}</span>
            </button>
        @endforeach
    </section>

    @php
        $posStatusLabels = [
            'online' => 'Connected now',
            'active' => 'Active',
            'expiring_soon' => 'Expiring within 7 days',
            'expired' => 'Expired',
            'disabled' => 'Disabled',
            'unsynced' => 'Unsynced to RADIUS',
        ];
        $posActiveFilters = [];
        if (filled($search)) {
            $posActiveFilters[] = ['label' => 'Search: "'.$search.'"', 'clear' => "\$set('search', '')"];
        }
        if (filled($status)) {
            $posActiveFilters[] = ['label' => 'Status: '.($posStatusLabels[$status] ?? $status), 'clear' => "\$set('status', '')"];
        }
    @endphp

    <x-admin.filter-bar modal-name="filters-pos-devices" :active="$posActiveFilters">
        <div class="sm:col-span-2">
            <flux:input wire:model.live.debounce.350ms="search" icon="magnifying-glass" placeholder="{{ __('Search device, MAC, owner, phone, shop') }}" />
        </div>
        <flux:select wire:model.live="status">
            <flux:select.option value="">{{ __('All statuses') }}</flux:select.option>
            <flux:select.option value="online">{{ __('Connected now') }}</flux:select.option>
            <flux:select.option value="active">{{ __('Active') }}</flux:select.option>
            <flux:select.option value="expiring_soon">{{ __('Expiring within 7 days') }}</flux:select.option>
            <flux:select.option value="expired">{{ __('Expired') }}</flux:select.option>
            <flux:select.option value="disabled">{{ __('Disabled') }}</flux:select.option>
            <flux:select.option value="unsynced">{{ __('Unsynced to RADIUS') }}</flux:select.option>
        </flux:select>
        <flux:button type="button" variant="outline" icon="x-mark" class="w-full sm:col-span-2" wire:click="clearFilters" x-on:click="$flux.modal('filters-pos-devices').close()" wire:loading.attr="disabled" wire:target="clearFilters,search,status">
            {{ __('Reset') }}
        </flux:button>
    </x-admin.filter-bar>

    <div wire:loading.flex wire:target="search,status,clearFilters,save,delete,renew,sync" class="mt-4 hidden rounded-md border border-sky-200 bg-sky-50 px-4 py-3 text-sm text-sky-800">
        {{ __('Updating POS devices...') }}
    </div>

    <div class="mt-6 overflow-x-auto overflow-y-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900">
        <table class="min-w-[980px] w-full text-left text-sm">
            <thead class="border-b border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 text-zinc-500 dark:text-zinc-400">
                <tr>
                    <x-admin.sortable-th column="created_at" :sort-by="$sortBy" :sort-direction="$sortDirection">{{ __('Device') }}</x-admin.sortable-th>
                    <th class="px-4 py-3 font-medium">{{ __('Owner') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('Package') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('Shop') }}</th>
                    <x-admin.sortable-th column="expires_at" :sort-by="$sortBy" :sort-direction="$sortDirection">{{ __('Status') }}</x-admin.sortable-th>
                    <th class="px-4 py-3 text-right font-medium">{{ __('Actions') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                @forelse ($devices as $device)
                    @php($isActive = $device->isCurrentlyActive())
                    <tr wire:key="pos-device-{{ $device->id }}">
                        <td class="px-4 py-3">
                            <p class="font-medium">{{ $device->device_name }}</p>
                            <p class="mt-1 font-mono text-xs text-zinc-500 dark:text-zinc-400">{{ $device->mac_address }}</p>
                        </td>
                        <td class="px-4 py-3">
                            <p>{{ $device->owner_name ?: 'No owner name' }}</p>
                            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $device->phone ?: 'No phone' }}{{ $device->email ? ' - '.$device->email : '' }}</p>
                        </td>
                        <td class="px-4 py-3">
                            <p class="font-medium">{{ $device->package?->name ?? 'Deleted package' }}</p>
                            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $device->package?->speed_limit_profile ?: 'No speed profile' }}</p>
                        </td>
                        <td class="px-4 py-3">
                            <p>{{ $device->shop?->name ?? 'Deleted shop' }}</p>
                            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $device->shop?->tenant?->company_name }}</p>
                        </td>
                        <td class="px-4 py-3">
                            <flux:badge :color="$isActive ? 'green' : ($device->is_active ? 'amber' : 'zinc')">
                                {{ $isActive ? 'Active' : ($device->is_active ? 'Expired' : 'Disabled') }}
                            </flux:badge>
                            @if (! $device->last_provisioned_at)
                                <flux:badge color="zinc" class="ml-1">{{ __('Unsynced') }}</flux:badge>
                            @endif
                            @if ($connectedSince = $onlineSince->get(strtoupper($device->mac_address)))
                                <flux:badge color="sky" icon="signal" class="ml-1">{{ __('Online') }}</flux:badge>
                                <p class="mt-2 text-xs text-sky-700 dark:text-sky-300">{{ __('Connected since :time', ['time' => \Illuminate\Support\Carbon::parse($connectedSince)->displayTz()->format('M j, g:i A')]) }}</p>
                            @endif
                            @if ($device->expires_at && $device->expires_at->isPast())
                                <p class="mt-2 text-xs font-medium text-amber-700 dark:text-amber-300">Expired {{ $device->expires_at->displayTz()->format('M j, Y g:i A') }} ({{ $device->expires_at->diffForHumans() }})</p>
                            @else
                                <p class="mt-2 text-xs text-zinc-500 dark:text-zinc-400">{{ $device->expires_at ? 'Expires '.$device->expires_at->displayTz()->format('M j, Y g:i A') : 'No expiry set' }}</p>
                            @endif
                            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $device->latestPayment?->paid_at ? 'Last renewed '.$device->latestPayment->paid_at->displayTz()->format('M j, Y') : 'Never renewed' }}{{ $device->payments_count > 1 ? ' - '.$device->payments_count.' payments' : '' }}</p>
                            <p class="mt-1 text-xs text-zinc-400 dark:text-zinc-500">{{ $device->last_provisioned_at ? 'Synced '.$device->last_provisioned_at->diffForHumans() : 'Not synced yet' }}</p>
                        </td>
                        <td class="px-4 py-3">
                            <div class="flex justify-end gap-2">
                                <flux:button type="button" wire:click="edit({{ $device->id }})" wire:loading.attr="disabled" wire:target="edit({{ $device->id }})" variant="outline" size="sm" icon="pencil-square">{{ __('Edit') }}</flux:button>
                                <flux:dropdown>
                                    <flux:button type="button" variant="outline" size="sm" icon="ellipsis-vertical" aria-label="{{ __('More actions') }}" />
                                    <flux:menu>
                                        <flux:menu.item wire:click="renew({{ $device->id }})" icon="arrow-path">{{ __('Renew') }}</flux:menu.item>
                                        <flux:menu.item wire:click="openHistory({{ $device->id }})" icon="clock">{{ __('Renewal history') }}</flux:menu.item>
                                        <flux:menu.item wire:click="sync({{ $device->id }})" icon="cloud-arrow-up">{{ __('Sync') }}</flux:menu.item>
                                        <flux:menu.separator />
                                        <flux:menu.item wire:click="confirmDelete({{ $device->id }})" icon="trash" variant="danger">{{ __('Delete') }}</flux:menu.item>
                                    </flux:menu>
                                </flux:dropdown>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="px-4 py-8 text-center text-zinc-500 dark:text-zinc-400">{{ __('No POS devices found.') }}</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-4">{{ $devices->links() }}</div>

    <flux:modal wire:model.self="showFormModal" class="md:w-3xl" :dismissible="true" variant="flyout">
        <form wire:submit="save" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ $editingDeviceId ? 'Edit POS Device' : 'Add POS Device' }}</flux:heading>
                <flux:text class="mt-2">{{ __('Active POS devices are allowed onto the POS Wi-Fi by their device (MAC) address.') }}</flux:text>
            </div>

            <div class="grid gap-5 md:grid-cols-2">
                <flux:field>
                    <flux:label>{{ __('Shop') }}</flux:label>
                    <flux:select wire:model.live="shop_id" required>
                        <option value="">{{ __('Select shop') }}</option>
                        @foreach ($shops as $shop)
                            <option value="{{ $shop->id }}">{{ $shop->name }} / {{ $shop->tenant->company_name }}</option>
                        @endforeach
                    </flux:select>
                    <flux:error name="shop_id" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('POS package') }}</flux:label>
                    <flux:select wire:model.live="package_id" required>
                        <option value="">{{ __('Select hotspot-capable package') }}</option>
                        @foreach ($packages as $package)
                            <option value="{{ $package->id }}">{{ $package->name }} / {{ $package->speed_limit_profile }}</option>
                        @endforeach
                    </flux:select>
                    <flux:description>{{ __('Use a low-bandwidth monthly package for POS terminals.') }}</flux:description>
                    <flux:error name="package_id" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Device name') }}</flux:label>
                    <flux:input wire:model.blur="device_name" icon="device-phone-mobile" placeholder="{{ __('Shop 12 POS Terminal') }}" required />
                    <flux:error name="device_name" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('MAC address') }}</flux:label>
                    <flux:input wire:model.blur="mac_address" icon="finger-print" placeholder="{{ __('AA:BB:CC:DD:EE:FF') }}" required autocomplete="off" x-on:input="if (! $event.inputType?.startsWith('delete')) { const hex = $event.target.value.toUpperCase().replace(/[^0-9A-F]/g, '').slice(0, 12); $event.target.value = (hex.match(/.{1,2}/g) || []).join(':'); }" />
                    <flux:description>{{ __('Find this in the POS network settings or MikroTik DHCP lease list.') }}</flux:description>
                    <flux:error name="mac_address" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Owner name') }}</flux:label>
                    <flux:input wire:model.blur="owner_name" icon="user" placeholder="{{ __('MMS Shop') }}" />
                    <flux:error name="owner_name" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Phone') }}</flux:label>
                    <flux:input wire:model.blur="phone" icon="phone" placeholder="07063218823" />
                    <flux:error name="phone" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Email') }}</flux:label>
                    <flux:input type="email" wire:model.blur="email" icon="envelope" placeholder="owner@example.com" />
                    <flux:error name="email" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Starts at') }}</flux:label>
                    <flux:input type="datetime-local" wire:model.live="starts_at" />
                    <flux:error name="starts_at" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Expires at') }}</flux:label>
                    <flux:input type="datetime-local" wire:model="expires_at" />
                    <flux:description>{{ __('Auto-calculated from the selected package\'s duration once you pick a package -- edit it directly if this device needs a custom expiry.') }}</flux:description>
                    <flux:error name="expires_at" />
                </flux:field>

                <flux:checkbox wire:model.live="is_active" label="{{ __('Active in RADIUS') }}" />
            </div>

            <section class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4 text-sm text-zinc-600 dark:text-zinc-400">
                {{ __('POS terminals should connect to the password-protected POS SSID on VLAN 50. The Wi-Fi password protects the radio, while this record controls renewal, expiry, and speed.') }}
            </section>

            <div class="flex justify-end gap-3">
                <flux:button type="button" variant="ghost" wire:click="$set('showFormModal', false)">{{ __('Cancel') }}</flux:button>
                <flux:button type="submit" variant="primary" icon="check" wire:loading.attr="disabled" wire:target="save">
                    <span wire:loading.remove wire:target="save">{{ __('Save POS Device') }}</span>
                    <span wire:loading wire:target="save">{{ __('Saving...') }}</span>
                </flux:button>
            </div>
        </form>
    </flux:modal>

    @if ($historyDevice)
        <div class="fixed inset-0 z-50 flex items-end justify-center bg-black/40 p-4 sm:items-center" wire:click.self="closeHistory">
            <div class="w-full max-w-lg rounded-lg bg-white p-5 shadow-xl dark:bg-zinc-900">
                <div class="flex items-start justify-between gap-3">
                    <div class="min-w-0">
                        <h2 class="text-lg font-semibold">{{ __('Renewal history') }}</h2>
                        <p class="mt-1 truncate text-sm text-zinc-500 dark:text-zinc-400">{{ $historyDevice->device_name }} - <span class="font-mono">{{ $historyDevice->mac_address }}</span></p>
                    </div>
                    <flux:button type="button" variant="ghost" size="sm" icon="x-mark" wire:click="closeHistory" aria-label="{{ __('Close') }}" />
                </div>
                <p class="mt-3 text-sm">{{ $historyDevice->expires_at ? ($historyDevice->expires_at->isPast() ? 'Expired ' : 'Expires ').$historyDevice->expires_at->displayTz()->format('M j, Y g:i A') : 'No expiry set' }}</p>
                <div class="mt-4 max-h-80 overflow-y-auto divide-y divide-zinc-100 dark:divide-zinc-800">
                    @forelse ($historyDevice->payments as $payment)
                        <div class="flex items-center justify-between gap-3 py-2 text-sm">
                            <div class="min-w-0">
                                <p class="font-medium">{{ $payment->paid_at?->displayTz()->format('M j, Y g:i A') ?? 'Not paid' }}</p>
                                <p class="truncate text-xs text-zinc-500 dark:text-zinc-400">{{ $payment->package?->name ?? 'Deleted plan' }}{{ $loop->last ? ' - first registration' : ' - renewal' }}</p>
                            </div>
                            <p class="shrink-0 font-medium">{{ $payment->currency ?? 'NGN' }} {{ number_format((float) $payment->amount, 2) }}</p>
                        </div>
                    @empty
                        <p class="py-4 text-sm text-zinc-500 dark:text-zinc-400">{{ __('No payments recorded for this device yet.') }}</p>
                    @endforelse
                </div>
            </div>
        </div>
    @endif

    <flux:modal wire:model.self="showDeleteModal" class="md:w-lg" :dismissible="false">
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">{{ __('Delete POS Device') }}</flux:heading>
                <flux:text class="mt-2">{{ __('This removes the device from MMS Radius and revokes its RADIUS MAC access.') }}</flux:text>
            </div>

            @if ($deletingDevice)
                <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4">
                    <p class="font-medium">{{ $deletingDevice->device_name }}</p>
                    <p class="mt-1 font-mono text-xs text-zinc-500 dark:text-zinc-400">{{ $deletingDevice->mac_address }}</p>
                </div>
            @endif

            <div class="flex justify-end gap-3">
                <flux:button type="button" variant="ghost" wire:click="$set('showDeleteModal', false)">{{ __('Cancel') }}</flux:button>
                <flux:button type="button" variant="danger" icon="trash" wire:click="delete" wire:loading.attr="disabled" wire:target="delete">
                    <span wire:loading.remove wire:target="delete">{{ __('Delete POS Device') }}</span>
                    <span wire:loading wire:target="delete">{{ __('Deleting...') }}</span>
                </flux:button>
            </div>
        </div>
    </flux:modal>
</div>
