<div>
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <div>
            @if ($savedMessage)
                <div class="rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                    {{ $savedMessage }}
                </div>
            @endif
            @error('restore')
                <div class="rounded-md border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                    {{ $message }}
                </div>
            @enderror
        </div>

        <flux:button type="button" variant="primary" icon="plus" wire:click="create" wire:loading.attr="disabled" wire:target="create,save">
            {{ __('Add Router') }}
        </flux:button>
    </div>

    @php
        $routersActiveFilters = [];
        if (filled($search)) {
            $routersActiveFilters[] = ['label' => 'Search: "'.$search.'"', 'clear' => "\$set('search', '')"];
        }
        if (filled($status)) {
            $routersActiveFilters[] = ['label' => 'Status: '.match ($status) { 'online' => 'Online', 'archived' => 'Archived', default => 'Offline' }, 'clear' => "\$set('status', '')"];
        }
    @endphp

    <x-admin.filter-bar modal-name="filters-routers" :active="$routersActiveFilters">
        <div class="sm:col-span-2">
            <flux:input wire:model.live.debounce.350ms="search" icon="magnifying-glass" placeholder="{{ auth()->user()->isSuperAdmin() ? 'Search router, NAS ID, WireGuard IP, or shop' : 'Search router or shop' }}" />
        </div>
        <flux:select wire:model.live="status">
            <flux:select.option value="">{{ __('All statuses') }}</flux:select.option>
            <flux:select.option value="online">{{ __('Online') }}</flux:select.option>
            <flux:select.option value="offline">{{ __('Offline') }}</flux:select.option>
            <flux:select.option value="archived">{{ __('Archived (deleted)') }}</flux:select.option>
        </flux:select>
        <flux:button type="button" variant="outline" icon="x-mark" class="w-full sm:col-span-2" wire:click="clearFilters" x-on:click="$flux.modal('filters-routers').close()" wire:loading.attr="disabled" wire:target="clearFilters,search,status">
            {{ __('Reset') }}
        </flux:button>
    </x-admin.filter-bar>

    <div class="overflow-x-auto overflow-y-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 shadow-sm">
        <table class="min-w-[780px] w-full text-left text-sm">
            <thead class="border-b border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 text-zinc-500 dark:text-zinc-400">
                <tr>
                    <x-admin.sortable-th column="name" :sort-by="$sortBy" :sort-direction="$sortDirection">{{ __('Router') }}</x-admin.sortable-th>
                    <th class="px-4 py-3 font-medium">{{ __('Shop') }}</th>
                    @if (auth()->user()->isSuperAdmin())
                        <th class="px-4 py-3 font-medium">{{ __('NAS ID') }}</th>
                        <th class="px-4 py-3 font-medium">{{ __('WireGuard IP') }}</th>
                    @endif
                    <x-admin.sortable-th column="is_online" :sort-by="$sortBy" :sort-direction="$sortDirection">{{ __('Status') }}</x-admin.sortable-th>
                    <th class="px-4 py-3 text-right font-medium">{{ __('Actions') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                @forelse ($routers as $router)
                    <tr wire:key="router-{{ $router->id }}">
                        <td class="px-4 py-3">
                            <p class="font-medium">{{ $router->name }}</p>
                            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ __('Last seen :time', ['time' => $router->last_seen_at?->diffForHumans() ?? __('never')]) }}</p>
                        </td>
                        <td class="px-4 py-3 text-zinc-600 dark:text-zinc-400">{{ $router->shop->name }} / {{ $router->shop->tenant->company_name }}</td>
                        @if (auth()->user()->isSuperAdmin())
                            <td class="px-4 py-3 font-mono text-xs text-zinc-600 dark:text-zinc-400">{{ $router->nas_identifier }}</td>
                            <td class="px-4 py-3 font-mono text-xs text-zinc-600 dark:text-zinc-400">{{ $router->wireguard_internal_ip }}</td>
                        @endif
                        <td class="px-4 py-3">
                            @if ($router->trashed())
                                <flux:badge color="zinc">{{ __('Archived') }}</flux:badge>
                                <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ __('Deleted :deleted. Removed for good :purge.', ['deleted' => $router->deleted_at->diffForHumans(), 'purge' => $router->deleted_at->copy()->addDays($archiveRetentionDays)->diffForHumans()]) }}</p>
                            @else
                            <flux:badge :color="match ($router->detected_status ?? ($router->is_online ? 'Online' : 'Offline')) { 'Online' => 'green', 'Offline' => 'red', 'Recently seen' => 'amber', default => 'zinc' }">{{ $router->detected_status ?? ($router->is_online ? 'Online' : 'Offline') }}</flux:badge>
                            @endif
                        </td>
                        <td class="px-4 py-3">
                            <div class="flex justify-end gap-2">
                                @if ($router->trashed())
                                    <flux:button type="button" variant="outline" size="sm" icon="arrow-uturn-left" wire:click="restore({{ $router->id }})" wire:loading.attr="disabled" wire:target="restore({{ $router->id }})">{{ __('Restore') }}</flux:button>
                                @else
                                @if (auth()->user()->isSuperAdmin())
                                    <flux:button href="{{ route('admin.routers.show', $router) }}" wire:navigate variant="outline" size="sm" icon="command-line">{{ __('Script') }}</flux:button>
                                @endif
                                <flux:dropdown>
                                    <flux:button type="button" variant="outline" size="sm" icon="ellipsis-vertical" aria-label="{{ __('More actions') }}" />
                                    <flux:menu>
                                        <flux:menu.item wire:click="edit({{ $router->id }})" icon="pencil-square">{{ __('Edit') }}</flux:menu.item>
                                        <flux:menu.separator />
                                        <flux:menu.item wire:click="confirmDelete({{ $router->id }})" icon="trash" variant="danger">{{ __('Delete') }}</flux:menu.item>
                                    </flux:menu>
                                </flux:dropdown>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ auth()->user()->isSuperAdmin() ? 6 : 4 }}" class="px-4 py-10 text-center">
                            <p class="font-medium">{{ __('No routers match this view.') }}</p>
                            <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Register the MikroTik router that will redirect customers to the captive portal.') }}</p>
                            <flux:button type="button" variant="primary" icon="plus" class="mt-4" wire:click="create">{{ __('Add Router') }}</flux:button>
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-4">{{ $routers->links() }}</div>

    <flux:modal wire:model.self="showFormModal" class="md:w-3xl" :dismissible="true" variant="flyout">
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">{{ $editingRouterId ? 'Edit Router' : 'Add Router' }}</flux:heading>
                <flux:text class="mt-2">{{ auth()->user()->isSuperAdmin() ? 'Router saves are mirrored into the FreeRADIUS nas table.' : 'Add a router to one of your shops.' }}</flux:text>
            </div>

            @include('admin.partials.billing-usage', ['usage' => $billingUsage])

            <div class="flex items-center gap-2 text-sm">
                @foreach (['Identity', 'Hardware', 'Features', 'Network plan'] as $index => $label)
                    @php($stepNumber = $index + 1)
                    <div class="flex items-center gap-2">
                        <span class="flex h-6 w-6 items-center justify-center rounded-full text-xs font-semibold {{ $step >= $stepNumber ? 'bg-zinc-950 text-white' : 'bg-zinc-100 dark:bg-zinc-800 text-zinc-500 dark:text-zinc-400' }}">{{ $stepNumber }}</span>
                        <span class="hidden text-xs font-medium {{ $step === $stepNumber ? 'text-zinc-950 dark:text-zinc-100' : 'text-zinc-500 dark:text-zinc-400' }} md:inline">{{ $label }}</span>
                    </div>
                    @if (! $loop->last)
                        <span class="h-px w-6 bg-zinc-200 dark:bg-zinc-700"></span>
                    @endif
                @endforeach
            </div>

            <form wire:submit.prevent="save" class="space-y-5">
                @if ($step === 1)
                    <div class="grid gap-5 md:grid-cols-2">
                        <flux:field class="md:col-span-2">
                            <flux:label>{{ __('Shop') }}</flux:label>
                            <flux:select wire:model.live="shop_id" required>
                                <option value="">{{ __('Select shop') }}</option>
                                @foreach ($shops as $shop)
                                    <option value="{{ $shop->id }}">{{ $shop->name }} / {{ $shop->tenant->company_name }}</option>
                                @endforeach
                            </flux:select>
                            <flux:description>{{ __('Create a shop first, then attach each MikroTik router to it.') }}</flux:description>
                            <flux:error name="shop_id" />
                        </flux:field>

                        <flux:field>
                            <flux:label>{{ __('Router name') }}</flux:label>
                            <flux:input wire:model.blur="name" icon="signal" placeholder="{{ __('Main Shop Router') }}" required />
                            <flux:description>{{ __('Dashboard label only. Example: Main Shop Router.') }}</flux:description>
                            <flux:error name="name" />
                        </flux:field>

                        @if (auth()->user()->isSuperAdmin())
                        <flux:field>
                            <flux:label>{{ __('NAS identifier') }}</flux:label>
                            <flux:input wire:model.blur="nas_identifier" icon="finger-print" placeholder="lagos-shop-01" required />
                            <flux:description>{{ __('Unique RouterOS identity. The generated script sets this with') }} <code>{{ __('/system identity') }}</code>{{ __('. Auto-filled from the shop name; edit if you want something else.') }}</flux:description>
                            <flux:error name="nas_identifier" />
                        </flux:field>

                        <flux:field>
                            <flux:label>{{ __('WireGuard internal IP') }}</flux:label>
                            <flux:input wire:model.blur="wireguard_internal_ip" icon="globe-alt" placeholder="10.8.0.10" required />
                            <div class="mt-2 flex flex-wrap gap-2">
                                <flux:button type="button" size="xs" wire:click="suggestWireguardIp">{{ __('Suggest next available IP') }}</flux:button>
                            </div>
                            <flux:description>{{ __('Private VPN IP for this router. Pre-filled with the next unused address after') }} <code>10.8.0.1</code> {{ __('(the server).') }}</flux:description>
                            <flux:error name="wireguard_internal_ip" />
                        </flux:field>

                        {{-- Server tunnel settings: super admin only (2026-12-27). --}}
                        @if (auth()->user()->isSuperAdmin())
                        <flux:field class="md:col-span-2">
                            <flux:label>{{ __('WireGuard endpoint override (optional)') }}</flux:label>
                            <div class="grid gap-3 sm:grid-cols-[2fr_1fr]">
                                <flux:input wire:model.blur="wireguard_endpoint_override_host" icon="map-pin" placeholder="{{ __('Leave blank to use the default public endpoint') }}" />
                                <flux:input wire:model.blur="wireguard_endpoint_override_port" type="number" min="1" max="65535" placeholder="13231" />
                            </div>
                            <div class="mt-2 flex flex-wrap gap-2">
                                <flux:button type="button" size="xs" wire:click="useLocalWireguardEndpoint">
                                    {{ __('Use server LAN endpoint') }}{{ $localWireguardEndpointHost ? ': '.$localWireguardEndpointHost : '' }}
                                </flux:button>
                                <flux:button type="button" size="xs" variant="ghost" wire:click="clearWireguardEndpointOverride">
                                    {{ __('Use public endpoint') }}
                                </flux:button>
                            </div>
                            <flux:description>{{ __('For a router on the same LAN as the server, click') }} <strong>{{ __('Use server LAN endpoint') }}</strong>{{ __('. For a remote router, leave this blank so the script uses') }} <code>{{ $defaultWireguardEndpointHost }}:{{ $defaultWireguardEndpointPort }}</code>{{ __('. If the Pi LAN IP changes, update') }} <code>{{ __('WIREGUARD_LOCAL_ENDPOINT_HOST') }}</code> {{ __('in the Pi') }} <code>{{ __('.env') }}</code>{{ __(', clear config cache, then regenerate the script.') }}</flux:description>
                            <flux:error name="wireguard_endpoint_override_host" />
                            <flux:error name="wireguard_endpoint_override_port" />
                        </flux:field>
                        @endif

                        <flux:field class="md:col-span-2">
                            <flux:label>{{ __('Tunnel mode') }}</flux:label>
                            <flux:select wire:model.live="tunnel_mode">
                                <flux:select.option value="wireguard">{{ __('WireGuard only') }}</flux:select.option>
                                <flux:select.option value="wireguard_zerotier">{{ __('WireGuard + ZeroTier fallback') }}</flux:select.option>
                                <flux:select.option value="zerotier">{{ __('ZeroTier only') }}</flux:select.option>
                            </flux:select>
                            <flux:description>{{ __('Use ZeroTier when this router\'s site is behind carrier-grade NAT (common on Starlink/mobile), where WireGuard can never form a tunnel no matter how port forwarding is configured. See') }} <code>{{ __('docs/zerotier-fallback-setup.md') }}</code>.</flux:description>
                            <flux:error name="tunnel_mode" />
                        </flux:field>

                        @if ($tunnel_mode !== 'wireguard')
                            <flux:field>
                                <flux:label>{{ __('ZeroTier IP') }}</flux:label>
                                <flux:input wire:model.blur="zerotier_ip" icon="globe-alt" placeholder="{{ $zerotierIpPrefix }}.10" />
                                <div class="mt-2 flex flex-wrap gap-2">
                                    <flux:button type="button" size="xs" wire:click="suggestZeroTierIp">{{ __('Suggest next available IP') }}</flux:button>
                                </div>
                                <flux:description>{{ __('This router\'s fixed address on the ZeroTier network, pushed as its authorized IP assignment.') }}</flux:description>
                                <flux:error name="zerotier_ip" />
                            </flux:field>

                            <flux:field>
                                <flux:label>{{ __('ZeroTier node ID') }}</flux:label>
                                <flux:input wire:model.blur="zerotier_node_id" icon="finger-print" placeholder="{{ __('e.g. abcd123456') }}" maxlength="16" />
                                @if ($tunnel_mode === 'wireguard_zerotier')
                                    <div class="mt-2 flex flex-wrap gap-2">
                                        <flux:button type="button" size="xs" wire:click="fetchZeroTierNodeId">{{ __('Fetch over WireGuard') }}</flux:button>
                                    </div>
                                    <flux:description>{{ __('RouterOS generates this itself, the first time') }} <code>{{ __('/zerotier enable') }}</code> {{ __('runs on the router -- MMS Radius can\'t predict it in advance the way it does WireGuard keys. Since this router still has WireGuard, click') }} <strong>{{ __('Fetch over WireGuard') }}</strong> {{ __('to read it automatically, or run') }} <code>{{ __('/zerotier print') }}</code> {{ __('on the router and paste it here.') }}</flux:description>
                                @else
                                    <flux:description>{{ __('This router has no working WireGuard link, so its ZeroTier node ID can\'t be fetched automatically -- run') }} <code>{{ __('/zerotier print') }}</code> {{ __('on the router console after it joins the network, then paste the result here.') }}</flux:description>
                                @endif
                                <flux:error name="zerotier_node_id" />
                            </flux:field>
                        @endif

                        <flux:field>
                            <flux:label>{{ __('RADIUS shared secret') }}</flux:label>
                            <flux:input wire:model.blur="shared_secret" icon="key" placeholder="{{ $editingRouterId ? 'Leave blank to keep current value' : 'QF9mX7vC2pL8nR4sT6wY1zA5' }}" viewable />
                            <div class="mt-2 flex flex-wrap gap-2">
                                <flux:button type="button" size="xs" wire:click="regenerateSharedSecret">{{ __('Generate new') }}</flux:button>
                            </div>
                            <flux:description>{{ __('Random password shared by MikroTik and FreeRADIUS. Pre-filled with a strong random value; use a different secret per router.') }}</flux:description>
                            <flux:error name="shared_secret" />
                        </flux:field>

                        @if ($editingRouterId && $wireguard_public_key)
                            <flux:field class="md:col-span-2">
                                <flux:label>{{ __('WireGuard public key') }}</flux:label>
                                <flux:input value="{{ $wireguard_public_key }}" icon="key" readonly copyable />
                                <flux:description>{{ __('Generated by MMS Radius and baked into this router\'s script. The scheduled WireGuard sync uses this to register the router as a peer on the Pi automatically — no manual copying needed.') }}</flux:description>
                            </flux:field>
                        @endif
                        @else
                            {{-- Tenants never see tunnel/RADIUS details (2026-12-28); they are filled in automatically. --}}
                            @if ($errors->hasAny(['nas_identifier', 'wireguard_internal_ip', 'shared_secret', 'zerotier_ip', 'zerotier_node_id', 'tunnel_mode']))
                                <p class="md:col-span-2 text-sm text-red-600 dark:text-red-400">{{ __('This router\'s connection settings could not be generated. Please contact your platform admin.') }}</p>
                            @endif
                        @endif
                    </div>

                    <div class="flex justify-end">
                        <flux:button type="button" variant="primary" wire:click="nextStep">{{ __('Next: Hardware') }}</flux:button>
                    </div>
                @endif

                @if ($step === 2)
                    <div class="space-y-5">
                        @if ($editingRouterId)
                            <div class="rounded-md border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4">
                                <div class="flex flex-wrap items-center justify-between gap-3">
                                    <div>
                                        <p class="text-sm font-medium">{{ __('Detect from live router') }}</p>
                                        <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ __('Reads the real model, RouterOS version, port list, and wireless/switch-chip capability over the API instead of guessing.') }}</p>
                                    </div>
                                    <flux:button type="button" variant="outline" size="sm" wire:click="detectHardware" wire:loading.attr="disabled" wire:target="detectHardware">
                                        <span wire:loading.remove wire:target="detectHardware">{{ __('Detect now') }}</span>
                                        <span wire:loading wire:target="detectHardware">{{ __('Detecting...') }}</span>
                                    </flux:button>
                                </div>

                                @if ($detectHardwareError)
                                    <p class="mt-3 text-sm text-amber-700 dark:text-amber-400">{{ $detectHardwareError }}</p>
                                @endif

                                @if ($detectedHardware)
                                    <div class="mt-4 grid gap-3 sm:grid-cols-2">
                                        <div class="rounded-md border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-3">
                                            <p class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('Model / RouterOS') }}</p>
                                            <p class="mt-1 text-sm font-medium">{{ $detectedHardware['board_name'] ?? 'Unknown' }} &mdash; {{ $detectedHardware['routeros_version'] ?? 'Unknown' }}</p>
                                        </div>
                                        <div class="rounded-md border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-3">
                                            <p class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('Ethernet ports detected') }}</p>
                                            <div class="mt-1 flex items-center justify-between gap-2">
                                                <p class="text-sm font-medium">{{ $detectedHardware['port_count'] }}</p>
                                                <flux:button type="button" variant="ghost" size="xs" wire:click="applyDetectedPortCount">{{ __('Use this count') }}</flux:button>
                                            </div>
                                        </div>
                                        <div class="rounded-md border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-3">
                                            <p class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('Built-in wireless') }}</p>
                                            <p class="mt-1 text-sm font-medium">{{ $detectedHardware['has_builtin_wireless'] ? 'Yes ('.$detectedHardware['wireless_driver'].' driver)' : 'No' }}</p>
                                        </div>
                                        <div class="rounded-md border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-3">
                                            <p class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('Hardware switch chip') }}</p>
                                            <p class="mt-1 text-sm font-medium">{{ $detectedHardware['has_switch_chip'] ? 'Yes' : 'No' }}</p>
                                        </div>
                                    </div>

                                    @if ($detectedHardware['has_switch_chip'])
                                        <div class="mt-3 rounded-md border border-amber-200 bg-amber-50 dark:border-amber-900 dark:bg-amber-950 px-3 py-2 text-xs text-amber-800 dark:text-amber-300">
                                            {{ __('This board offloads VLAN filtering to a hardware switch chip — removing and re-adding a bridge port live on this model can cause RouterOS to silently rebuild parts of the bridge-VLAN table. Prefer a fresh script paste over ad hoc bridge-port surgery when changing trunk ports on this router.') }}
                                        </div>
                                    @endif
                                @endif
                            </div>
                        @endif

                        <flux:field>
                            <flux:checkbox wire:model.live="provisioning_settings.enable_builtin_wifi" label="{{ __('This router has built-in Wi-Fi') }}" />
                            <flux:description>{{ __('Turn on to generate an open hotspot SSID (plus optional staff/POS/management SSIDs) directly from the router\'s own radio. Leave off for wired-only routers relying on external access points.') }}</flux:description>
                        </flux:field>

                        <div class="grid gap-5 md:grid-cols-2">
                            <flux:field>
                                <flux:label>{{ __('Total Ethernet ports') }}</flux:label>
                                <flux:input type="number" min="2" wire:model.live="provisioning_settings.port_count" placeholder="8" :disabled="$provisioning_settings['ports_advanced_mode'] ?? false" />
                                <flux:description>{{ __('e.g. 5, 8, or more — used to build the port pickers below.') }}</flux:description>
                                <flux:error name="provisioning_settings.port_count" />
                            </flux:field>

                            <flux:field>
                                <flux:checkbox wire:model.live="provisioning_settings.enable_second_wan" label="{{ __('Second WAN/Starlink uplink') }}" />
                            </flux:field>
                        </div>

                        <flux:field>
                            <flux:checkbox wire:model.live="provisioning_settings.skip_vlan_trunk" label="{{ __('No VLAN trunk uplink (dedicated access ports instead)') }}" />
                        </flux:field>

                        @if ($provisioning_settings['skip_vlan_trunk'] ?? false)
                            <div class="rounded-md border border-amber-200 bg-amber-50 dark:border-amber-900 dark:bg-amber-950 p-3 text-sm text-amber-800 dark:text-amber-200">
                                {{ __('Frees the AP/switch trunk port, but every currently-enabled network needs its own way to reach this router first -- a dedicated extra access port, or the built-in Wi-Fi radio where one exists. PPPoE and the Pure LAN port are always wired-only, so each needs its own extra port before this can be saved.') }}
                            </div>
                        @endif

                        <flux:field>
                            <flux:checkbox wire:model.live="provisioning_settings.ports_advanced_mode" label="{{ __('Advanced: type interface names manually') }}" />
                            <flux:description>{{ __('Turn on for non-standard interfaces (e.g.') }} <code>sfp-sfpplus1</code>{{ __(') instead of picking a port number.') }}</flux:description>
                        </flux:field>

                        @if ($provisioning_settings['ports_advanced_mode'] ?? false)
                            <div class="grid gap-4 md:grid-cols-2">
                                <flux:field>
                                    <flux:label>{{ __('WAN 1') }}</flux:label>
                                    <flux:input wire:model.blur="provisioning_settings.wan1" placeholder="{{ __('ether1') }}" />
                                    <flux:error name="provisioning_settings.wan1" />
                                </flux:field>

                                @if ($provisioning_settings['enable_second_wan'] ?? false)
                                    <flux:field>
                                        <flux:label>{{ __('WAN 2') }}</flux:label>
                                        <flux:input wire:model.blur="provisioning_settings.wan2" placeholder="{{ __('ether8') }}" />
                                        <flux:error name="provisioning_settings.wan2" />
                                    </flux:field>
                                @endif

                                @unless ($provisioning_settings['skip_vlan_trunk'] ?? false)
                                    <flux:field>
                                        <flux:label>{{ __('AP/switch trunk') }}</flux:label>
                                        <flux:input wire:model.blur="provisioning_settings.trunk_port" placeholder="{{ __('ether2') }}" />
                                        <flux:description>{{ __('The visual port mapper above treats this plus "Extra AP/switch trunk ports" below as one combined "Trunk" bucket.') }}</flux:description>
                                        <flux:error name="provisioning_settings.trunk_port" />
                                    </flux:field>

                                    <flux:field>
                                        <flux:label>{{ __('Extra AP/switch trunk ports') }}</flux:label>
                                        <flux:input wire:model.blur="provisioning_settings.extra_trunk_ports" placeholder="{{ __('e.g. ether6') }}" />
                                        <flux:description>{{ __('Comma-separated interface names, for a second (or third) AP/switch -- each one carries every VLAN tagged, identically to the main trunk port above.') }}</flux:description>
                                        <flux:error name="provisioning_settings.extra_trunk_ports" />
                                    </flux:field>
                                @endunless

                                @unless ($provisioning_settings['skip_wired_mgmt_port'] ?? false)
                                    <flux:field>
                                        <flux:label>{{ __('Pi/management port') }}</flux:label>
                                        <flux:input wire:model.blur="provisioning_settings.pi_port" placeholder="{{ __('ether3') }}" />
                                        <flux:error name="provisioning_settings.pi_port" />
                                    </flux:field>
                                @endunless

                                <flux:field>
                                    <flux:label>{{ __('Extra management ports') }}</flux:label>
                                    <flux:input wire:model.blur="provisioning_settings.extra_mgmt_ports" placeholder="{{ __('e.g. ether2') }}" />
                                    <flux:description>{{ __('Comma-separated interface names, if this router needs more than one untagged management port.') }}</flux:description>
                                    <flux:error name="provisioning_settings.extra_mgmt_ports" />
                                </flux:field>

                                <flux:field>
                                    <flux:label>{{ __('Extra hotspot ports') }}</flux:label>
                                    <flux:input wire:model.blur="provisioning_settings.extra_hotspot_ports" placeholder="{{ __('e.g. ether5,ether6,ether7') }}" />
                                    <flux:description>{{ __('Comma-separated interface names, for non-VLAN-capable APs or direct testing.') }}</flux:description>
                                    <flux:error name="provisioning_settings.extra_hotspot_ports" />
                                </flux:field>

                                @if ($provisioning_settings['enable_staff'] ?? false)
                                    <flux:field>
                                        <flux:label>{{ __('Extra staff ports') }}</flux:label>
                                        <flux:input wire:model.blur="provisioning_settings.extra_staff_ports" placeholder="{{ __('e.g. ether9') }}" />
                                        <flux:error name="provisioning_settings.extra_staff_ports" />
                                    </flux:field>
                                @endif

                                @if ($provisioning_settings['enable_pos'] ?? false)
                                    <flux:field>
                                        <flux:label>{{ __('Extra POS ports') }}</flux:label>
                                        <flux:input wire:model.blur="provisioning_settings.extra_pos_ports" placeholder="{{ __('e.g. ether10') }}" />
                                        <flux:error name="provisioning_settings.extra_pos_ports" />
                                    </flux:field>
                                @endif

                                @if ($provisioning_settings['enable_pppoe'] ?? false)
                                    <flux:field>
                                        <flux:label>{{ __('Extra PPPoE ports') }}</flux:label>
                                        <flux:input wire:model.blur="provisioning_settings.extra_pppoe_ports" placeholder="{{ __('e.g. ether11') }}" />
                                        <flux:error name="provisioning_settings.extra_pppoe_ports" />
                                    </flux:field>
                                @endif

                                @if ($provisioning_settings['enable_lan'] ?? false)
                                    <flux:field>
                                        <flux:label>{{ __('Extra LAN ports') }}</flux:label>
                                        <flux:input wire:model.blur="provisioning_settings.extra_lan_ports" placeholder="{{ __('e.g. ether12') }}" />
                                        <flux:description>{{ __('Other routers/devices plug in here for shared, per-device-throttled internet access.') }}</flux:description>
                                        <flux:error name="provisioning_settings.extra_lan_ports" />
                                    </flux:field>
                                @endif
                            </div>
                        @else
                            @php($portOptions = \App\Support\RouterPortLayout::portOptions((int) ($provisioning_settings['port_count'] ?? 8)))
                            @php($extraPortRoles = [
                                'Extra management port' => $provisioning_settings['extra_mgmt_port_numbers'] ?? '',
                                'Extra trunk port' => ($provisioning_settings['skip_vlan_trunk'] ?? false) ? '' : ($provisioning_settings['extra_trunk_port_numbers'] ?? ''),
                                'Extra hotspot port' => $provisioning_settings['extra_hotspot_port_numbers'] ?? '',
                                'Extra staff port' => ($provisioning_settings['enable_staff'] ?? false) ? ($provisioning_settings['extra_staff_port_numbers'] ?? '') : '',
                                'Extra POS port' => ($provisioning_settings['enable_pos'] ?? false) ? ($provisioning_settings['extra_pos_port_numbers'] ?? '') : '',
                                'Extra PPPoE port' => ($provisioning_settings['enable_pppoe'] ?? false) ? ($provisioning_settings['extra_pppoe_port_numbers'] ?? '') : '',
                                'Extra LAN port' => ($provisioning_settings['enable_lan'] ?? false) ? ($provisioning_settings['extra_lan_port_numbers'] ?? '') : '',
                            ])
                            @php($extraPortConflictRoles = [])
                            @foreach ($extraPortRoles as $roleLabel => $csv)
                                @foreach (array_filter(array_map('trim', explode(',', (string) $csv)), fn ($piece) => $piece !== '') as $i => $portNumber)
                                    @php($extraPortConflictRoles["{$roleLabel} (#" . ($i + 1) . ')'] = (int) $portNumber)
                                @endforeach
                            @endforeach
                            @php($portConflicts = \App\Support\RouterPortLayout::conflictingRoles([
                                'WAN 1' => $provisioning_settings['wan1_port_number'] ?? null,
                                'WAN 2' => ($provisioning_settings['enable_second_wan'] ?? false) ? ($provisioning_settings['wan2_port_number'] ?? null) : null,
                                'Trunk port' => ($provisioning_settings['skip_vlan_trunk'] ?? false) ? null : ($provisioning_settings['trunk_port_number'] ?? null),
                                'Pi port' => ($provisioning_settings['skip_wired_mgmt_port'] ?? false) ? null : ($provisioning_settings['pi_port_number'] ?? null),
                                ...$extraPortConflictRoles,
                            ]))

                            @if ($portConflicts !== [])
                                <div class="rounded-md border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800">
                                    @foreach ($portConflicts as $conflict)
                                        <p>{{ $conflict }}</p>
                                    @endforeach
                                </div>
                            @endif

                            {{--
                                2026-10-14, Phase 2 of the drag-and-drop port-mapping request:
                                an additive, visual alternative to the dropdown pickers below --
                                dragging a chip calls the exact same provisioning_settings fields
                                those pickers already read/write (RoutersIndex::assignPortToBucket()/
                                unassignPort()), so this never introduces a second source of truth.
                                The dropdowns stay fully functional underneath as the
                                keyboard/screen-reader-accessible fallback.
                            --}}
                            @php($portBuckets = $this->portBucketAssignments())
                            @php($portBucketLabels = array_filter([
                                'wan1' => 'WAN 1',
                                'wan2' => ($provisioning_settings['enable_second_wan'] ?? false) ? 'WAN 2' : null,
                                'trunk' => ($provisioning_settings['skip_vlan_trunk'] ?? false) ? null : 'AP/switch trunk',
                                'pi' => ($provisioning_settings['skip_wired_mgmt_port'] ?? false) ? null : 'Pi/management',
                                'extra_mgmt' => 'Extra management',
                                'extra_hotspot' => 'Extra hotspot',
                                'extra_staff' => ($provisioning_settings['enable_staff'] ?? false) ? 'Extra staff' : null,
                                'extra_pos' => ($provisioning_settings['enable_pos'] ?? false) ? 'Extra POS' : null,
                                'extra_pppoe' => ($provisioning_settings['enable_pppoe'] ?? false) ? 'Extra PPPoE' : null,
                                'extra_lan' => ($provisioning_settings['enable_lan'] ?? false) ? 'Extra LAN' : null,
                            ]))
                            <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4">
                                <p class="text-sm font-medium">{{ __('Visual port mapping') }}</p>
                                <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ __('Drag a port chip into a role below, or back here to unassign it. The dropdowns further down reflect the same settings and work just as well.') }}</p>

                                <div class="mt-3 rounded-md border border-dashed border-zinc-300 dark:border-zinc-600 bg-white dark:bg-zinc-900 p-3">
                                    <p class="text-xs font-medium uppercase text-zinc-500 dark:text-zinc-400">{{ __('Unassigned ports') }}</p>
                                    <div
                                        class="mt-2 flex min-h-10 flex-wrap gap-2"
                                        x-sort="$wire.unassignPort($key)"
                                        x-sort:group="router-ports"
                                    >
                                        @forelse ($this->unassignedPorts() as $portNumber)
                                            <span x-sort:item="{{ $portNumber }}" class="cursor-move select-none rounded-md border border-zinc-300 dark:border-zinc-600 bg-zinc-50 dark:bg-zinc-800 px-2.5 py-1 text-xs font-medium">Port {{ $portNumber }}</span>
                                        @empty
                                            <span class="text-xs text-zinc-400 dark:text-zinc-500">{{ __('All ports assigned.') }}</span>
                                        @endforelse
                                    </div>
                                </div>

                                <div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                                    @foreach ($portBucketLabels as $bucket => $label)
                                        <div class="rounded-md border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-3">
                                            <p class="text-xs font-medium uppercase text-zinc-500 dark:text-zinc-400">{{ $label }}</p>
                                            <div
                                                class="mt-2 flex min-h-10 flex-wrap gap-2"
                                                x-sort="$wire.assignPortToBucket('{{ $bucket }}', $key)"
                                                x-sort:group="router-ports"
                                            >
                                                @forelse ($portBuckets[$bucket] as $portNumber)
                                                    <span x-sort:item="{{ $portNumber }}" class="cursor-move select-none rounded-md bg-zinc-950 dark:bg-zinc-100 px-2.5 py-1 text-xs font-medium text-white dark:text-zinc-900">Port {{ $portNumber }}</span>
                                                @empty
                                                    <span class="text-xs text-zinc-400 dark:text-zinc-500">{{ __('Drop a port here') }}</span>
                                                @endforelse
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            </div>

                            <div class="grid gap-4 md:grid-cols-2">
                                <flux:field>
                                    <flux:label>{{ __('WAN 1 port') }}</flux:label>
                                    <flux:select wire:model.live="provisioning_settings.wan1_port_number">
                                        @foreach ($portOptions as $number => $label)
                                            <flux:select.option value="{{ $number }}">{{ $label }}</flux:select.option>
                                        @endforeach
                                    </flux:select>
                                    <flux:error name="provisioning_settings.wan1_port_number" />
                                </flux:field>

                                @if ($provisioning_settings['enable_second_wan'] ?? false)
                                    <flux:field>
                                        <flux:label>{{ __('WAN 2 port') }}</flux:label>
                                        <flux:select wire:model.live="provisioning_settings.wan2_port_number">
                                            @foreach ($portOptions as $number => $label)
                                                <flux:select.option value="{{ $number }}">{{ $label }}</flux:select.option>
                                            @endforeach
                                        </flux:select>
                                        <flux:error name="provisioning_settings.wan2_port_number" />
                                    </flux:field>
                                @endif

                                @unless ($provisioning_settings['skip_vlan_trunk'] ?? false)
                                    <flux:field>
                                        <flux:label>{{ __('AP/switch trunk port') }}</flux:label>
                                        <flux:select wire:model.live="provisioning_settings.trunk_port_number">
                                            @foreach ($portOptions as $number => $label)
                                                <flux:select.option value="{{ $number }}">{{ $label }}</flux:select.option>
                                            @endforeach
                                        </flux:select>
                                        <flux:description>{{ __('The visual port mapper above treats this plus "Extra AP/switch trunk ports" below as one combined "Trunk" bucket.') }}</flux:description>
                                        <flux:error name="provisioning_settings.trunk_port_number" />
                                    </flux:field>

                                    <flux:field>
                                        <flux:label>{{ __('Extra AP/switch trunk ports') }}</flux:label>
                                        <flux:input wire:model.blur="provisioning_settings.extra_trunk_port_numbers" placeholder="e.g. 6" />
                                        <flux:description>{{ __('Comma-separated port numbers, for a second (or third) AP/switch -- each one carries every VLAN tagged, identically to the main trunk port above.') }}</flux:description>
                                        <flux:error name="provisioning_settings.extra_trunk_port_numbers" />
                                    </flux:field>
                                @endunless

                                @unless ($provisioning_settings['skip_wired_mgmt_port'] ?? false)
                                    <flux:field>
                                        <flux:label>{{ __('Pi/management port') }}</flux:label>
                                        <flux:select wire:model.live="provisioning_settings.pi_port_number">
                                            @foreach ($portOptions as $number => $label)
                                                <flux:select.option value="{{ $number }}">{{ $label }}</flux:select.option>
                                            @endforeach
                                        </flux:select>
                                        <flux:error name="provisioning_settings.pi_port_number" />
                                    </flux:field>
                                @endunless

                                <flux:field>
                                    <flux:label>{{ __('Extra management ports') }}</flux:label>
                                    <flux:input wire:model.blur="provisioning_settings.extra_mgmt_port_numbers" placeholder="e.g. 2" />
                                    <flux:description>{{ __('Comma-separated port numbers, if this router needs more than one untagged management port.') }}</flux:description>
                                    <flux:error name="provisioning_settings.extra_mgmt_port_numbers" />
                                </flux:field>

                                <flux:field>
                                    <flux:label>{{ __('Extra hotspot ports') }}</flux:label>
                                    <flux:input wire:model.blur="provisioning_settings.extra_hotspot_port_numbers" placeholder="e.g. 5,6,7" />
                                    <flux:description>{{ __('Comma-separated port numbers, for non-VLAN-capable APs or direct testing.') }}</flux:description>
                                    <flux:error name="provisioning_settings.extra_hotspot_port_numbers" />
                                </flux:field>

                                @if ($provisioning_settings['enable_staff'] ?? false)
                                    <flux:field>
                                        <flux:label>{{ __('Extra staff ports') }}</flux:label>
                                        <flux:input wire:model.blur="provisioning_settings.extra_staff_port_numbers" placeholder="e.g. 9" />
                                        <flux:error name="provisioning_settings.extra_staff_port_numbers" />
                                    </flux:field>
                                @endif

                                @if ($provisioning_settings['enable_pos'] ?? false)
                                    <flux:field>
                                        <flux:label>{{ __('Extra POS ports') }}</flux:label>
                                        <flux:input wire:model.blur="provisioning_settings.extra_pos_port_numbers" placeholder="e.g. 10" />
                                        <flux:error name="provisioning_settings.extra_pos_port_numbers" />
                                    </flux:field>
                                @endif

                                @if ($provisioning_settings['enable_pppoe'] ?? false)
                                    <flux:field>
                                        <flux:label>{{ __('Extra PPPoE ports') }}</flux:label>
                                        <flux:input wire:model.blur="provisioning_settings.extra_pppoe_port_numbers" placeholder="e.g. 11" />
                                        <flux:error name="provisioning_settings.extra_pppoe_port_numbers" />
                                    </flux:field>
                                @endif

                                @if ($provisioning_settings['enable_lan'] ?? false)
                                    <flux:field>
                                        <flux:label>{{ __('Extra LAN ports') }}</flux:label>
                                        <flux:input wire:model.blur="provisioning_settings.extra_lan_port_numbers" placeholder="e.g. 12" />
                                        <flux:description>{{ __('Other routers/devices plug in here for shared, per-device-throttled internet access.') }}</flux:description>
                                        <flux:error name="provisioning_settings.extra_lan_port_numbers" />
                                    </flux:field>
                                @endif
                            </div>
                        @endif
                    </div>

                    <div class="flex justify-between">
                        <flux:button type="button" variant="outline" wire:click="previousStep">{{ __('Back') }}</flux:button>
                        <flux:button type="button" variant="primary" wire:click="nextStep">{{ __('Next: Features') }}</flux:button>
                    </div>
                @endif

                @if ($step === 3)
                    <div class="space-y-5">
                        <div class="grid gap-3 rounded-md border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-3 text-sm md:grid-cols-3">
                            @if ($planFeatures['staff_wifi'] || ($provisioning_settings['enable_staff'] ?? false))
                                <flux:checkbox wire:model.live="provisioning_settings.enable_staff" label="{{ __('Staff VLAN/SSID') }}" />
                            @endif
                            @if ($planFeatures['pos'] || ($provisioning_settings['enable_pos'] ?? false))
                                <flux:checkbox wire:model.live="provisioning_settings.enable_pos" label="{{ __('POS VLAN/SSID') }}" />
                            @endif
                            <flux:checkbox wire:model.live="provisioning_settings.enable_mgmt_wifi" label="{{ __('Management Wi-Fi') }}" />
                            @if ($planFeatures['pppoe'] || ($provisioning_settings['enable_pppoe'] ?? false))
                                <flux:checkbox wire:model.live="provisioning_settings.enable_pppoe" label="{{ __('PPPoE/CPE VLAN') }}" />
                            @endif
                            <flux:checkbox wire:model.live="provisioning_settings.enable_realtime_qos" label="{{ __('Realtime voice/video QoS') }}" />
                            @if ($planFeatures['anti_tethering'] ?? true)
                                <flux:checkbox wire:model.live="provisioning_settings.prevent_tethering" label="{{ __('Stop customers re-sharing the hotspot (tethering)') }}" />
                                @if ($provisioning_settings['prevent_tethering'] ?? false)
                                    <flux:callout variant="warning" icon="exclamation-triangle" class="sm:col-span-2">
                                        <flux:callout.text>{{ __('Only use this if customers connect directly to this router or through access points in bridge (AP) mode. Access points in router/NAT mode will cut everyone off: customers log in but get no internet.') }}</flux:callout.text>
                                    </flux:callout>
                                @endif
                            @endif
                            <flux:checkbox wire:model.live="provisioning_settings.enable_mgmt_mac_auth" label="{{ __('Require Trusted Wi-Fi Device on management VLAN') }}" />
                            @if ($planFeatures['lan'] || ($provisioning_settings['enable_lan'] ?? false))
                                <flux:checkbox wire:model.live="provisioning_settings.enable_lan" label="{{ __('Pure LAN port (other routers/devices)') }}" />
                            @endif
                            <flux:checkbox
                                :disabled="! ($provisioning_settings['enable_mgmt_wifi'] ?? false)"
                                wire:model.live="provisioning_settings.skip_wired_mgmt_port"
                                label="{{ __('Wi-Fi-only management (no wired port)') }}"
                            />
                        </div>

                        @unless ($provisioning_settings['enable_mgmt_wifi'] ?? false)
                            <p class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('Turn on Management Wi-Fi above to also offer Wi-Fi-only management.') }}</p>
                        @endunless

                        @if (! $planFeatures['staff_wifi'] || ! $planFeatures['pos'] || ! $planFeatures['pppoe'] || ! $planFeatures['lan'])
                            <p class="text-xs text-zinc-500 dark:text-zinc-400">
                                {{ __('Some router features aren\'t included in your current platform billing plan and are hidden above. Upgrade your plan to unlock them.') }}
                            </p>
                        @endif

                        @if ($provisioning_settings['enable_lan'] ?? false)
                            <div class="space-y-4 rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4">
                                <div>
                                    <p class="text-sm font-semibold text-zinc-950 dark:text-zinc-100">{{ __('Pure LAN port') }}</p>
                                    <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ __('A plain routed network for other routers or devices to plug into directly -- open/plug-and-go (no registration, no captive portal), DHCP-assigned, with every connected device throttled independently to the same cap below rather than sharing one pipe.') }}</p>
                                </div>

                                <div class="grid gap-5 md:grid-cols-2">
                                    <flux:field>
                                        <flux:label>{{ __('Per-device download limit') }}</flux:label>
                                        <flux:input wire:model.blur="provisioning_settings.lan_download_limit" placeholder="10M" />
                                        <flux:description>{{ __('Each connected device gets up to this much, independently. Example:') }} <code>10M</code>.</flux:description>
                                        <flux:error name="provisioning_settings.lan_download_limit" />
                                    </flux:field>

                                    <flux:field>
                                        <flux:label>{{ __('Per-device upload limit') }}</flux:label>
                                        <flux:input wire:model.blur="provisioning_settings.lan_upload_limit" placeholder="10M" />
                                        <flux:description>{{ __('Each connected device gets up to this much, independently. Example:') }} <code>10M</code>.</flux:description>
                                        <flux:error name="provisioning_settings.lan_upload_limit" />
                                    </flux:field>
                                </div>
                            </div>
                        @endif

                        @if ($provisioning_settings['enable_mgmt_mac_auth'] ?? false)
                            <div class="rounded-md border border-amber-200 bg-amber-50 dark:border-amber-900 dark:bg-amber-950 p-3 text-sm text-amber-800 dark:text-amber-200">
                                {{ __('Only devices registered under Trusted Wi-Fi Devices (network: Management) will get internet access on the management VLAN -- including any wired laptop plugged into an extra management port. Off by default: forcing this on risks locking yourself out of the router if a device you rely on is missing from that list. Register your own devices first if you enable this.') }}
                            </div>
                        @endif

                        @if ($provisioning_settings['skip_wired_mgmt_port'] ?? false)
                            <div class="rounded-md border border-amber-200 bg-amber-50 dark:border-amber-900 dark:bg-amber-950 p-3 text-sm text-amber-800 dark:text-amber-200">
                                {{ __('Frees the wired management port for other use -- Winbox/WebFig/SSH/API access over the management Wi-Fi\'s own IP still works exactly the same. The one thing this gives up: Winbox\'s "Neighbors" auto-discovery and MAC-Telnet, which only ever worked over a wired port anyway. If the management Wi-Fi radio itself ever fails, there\'s no wired fallback short of a factory reset -- know the router\'s management IP/hostname before relying on this.') }}
                            </div>
                        @endif

                        <div class="grid gap-5 md:grid-cols-2">
                            <flux:field>
                                <flux:label>{{ __('Download limit') }}</flux:label>
                                <flux:input wire:model.blur="provisioning_settings.download_limit" placeholder="120M" />
                                <flux:description>{{ __('Parent PCQ limit. Example:') }} <code>120M</code>.</flux:description>
                                <flux:error name="provisioning_settings.download_limit" />
                            </flux:field>

                            <flux:field>
                                <flux:label>{{ __('Upload limit') }}</flux:label>
                                <flux:input wire:model.blur="provisioning_settings.upload_limit" placeholder="20M" />
                                <flux:description>{{ __('Parent upload limit. Example:') }} <code>20M</code>.</flux:description>
                                <flux:error name="provisioning_settings.upload_limit" />
                            </flux:field>
                        </div>

                        @if ($provisioning_settings['enable_builtin_wifi'] ?? false)
                            <div class="space-y-4 rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4">
                                <p class="text-sm font-semibold text-zinc-950 dark:text-zinc-100">{{ __('Built-in Wi-Fi credentials') }}</p>

                                <flux:field>
                                    <flux:label>{{ __('Wireless interface') }}</flux:label>
                                    <flux:input wire:model.blur="provisioning_settings.builtin_wifi_interface" placeholder="{{ __('wifi1') }}" />
                                    <flux:description>{{ __('Usually') }} <code>{{ __('wifi1') }}</code> {{ __('on RouterOS 7 wifiwave2 boards.') }}</flux:description>
                                    <flux:error name="provisioning_settings.builtin_wifi_interface" />
                                </flux:field>

                                <flux:field>
                                    <flux:label>{{ __('Wireless driver') }}</flux:label>
                                    <flux:select wire:model.live="provisioning_settings.wireless_driver">
                                        <flux:select.option value="wifi">{{ __('Wi-Fi (newer boards: wifi1, /interface wifi)') }}</flux:select.option>
                                        <flux:select.option value="legacy">{{ __('Wireless (older boards like RB951Ui: wlan1, /interface wireless)') }}</flux:select.option>
                                    </flux:select>
                                    <flux:description>{{ __('Older boards keep the legacy wireless driver even on RouterOS 7. "Push via API" detects this automatically.') }}</flux:description>
                                    <flux:error name="provisioning_settings.wireless_driver" />
                                </flux:field>

                                @if ($provisioning_settings['enable_mgmt_wifi'] ?? false)
                                    <flux:field>
                                        <flux:label>{{ __('Management Wi-Fi password') }}</flux:label>
                                        <flux:input wire:model.blur="provisioning_settings.mgmt_wifi_password" viewable />
                                        <flux:description>{{ __('Optional lab/admin SSID on the management VLAN. The wired Pi/management port is still generated even when this is off.') }}</flux:description>
                                        <flux:error name="provisioning_settings.mgmt_wifi_password" />
                                    </flux:field>
                                @endif

                                @if ($provisioning_settings['enable_staff'] ?? false)
                                    <flux:field>
                                        <flux:label>{{ __('Staff Wi-Fi password') }}</flux:label>
                                        <flux:input wire:model.blur="provisioning_settings.staff_wifi_password" viewable />
                                        <flux:error name="provisioning_settings.staff_wifi_password" />
                                    </flux:field>
                                @endif

                                @if ($provisioning_settings['enable_pos'] ?? false)
                                    <flux:field>
                                        <flux:label>{{ __('POS Wi-Fi password') }}</flux:label>
                                        <flux:input wire:model.blur="provisioning_settings.pos_wifi_password" viewable />
                                        <flux:error name="provisioning_settings.pos_wifi_password" />
                                    </flux:field>
                                @endif
                            </div>
                        @else
                            <div class="rounded-md border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-3 text-sm text-zinc-600 dark:text-zinc-400">
                                {{ __('No built-in Wi-Fi selected. Staff, POS, and management access will need an external access point on the AP/switch trunk port.') }}
                            </div>
                        @endif
                    </div>

                    <div class="flex justify-between">
                        <flux:button type="button" variant="outline" wire:click="previousStep">{{ __('Back') }}</flux:button>
                        <flux:button type="button" variant="primary" wire:click="nextStep">{{ __('Next: Network plan') }}</flux:button>
                    </div>
                @endif

                @if ($step === 4)
                    <div class="space-y-5">
                        <flux:field>
                            <flux:label>{{ __('Bandwidth & VLAN template') }}</flux:label>
                            <flux:select wire:model.live="provisioning_settings.profile">
                                @foreach ($infrastructureProfiles as $key => $profile)
                                    <flux:select.option value="{{ $key }}">{{ $profile['name'] }} - {{ $profile['capacity'] }}</flux:select.option>
                                @endforeach
                            </flux:select>
                            <flux:description>{{ __('Pre-fills bandwidth and VLAN defaults below — it no longer implies any specific hardware or Wi-Fi capability (set that on the Hardware step). Still editable after picking.') }}</flux:description>
                            <flux:error name="provisioning_settings.profile" />
                        </flux:field>

                        <div class="rounded-md border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-3">
                            <p class="text-sm font-medium text-zinc-900 dark:text-zinc-100">{{ __('Quick-fill bandwidth & VLAN template') }}</p>
                            <p class="mt-1 text-xs leading-5 text-zinc-500 dark:text-zinc-400">{{ __('Use a preset, then adjust any value before saving.') }}</p>
                            <div class="mt-3 flex flex-wrap gap-2">
                                <flux:button type="button" size="xs" wire:click="setRouterLayoutPreset('starlink_plaza')">{{ __('Starlink plaza /23') }}</flux:button>
                                <flux:button type="button" size="xs" wire:click="setRouterLayoutPreset('small_ap_24')">{{ __('Small hotspot /24') }}</flux:button>
                            </div>
                        </div>

                        <div class="grid gap-4 md:grid-cols-5">
                            <flux:field>
                                <flux:label>{{ __('Mgmt VLAN') }}</flux:label>
                                <flux:input type="number" wire:model.blur="provisioning_settings.mgmt_vlan" placeholder="10" />
                                <flux:error name="provisioning_settings.mgmt_vlan" />
                            </flux:field>

                            <flux:field>
                                <flux:label>{{ __('Hotspot VLAN') }}</flux:label>
                                <flux:input type="number" wire:model.blur="provisioning_settings.hotspot_vlan" placeholder="20" />
                                <flux:error name="provisioning_settings.hotspot_vlan" />
                            </flux:field>

                            @if ($provisioning_settings['enable_staff'] ?? false)
                                <flux:field>
                                    <flux:label>{{ __('Staff VLAN') }}</flux:label>
                                    <flux:input type="number" wire:model.blur="provisioning_settings.staff_vlan" placeholder="30" />
                                    <flux:error name="provisioning_settings.staff_vlan" />
                                </flux:field>
                            @endif

                            @if ($provisioning_settings['enable_pppoe'] ?? false)
                                <flux:field>
                                    <flux:label>{{ __('PPPoE VLAN') }}</flux:label>
                                    <flux:input type="number" wire:model.blur="provisioning_settings.pppoe_vlan" placeholder="40" />
                                    <flux:error name="provisioning_settings.pppoe_vlan" />
                                </flux:field>
                            @endif

                            @if ($provisioning_settings['enable_pos'] ?? false)
                                <flux:field>
                                    <flux:label>{{ __('POS VLAN') }}</flux:label>
                                    <flux:input type="number" wire:model.blur="provisioning_settings.pos_vlan" placeholder="50" />
                                    <flux:error name="provisioning_settings.pos_vlan" />
                                </flux:field>
                            @endif

                            @if ($provisioning_settings['enable_lan'] ?? false)
                                <flux:field>
                                    <flux:label>{{ __('LAN VLAN') }}</flux:label>
                                    <flux:input type="number" wire:model.blur="provisioning_settings.lan_vlan" placeholder="60" />
                                    <flux:error name="provisioning_settings.lan_vlan" />
                                </flux:field>
                            @endif
                        </div>

                        <div class="grid gap-4 md:grid-cols-3">
                            <flux:field>
                                <flux:label>{{ __('Management gateway') }}</flux:label>
                                <flux:input wire:model.blur="provisioning_settings.mgmt_gateway" placeholder="192.168.10.1/24" />
                                <flux:error name="provisioning_settings.mgmt_gateway" />
                            </flux:field>

                            <flux:field>
                                <flux:label>{{ __('Management network') }}</flux:label>
                                <flux:input wire:model.blur="provisioning_settings.mgmt_network" placeholder="192.168.10.0/24" />
                                <flux:error name="provisioning_settings.mgmt_network" />
                            </flux:field>

                            <flux:field>
                                <flux:label>{{ __('Management DHCP pool') }}</flux:label>
                                <flux:input wire:model.blur="provisioning_settings.mgmt_pool" placeholder="192.168.10.10-192.168.10.250" />
                                <flux:error name="provisioning_settings.mgmt_pool" />
                            </flux:field>

                            <flux:field>
                                <flux:label>{{ __('Hotspot gateway') }}</flux:label>
                                <flux:input wire:model.blur="provisioning_settings.hotspot_gateway" placeholder="10.5.50.1/23" />
                                <flux:error name="provisioning_settings.hotspot_gateway" />
                            </flux:field>

                            <flux:field>
                                <flux:label>{{ __('Hotspot network') }}</flux:label>
                                <flux:input wire:model.blur="provisioning_settings.hotspot_network" placeholder="10.5.50.0/23" />
                                <flux:error name="provisioning_settings.hotspot_network" />
                            </flux:field>

                            <flux:field>
                                <flux:label>{{ __('Hotspot DHCP pool') }}</flux:label>
                                <flux:input wire:model.blur="provisioning_settings.hotspot_pool" placeholder="10.5.50.10-10.5.51.250" />
                                <flux:error name="provisioning_settings.hotspot_pool" />
                            </flux:field>

                            @if ($provisioning_settings['enable_staff'] ?? false)
                                <flux:field>
                                    <flux:label>{{ __('Staff gateway') }}</flux:label>
                                    <flux:input wire:model.blur="provisioning_settings.staff_gateway" placeholder="192.168.30.1/24" />
                                    <flux:error name="provisioning_settings.staff_gateway" />
                                </flux:field>

                                <flux:field>
                                    <flux:label>{{ __('Staff network') }}</flux:label>
                                    <flux:input wire:model.blur="provisioning_settings.staff_network" placeholder="192.168.30.0/24" />
                                    <flux:error name="provisioning_settings.staff_network" />
                                </flux:field>

                                <flux:field>
                                    <flux:label>{{ __('Staff DHCP pool') }}</flux:label>
                                    <flux:input wire:model.blur="provisioning_settings.staff_pool" placeholder="192.168.30.10-192.168.30.250" />
                                    <flux:error name="provisioning_settings.staff_pool" />
                                </flux:field>
                            @endif

                            @if ($provisioning_settings['enable_pos'] ?? false)
                                <flux:field>
                                    <flux:label>{{ __('POS gateway') }}</flux:label>
                                    <flux:input wire:model.blur="provisioning_settings.pos_gateway" placeholder="192.168.50.1/24" />
                                    <flux:error name="provisioning_settings.pos_gateway" />
                                </flux:field>

                                <flux:field>
                                    <flux:label>{{ __('POS network') }}</flux:label>
                                    <flux:input wire:model.blur="provisioning_settings.pos_network" placeholder="192.168.50.0/24" />
                                    <flux:error name="provisioning_settings.pos_network" />
                                </flux:field>

                                <flux:field>
                                    <flux:label>{{ __('POS DHCP pool') }}</flux:label>
                                    <flux:input wire:model.blur="provisioning_settings.pos_pool" placeholder="192.168.50.10-192.168.50.250" />
                                    <flux:error name="provisioning_settings.pos_pool" />
                                </flux:field>
                            @endif

                            @if ($provisioning_settings['enable_pppoe'] ?? false)
                                <flux:field>
                                    <flux:label>{{ __('PPPoE gateway') }}</flux:label>
                                    <flux:input wire:model.blur="provisioning_settings.pppoe_gateway" placeholder="172.16.40.1/24" />
                                    <flux:error name="provisioning_settings.pppoe_gateway" />
                                </flux:field>

                                <flux:field>
                                    <flux:label>{{ __('PPPoE network') }}</flux:label>
                                    <flux:input wire:model.blur="provisioning_settings.pppoe_network" placeholder="172.16.40.0/24" />
                                    <flux:error name="provisioning_settings.pppoe_network" />
                                </flux:field>

                                <flux:field>
                                    <flux:label>{{ __('PPPoE address pool') }}</flux:label>
                                    <flux:input wire:model.blur="provisioning_settings.pppoe_pool" placeholder="172.16.40.10-172.16.40.250" />
                                    <flux:description>{{ __('Assigned to PPP sessions via remote-address, not DHCP.') }}</flux:description>
                                    <flux:error name="provisioning_settings.pppoe_pool" />
                                </flux:field>
                            @endif

                            @if ($provisioning_settings['enable_lan'] ?? false)
                                <flux:field>
                                    <flux:label>{{ __('LAN gateway') }}</flux:label>
                                    <flux:input wire:model.blur="provisioning_settings.lan_gateway" placeholder="172.16.60.1/24" />
                                    <flux:error name="provisioning_settings.lan_gateway" />
                                </flux:field>

                                <flux:field>
                                    <flux:label>{{ __('LAN network') }}</flux:label>
                                    <flux:input wire:model.blur="provisioning_settings.lan_network" placeholder="172.16.60.0/24" />
                                    <flux:error name="provisioning_settings.lan_network" />
                                </flux:field>

                                <flux:field>
                                    <flux:label>{{ __('LAN DHCP pool') }}</flux:label>
                                    <flux:input wire:model.blur="provisioning_settings.lan_pool" placeholder="172.16.60.10-172.16.60.250" />
                                    <flux:error name="provisioning_settings.lan_pool" />
                                </flux:field>
                            @endif

                            <div class="md:col-span-3">
                                <div class="mt-1 flex flex-wrap gap-2">
                                    <flux:button type="button" size="xs" wire:click="setHotspotIpSize('22')">{{ __('/22, about 1,000 clients') }}</flux:button>
                                    <flux:button type="button" size="xs" wire:click="setHotspotIpSize('23')">{{ __('/23, about 500 clients') }}</flux:button>
                                    <flux:button type="button" size="xs" wire:click="setHotspotIpSize('24')">{{ __('/24, about 250 clients') }}</flux:button>
                                </div>
                                <p class="mt-2 text-xs leading-5 text-zinc-500 dark:text-zinc-400">{{ __('Quick-fill the customer hotspot gateway, network, and DHCP pool.') }}</p>
                            </div>
                        </div>

                        @if (auth()->user()->isSuperAdmin())
                        <flux:field>
                            <flux:checkbox wire:model.blur="provisioning_settings.route_lan_through_tunnel" label="{{ __('Route this router\'s management/staff networks through the WireGuard tunnel') }}" />
                            <flux:description>{{ __('Lets an external AP on the mgmt/staff VLAN (e.g. Ruijie) reach the server\'s RADIUS for MAC authentication — without this, its requests never reach it. Requires a one-time setup on the server first; see') }} <code>docs/staff-wifi-access.md</code> {{ __('and') }} <code>docs/wireguard-server-setup.md</code>{{ __('. Only enable this if the Mgmt/Staff networks above are unique to this router — two routers routing overlapping subnets through the tunnel will fail to save.') }}</flux:description>
                            <flux:error name="provisioning_settings.route_lan_through_tunnel" />
                        </flux:field>
                        @endif
                    </div>

                    <div class="flex justify-between">
                        <flux:button type="button" variant="outline" wire:click="previousStep">{{ __('Back') }}</flux:button>
                        <div class="flex gap-3">
                            <flux:button type="button" variant="ghost" wire:click="$set('showFormModal', false)">{{ __('Cancel') }}</flux:button>
                            <flux:button type="submit" variant="primary" icon="check" wire:loading.attr="disabled" wire:target="save">
                                <span wire:loading.remove wire:target="save">{{ __('Save Router') }}</span>
                                <span wire:loading wire:target="save">{{ __('Saving...') }}</span>
                            </flux:button>
                        </div>
                    </div>
                @endif
            </form>
        </div>
    </flux:modal>

    <flux:modal wire:model.self="showDeleteModal" class="md:w-lg" :dismissible="false">
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">{{ __('Delete Router') }}</flux:heading>
                <flux:text class="mt-2">{{ __('The router stops being recognised straight away. You can restore it from the Archived filter for :days days, then it is removed for good. FreeRADIUS accounting history is left untouched.', ['days' => $archiveRetentionDays]) }}</flux:text>
            </div>

            @if ($deletingRouter)
                <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4">
                    <p class="font-medium">{{ $deletingRouter->name }}</p>
                    <p class="mt-1 font-mono text-xs text-zinc-500 dark:text-zinc-400">{{ $deletingRouter->nas_identifier }} / {{ $deletingRouter->wireguard_internal_ip }}</p>
                </div>
            @endif

            <div class="flex justify-end gap-3">
                <flux:button type="button" variant="ghost" wire:click="$set('showDeleteModal', false)">{{ __('Cancel') }}</flux:button>
                <flux:button type="button" variant="danger" icon="trash" wire:click="delete" wire:loading.attr="disabled" wire:target="delete">
                    <span wire:loading.remove wire:target="delete">{{ __('Delete Router') }}</span>
                    <span wire:loading wire:target="delete">{{ __('Deleting...') }}</span>
                </flux:button>
            </div>
        </div>
    </flux:modal>
</div>
