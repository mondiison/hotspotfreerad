<div>
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <div class="space-y-2">
            @if ($savedMessage)
                <div class="rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                    {{ $savedMessage }}
                </div>
            @endif

            @error('billing')
                <div class="rounded-md border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                    {{ $message }}
                </div>
            @enderror
        </div>

        <flux:button type="button" variant="primary" icon="plus" wire:click="create" wire:loading.attr="disabled" wire:target="create,save">
            {{ __('Add Package') }}
        </flux:button>
    </div>

    {{-- 2026-12-14: one shared, auto-fitting rule replaces this page's own
         hand-tuned breakpoints -- see payments-index.blade.php's comment. --}}
    <section class="mb-4 grid gap-3 grid-cols-[repeat(auto-fit,minmax(170px,1fr))]">
        @foreach ([
            ['label' => __('Packages'), 'value' => $summary['total'], 'hint' => __('All tenant plans'), 'service' => '', 'status' => ''],
            ['label' => __('Active'), 'value' => $summary['active'], 'hint' => __('Visible or assignable'), 'service' => '', 'status' => 'active'],
            ['label' => __('Hotspot-capable'), 'value' => $summary['hotspot_capable'], 'hint' => __('Captive portal offers'), 'service' => 'hotspot_capable', 'status' => ''],
            ['label' => __('PPPoE-capable'), 'value' => $summary['pppoe_capable'], 'hint' => __('Subscriber credentials'), 'service' => 'pppoe_capable', 'status' => ''],
            ['label' => __('Shared'), 'value' => $summary['shared'], 'hint' => __('Hotspot and PPPoE'), 'service' => 'both', 'status' => ''],
        ] as $stat)
            <button
                type="button"
                wire:click="filterBy('{{ $stat['service'] }}', '{{ $stat['status'] }}')"
                wire:loading.attr="disabled"
                wire:target="filterBy"
                class="rounded-lg border px-4 py-3 text-left shadow-sm transition hover:border-zinc-400 dark:hover:border-zinc-500 {{ $service === $stat['service'] && $status === $stat['status'] ? 'border-zinc-950 bg-zinc-950 text-white dark:border-zinc-700 dark:bg-zinc-800' : 'border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 text-zinc-950 dark:text-zinc-100' }}"
            >
                <span class="block text-xs font-medium uppercase {{ $service === $stat['service'] && $status === $stat['status'] ? 'text-zinc-300 dark:text-zinc-600' : 'text-zinc-500 dark:text-zinc-400' }}">{{ $stat['label'] }}</span>
                <span class="mt-2 block text-2xl font-semibold">{{ number_format($stat['value']) }}</span>
                <span class="mt-1 block text-xs {{ $service === $stat['service'] && $status === $stat['status'] ? 'text-zinc-300 dark:text-zinc-600' : 'text-zinc-500 dark:text-zinc-400' }}">{{ $stat['hint'] }}</span>
            </button>
        @endforeach
    </section>

    @php
        $serviceLabels = [
            'hotspot_capable' => 'Hotspot-capable',
            'pppoe_capable' => 'PPPoE-capable',
            'hotspot' => 'Hotspot only',
            'pppoe' => 'PPPoE only',
            'both' => 'Both only',
        ];
        $packagesActiveFilters = [];
        if (filled($search)) {
            $packagesActiveFilters[] = ['label' => 'Search: "'.$search.'"', 'clear' => "\$set('search', '')"];
        }
        if (filled($status)) {
            $packagesActiveFilters[] = ['label' => 'Status: '.ucfirst($status), 'clear' => "\$set('status', '')"];
        }
        if (filled($service)) {
            $packagesActiveFilters[] = ['label' => 'Service: '.($serviceLabels[$service] ?? $service), 'clear' => "\$set('service', '')"];
        }
    @endphp

    <x-admin.filter-bar modal-name="filters-packages" :active="$packagesActiveFilters">
        <div class="sm:col-span-2">
            <flux:input wire:model.live.debounce.350ms="search" icon="magnifying-glass" placeholder="{{ __('Search package, shop, group, or speed') }}" />
        </div>
        <flux:select wire:model.live="status">
            <flux:select.option value="">{{ __('All statuses') }}</flux:select.option>
            <flux:select.option value="active">{{ __('Active') }}</flux:select.option>
            <flux:select.option value="inactive">{{ __('Inactive') }}</flux:select.option>
        </flux:select>
        <flux:select wire:model.live="service">
            <flux:select.option value="">{{ __('All services') }}</flux:select.option>
            <flux:select.option value="hotspot_capable">{{ __('Hotspot-capable') }}</flux:select.option>
            <flux:select.option value="pppoe_capable">{{ __('PPPoE-capable') }}</flux:select.option>
            <flux:select.option value="hotspot">{{ __('Hotspot only') }}</flux:select.option>
            <flux:select.option value="pppoe">{{ __('PPPoE only') }}</flux:select.option>
            <flux:select.option value="both">{{ __('Both only') }}</flux:select.option>
        </flux:select>
        <flux:button type="button" variant="outline" icon="x-mark" class="w-full sm:col-span-2" wire:click="clearFilters" x-on:click="$flux.modal('filters-packages').close()" wire:loading.attr="disabled" wire:target="clearFilters,search,status,service">
            {{ __('Reset') }}
        </flux:button>
    </x-admin.filter-bar>

    <div class="overflow-x-auto overflow-y-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 shadow-sm">
        <table class="min-w-[860px] w-full text-left text-sm">
            <thead class="border-b border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 text-zinc-500 dark:text-zinc-400">
                <tr>
                    <x-admin.sortable-th column="name" :sort-by="$sortBy" :sort-direction="$sortDirection">{{ __('Package') }}</x-admin.sortable-th>
                    <th class="px-4 py-3 font-medium">{{ __('Service') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('Shop') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('Group') }}</th>
                    <x-admin.sortable-th column="price" :sort-by="$sortBy" :sort-direction="$sortDirection">{{ __('Price') }}</x-admin.sortable-th>
                    <x-admin.sortable-th column="limit_uptime_seconds" :sort-by="$sortBy" :sort-direction="$sortDirection">{{ __('Time') }}</x-admin.sortable-th>
                    <x-admin.sortable-th column="data_limit_bytes" :sort-by="$sortBy" :sort-direction="$sortDirection">{{ __('Data') }}</x-admin.sortable-th>
                    <th class="px-4 py-3 font-medium">{{ __('Speed') }}</th>
                    <th class="px-4 py-3 text-right font-medium">{{ __('Actions') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                @forelse ($packages as $package)
                    <tr wire:key="package-{{ $package->id }}">
                        <td class="px-4 py-3">
                            <p class="font-medium">{{ $package->name }}</p>
                            <p class="mt-1 text-xs">
                                <flux:badge :color="$package->is_active ? 'green' : 'zinc'">{{ $package->is_active ? 'Active' : 'Inactive' }}</flux:badge>
                            </p>
                        </td>
                        <td class="px-4 py-3">
                            <flux:badge :color="$package->service_type === 'pppoe' ? 'blue' : ($package->service_type === 'both' ? 'purple' : 'zinc')">
                                {{ ['hotspot' => 'Hotspot', 'pppoe' => 'PPPoE', 'both' => 'Both'][$package->service_type] ?? 'Hotspot' }}
                            </flux:badge>
                        </td>
                        <td class="px-4 py-3 text-zinc-600 dark:text-zinc-400">{{ $package->shop->name }} / {{ $package->shop->tenant->company_name }}</td>
                        <td class="px-4 py-3 font-mono text-xs text-zinc-600 dark:text-zinc-400">{{ $package->radius_group_name ?: 'Pending sync' }}</td>
                        <td class="px-4 py-3">{{ $package->currency }} {{ number_format($package->price, 2) }}</td>
                        <td class="px-4 py-3">
                            @php
                                $days = intdiv($package->limit_uptime_seconds, 86400);
                                $hours = intdiv($package->limit_uptime_seconds % 86400, 3600);
                            @endphp
                            {{ $days ? "{$days}d" : "{$hours}h" }}
                        </td>
                        <td class="px-4 py-3">
                            {{ $package->data_limit_bytes ? number_format($package->data_limit_bytes / 1073741824, 1).' GB' : 'Unlimited' }}
                        </td>
                        <td class="px-4 py-3">
                            <p class="font-mono text-xs text-zinc-600 dark:text-zinc-400">{{ $package->speed_limit_profile }}</p>
                            @if (in_array($package->service_type, ['pppoe', 'both'], true))
                                <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ __('PPPoE rate limit') }}</p>
                            @endif
                        </td>
                        <td class="px-4 py-3">
                            <div class="flex justify-end gap-2">
                                <flux:button type="button" variant="outline" size="sm" icon="pencil-square" wire:click="edit({{ $package->id }})" wire:loading.attr="disabled" wire:target="edit({{ $package->id }})">{{ __('Edit') }}</flux:button>
                                <flux:dropdown>
                                    <flux:button type="button" variant="outline" size="sm" icon="ellipsis-vertical" aria-label="{{ __('More actions') }}" />
                                    <flux:menu>
                                        <flux:menu.item wire:click="confirmDelete({{ $package->id }})" icon="trash" variant="danger">{{ __('Delete') }}</flux:menu.item>
                                    </flux:menu>
                                </flux:dropdown>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="9" class="px-4 py-10 text-center">
                            <p class="font-medium">{{ __('No packages match this view.') }}</p>
                            <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Create internet plans with uptime, speed, and optional data caps.') }}</p>
                            <flux:button type="button" variant="primary" icon="plus" class="mt-4" wire:click="create">{{ __('Add Package') }}</flux:button>
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-4">{{ $packages->links() }}</div>

    <flux:modal wire:model.self="showFormModal" class="md:w-5xl" :dismissible="true" variant="flyout">
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">{{ $editingPackageId ? 'Edit Package' : 'Add Package' }}</flux:heading>
                <flux:text class="mt-2">{{ __('Build sellable hotspot plans. Each save syncs a reusable RADIUS profile.') }}</flux:text>
            </div>

            @include('admin.partials.billing-usage', ['usage' => $billingUsage])

            <form wire:submit.prevent="save" class="relative space-y-6">
                <div wire:loading.flex wire:target="save" class="absolute inset-0 z-10 hidden items-center justify-center rounded-lg bg-white/70 backdrop-blur-[1px]">
                    <div class="rounded-md border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 px-4 py-3 text-sm font-medium text-zinc-700 dark:text-zinc-300 shadow-sm">
                        {{ __('Saving and syncing RADIUS profile...') }}
                    </div>
                </div>

                <section>
                    <h2 class="text-sm font-semibold uppercase text-zinc-500 dark:text-zinc-400">{{ __('Plan basics') }}</h2>
                    <div class="mt-4 grid gap-5 md:grid-cols-2">
                        <flux:field class="md:col-span-2">
                            <flux:label>{{ __('Shop') }}</flux:label>
                            <flux:select wire:model="shop_id" required>
                                <option value="">{{ __('Select shop') }}</option>
                                @foreach ($shops as $shop)
                                    <option value="{{ $shop->id }}">{{ $shop->name }} / {{ $shop->tenant->company_name }}</option>
                                @endforeach
                            </flux:select>
                            <flux:description>{{ __('This package appears only on routers attached to this shop.') }}</flux:description>
                            <flux:error name="shop_id" />
                        </flux:field>

                        <flux:field>
                            <flux:label>{{ __('Package name') }}</flux:label>
                            <flux:input wire:model.blur="name" icon="tag" placeholder="{{ __('Daily 5GB') }}" required />
                            <flux:description>{{ __('Customer-facing name. Examples: Daily 5GB, Weekly Unlimited, 30-Day Basic.') }}</flux:description>
                            <flux:error name="name" />
                        </flux:field>

                        <flux:field>
                            <flux:label>{{ __('Service type') }}</flux:label>
                            <flux:select wire:model.live="service_type" required>
                                <option value="hotspot">{{ __('Hotspot captive portal') }}</option>
                                <option value="pppoe">{{ __('PPPoE subscriber') }}</option>
                                <option value="both">{{ __('Hotspot and PPPoE') }}</option>
                            </flux:select>
                            <flux:description>{{ __('Choose PPPoE when this plan will be assigned to username/password subscriber accounts.') }}</flux:description>
                            <flux:error name="service_type" />
                        </flux:field>

                        <flux:field>
                            <flux:label>{{ __('RADIUS group name') }}</flux:label>
                            <flux:input wire:model.blur="radius_group_name" icon="server-stack" placeholder="{{ __('Auto-generated if blank') }}" />
                            <flux:description>{{ __('Leave blank; it is set automatically.') }}</flux:description>
                            <flux:error name="radius_group_name" />
                        </flux:field>

                        <flux:field>
                            <flux:label>{{ __('Price') }}</flux:label>
                            <flux:input type="number" step="0.01" min="1" wire:model.blur="price" icon="banknotes" placeholder="500" required />
                            <flux:description>{{ __('Amount customers pay for this plan. Online gateways usually require at least 1.00.') }}</flux:description>
                            <flux:error name="price" />
                        </flux:field>

                        <flux:field>
                            <flux:label>{{ __('Currency') }}</flux:label>
                            <flux:input wire:model="currency" readonly maxlength="3" class="uppercase" icon="currency-dollar" />
                            <flux:description>{{ __('Your account currency. Change it in Brand settings before your first sale.') }}</flux:description>
                            <flux:description>{{ __('Three-letter code. Example: NGN.') }}</flux:description>
                            <flux:error name="currency" />
                        </flux:field>
                    </div>
                </section>

                <section class="border-t border-zinc-200 dark:border-zinc-700 pt-6">
                    <div class="flex flex-col justify-between gap-3 sm:flex-row sm:items-start">
                        <div>
                            <h2 class="text-sm font-semibold uppercase text-zinc-500 dark:text-zinc-400">{{ __('Access rules') }}</h2>
                            <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                                @if ($service_type === 'pppoe')
                                    {{ __('PPPoE subscribers receive bandwidth through') }} <code>{{ __('Mikrotik-Rate-Limit') }}</code>.
                                @elseif ($service_type === 'both')
                                    {{ __('One RADIUS profile will serve both captive portal and PPPoE users.') }}
                                @else
                                    {{ __('Captive portal users receive this profile after payment.') }}
                                @endif
                            </p>
                        </div>
                        <flux:badge :color="$service_type === 'pppoe' ? 'blue' : ($service_type === 'both' ? 'purple' : 'zinc')">
                            {{ $service_type === 'pppoe' ? 'PPPoE bandwidth' : ($service_type === 'both' ? 'Shared bandwidth' : 'Hotspot bandwidth') }}
                        </flux:badge>
                    </div>
                    <div class="mt-4 grid gap-5 md:grid-cols-2">
                        <flux:field>
                            <flux:label>{{ __('Uptime') }}</flux:label>
                            <flux:select wire:model.live="limit_uptime_seconds">
                                <option value="">{{ __('Choose a common duration') }}</option>
                                @foreach ([3600 => '1 hour', 10800 => '3 hours', 21600 => '6 hours', 86400 => '1 day', 259200 => '3 days', 604800 => '7 days', 2592000 => '30 days'] as $seconds => $label)
                                    <option value="{{ $seconds }}">{{ $label }}</option>
                                @endforeach
                            </flux:select>
                            <flux:input type="number" min="60" wire:model.blur="limit_uptime_seconds" placeholder="3600" class="mt-2" required />
                            <div class="mt-2 flex flex-wrap gap-2">
                                @foreach ([86400 => '1 day', 259200 => '3 days', 604800 => '7 days', 2592000 => '30 days'] as $seconds => $label)
                                    <flux:button type="button" size="xs" wire:click="setPreset('limit_uptime_seconds', '{{ $seconds }}')">{{ $label }}</flux:button>
                                @endforeach
                            </div>
                            <flux:description>{{ __('Session duration in seconds. 1 day = 86400, 7 days = 604800, 30 days = 2592000.') }}</flux:description>
                            <flux:error name="limit_uptime_seconds" />
                        </flux:field>

                        <flux:field>
                            <flux:label>{{ __('Bandwidth / RADIUS rate limit') }}</flux:label>
                            <flux:input wire:model.blur="speed_limit_profile" icon="signal" placeholder="5M/5M" required />
                            <div class="mt-2 flex flex-wrap gap-2">
                                @foreach (['2M/2M', '5M/5M', '5M/10M', '10M/20M', '20M/20M', '50M/50M'] as $speed)
                                    <flux:button type="button" size="xs" wire:click="setPreset('speed_limit_profile', '{{ $speed }}')">{{ $speed }}</flux:button>
                                @endforeach
                            </div>
                            <flux:description>{{ __('Upload/download format. For PPPoE, MikroTik applies this as') }} <code>{{ __('Mikrotik-Rate-Limit') }}</code>{{ __('. Examples:') }} <code>2M/5M</code>, <code>5M/10M</code>, <code>10M/20M</code>.</flux:description>
                            <flux:error name="speed_limit_profile" />
                        </flux:field>

                        <flux:field>
                            <flux:label>{{ __('Hard data cap') }}</flux:label>
                            <flux:select wire:model.live="data_limit_bytes">
                                <option value="">{{ __('Unlimited data') }}</option>
                                @foreach ([1073741824 => '1 GB', 2147483648 => '2 GB', 5368709120 => '5 GB', 10737418240 => '10 GB', 21474836480 => '20 GB', 53687091200 => '50 GB', 107374182400 => '100 GB'] as $bytes => $label)
                                    <option value="{{ $bytes }}">{{ $label }}</option>
                                @endforeach
                            </flux:select>
                            <flux:input type="number" min="1" wire:model.blur="data_limit_bytes" placeholder="{{ __('Leave blank for unlimited') }}" class="mt-2" />
                            <div class="mt-2 flex flex-wrap gap-2">
                                <flux:button type="button" size="xs" wire:click="setPreset('data_limit_bytes', '')">{{ __('Unlimited') }}</flux:button>
                                @foreach ([5368709120 => '5GB', 10737418240 => '10GB', 21474836480 => '20GB', 53687091200 => '50GB'] as $bytes => $label)
                                    <flux:button type="button" size="xs" wire:click="setPreset('data_limit_bytes', '{{ $bytes }}')">{{ $label }}</flux:button>
                                @endforeach
                            </div>
                            <flux:description>{{ __('Leave blank for unlimited. If set, access stops when upload + download reaches this byte value.') }}</flux:description>
                            <flux:error name="data_limit_bytes" />
                        </flux:field>
                    </div>
                </section>

                <section class="border-t border-zinc-200 dark:border-zinc-700 pt-6">
                    <h2 class="text-sm font-semibold uppercase text-zinc-500 dark:text-zinc-400">{{ __('Fair usage policy') }}</h2>
                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Optional soft cap. Instead of cutting users off, throttle them after heavy usage.') }}</p>
                    <div class="mt-4 grid gap-5 md:grid-cols-2">
                        <flux:field>
                            <flux:label>{{ __('FUP threshold') }}</flux:label>
                            <flux:input type="number" min="1" wire:model.blur="fup_data_threshold_bytes" placeholder="{{ __('Leave blank for no FUP') }}" />
                            <div class="mt-2 flex flex-wrap gap-2">
                                <flux:button type="button" size="xs" wire:click="setPreset('fup_data_threshold_bytes', '')">{{ __('No FUP') }}</flux:button>
                                @foreach ([5368709120 => '5GB', 10737418240 => '10GB', 21474836480 => '20GB'] as $bytes => $label)
                                    <flux:button type="button" size="xs" wire:click="setPreset('fup_data_threshold_bytes', '{{ $bytes }}')">{{ $label }}</flux:button>
                                @endforeach
                            </div>
                            <flux:description>{{ __('Byte value where throttling starts. Example: 20GB = 21474836480.') }}</flux:description>
                            <flux:error name="fup_data_threshold_bytes" />
                        </flux:field>

                        <flux:field>
                            <flux:label>{{ __('FUP speed') }}</flux:label>
                            <flux:input wire:model.blur="fup_speed_limit_profile" icon="arrow-trending-down" placeholder="1M/1M" />
                            <div class="mt-2 flex flex-wrap gap-2">
                                @foreach (['512K/512K', '1M/1M', '2M/2M'] as $speed)
                                    <flux:button type="button" size="xs" wire:click="setPreset('fup_speed_limit_profile', '{{ $speed }}')">{{ $speed }}</flux:button>
                                @endforeach
                            </div>
                            <flux:description>{{ __('Speed after FUP threshold. Example: reduce a 10M/10M plan to 1M/1M.') }}</flux:description>
                            <flux:error name="fup_speed_limit_profile" />
                        </flux:field>
                    </div>
                </section>

                <div class="grid gap-4 border-t border-zinc-200 dark:border-zinc-700 pt-6 md:grid-cols-[1fr_260px]">
                    <flux:checkbox wire:model.live="is_active" label="{{ __('Active and visible on the captive portal') }}" />

                    <section class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-950 p-4 text-white">
                        <h2 class="text-sm font-semibold">{{ __('Plan Shape') }}</h2>
                        <dl class="mt-3 space-y-2 text-sm">
                            <div class="flex justify-between gap-4">
                                <dt class="text-zinc-400 dark:text-zinc-500">{{ __('Service') }}</dt>
                                <dd>{{ ['hotspot' => 'Hotspot', 'pppoe' => 'PPPoE', 'both' => 'Both'][$service_type] ?? 'Hotspot' }}</dd>
                            </div>
                            <div class="flex justify-between gap-4">
                                <dt class="text-zinc-400 dark:text-zinc-500">{{ __('Bandwidth') }}</dt>
                                <dd>{{ filled($speed_limit_profile) ? $speed_limit_profile : 'Not set' }}</dd>
                            </div>
                            <div class="flex justify-between gap-4">
                                <dt class="text-zinc-400 dark:text-zinc-500">{{ __('Data mode') }}</dt>
                                <dd>{{ filled($data_limit_bytes) ? 'Hard cap' : 'Unlimited' }}</dd>
                            </div>
                            <div class="flex justify-between gap-4">
                                <dt class="text-zinc-400 dark:text-zinc-500">{{ __('Fair use') }}</dt>
                                <dd>{{ filled($fup_data_threshold_bytes) ? 'Throttle enabled' : 'Off' }}</dd>
                            </div>
                        </dl>
                    </section>
                </div>

                <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4 text-sm text-zinc-600 dark:text-zinc-400">
                    <p><strong class="text-zinc-950 dark:text-zinc-100">{{ __('Hard cap') }}</strong> {{ __('stops access when the data limit is reached.') }}</p>
                    <p class="mt-2"><strong class="text-zinc-950 dark:text-zinc-100">{{ __('FUP') }}</strong> {{ __('keeps access alive but lowers speed after the threshold.') }}</p>
                </div>

                <div class="flex justify-end gap-3">
                    <flux:button type="button" variant="ghost" wire:click="$set('showFormModal', false)">{{ __('Cancel') }}</flux:button>
                    <flux:button type="submit" variant="primary" icon="check" wire:loading.attr="disabled" wire:target="save">
                        <span wire:loading.remove wire:target="save">{{ __('Save Package') }}</span>
                        <span wire:loading wire:target="save">{{ __('Saving...') }}</span>
                    </flux:button>
                </div>
            </form>
        </div>
    </flux:modal>

    <flux:modal wire:model.self="showDeleteModal" class="md:w-lg" :dismissible="false">
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">{{ __('Delete Package') }}</flux:heading>
                <flux:text class="mt-2">{{ __('This removes the sellable plan from the admin list and captive portal.') }}</flux:text>
            </div>

            @if ($deletingPackage)
                <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4">
                    <p class="font-medium">{{ $deletingPackage->name }}</p>
                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ $deletingPackage->currency }} {{ number_format($deletingPackage->price, 2) }}</p>
                </div>
            @endif

            <div class="flex justify-end gap-3">
                <flux:button type="button" variant="ghost" wire:click="$set('showDeleteModal', false)">{{ __('Cancel') }}</flux:button>
                <flux:button type="button" variant="danger" icon="trash" wire:click="delete" wire:loading.attr="disabled" wire:target="delete">
                    <span wire:loading.remove wire:target="delete">{{ __('Delete Package') }}</span>
                    <span wire:loading wire:target="delete">{{ __('Deleting...') }}</span>
                </flux:button>
            </div>
        </div>
    </flux:modal>
</div>
