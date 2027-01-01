<div class="space-y-6">
    <section class="min-w-0 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 shadow-sm">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div class="min-w-0">
                <h2 class="text-base font-semibold">{{ __('Network documentation') }}</h2>
                <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('How this router is laid out, from its saved settings. Run a live check to compare it with what is actually on the router.') }}</p>
            </div>
            <div class="flex flex-wrap gap-2">
                <flux:button size="sm" icon="arrow-down-tray" href="{{ route('admin.routers.network-doc.pdf', ['router' => $router, 'live' => $liveCheck ? 1 : null]) }}">{{ $liveCheck ? 'Download PDF with live check' : 'Download PDF' }}</flux:button>
                <flux:button size="sm" variant="primary" icon="check-badge" wire:click="runLiveCheck">{{ __('Run live check') }}</flux:button>
            </div>
        </div>

        <dl class="mt-5 grid gap-x-6 gap-y-3 text-sm grid-cols-[repeat(auto-fit,minmax(170px,1fr))]">
            <div><dt class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('Router') }}</dt><dd class="font-medium">{{ $doc['router']['name'] }}</dd></div>
            <div><dt class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('Shop') }}</dt><dd class="font-medium">{{ $doc['router']['shop'] ?? '-' }}</dd></div>
            <div><dt class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('Model') }}</dt><dd class="font-medium">{{ $doc['router']['model'] ?? 'Not detected yet' }}</dd></div>
            <div><dt class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('NAS identifier') }}</dt><dd class="font-mono text-xs">{{ $doc['router']['nas_identifier'] }}</dd></div>
            <div><dt class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('Tunnel') }}</dt><dd class="font-mono text-xs">{{ collect([$doc['router']['wireguard_ip'] ? 'WG '.$doc['router']['wireguard_ip'] : null, $doc['router']['zerotier_ip'] ? 'ZT '.$doc['router']['zerotier_ip'] : null])->filter()->implode(' / ') ?: '-' }}</dd></div>
            <div><dt class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('Bridge') }}</dt><dd class="font-mono text-xs">{{ $doc['router']['bridge'] }} (VLAN filtering)</dd></div>
        </dl>
    </section>

    @if ($liveCheck)
        <section class="min-w-0 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 shadow-sm">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h3 class="text-sm font-semibold">{{ __('Live check') }}</h3>
                <span class="text-xs text-zinc-500 dark:text-zinc-400">{{ \Illuminate\Support\Carbon::parse($liveCheck['checked_at'])->diffForHumans() }}</span>
            </div>

            @if (! $liveCheck['success'])
                <div class="mt-3 rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-700 dark:border-red-900 dark:bg-red-950 dark:text-red-300">
                    {{ __('Could not read the router: :error', ['error' => $liveCheck['error']]) }}
                </div>
            @else
                <div class="mt-3 flex flex-wrap gap-2">
                    <flux:badge color="green" icon="check-circle">{{ $liveCheck['summary']['ok'] }} match</flux:badge>
                    <flux:badge color="amber" icon="exclamation-triangle">{{ $liveCheck['summary']['warning'] }} warning</flux:badge>
                    <flux:badge color="red" icon="x-circle">{{ $liveCheck['summary']['problems'] }} different or missing</flux:badge>
                </div>

                <div class="mt-4 overflow-x-auto">
                    <table class="min-w-full text-sm">
                        <thead class="text-left text-xs text-zinc-500 dark:text-zinc-400">
                            <tr><th class="py-2 pr-4">{{ __('Item') }}</th><th class="py-2 pr-4">{{ __('Check') }}</th><th class="py-2 pr-4">{{ __('Expected') }}</th><th class="py-2 pr-4">{{ __('On router') }}</th><th class="py-2">{{ __('Result') }}</th></tr>
                        </thead>
                        <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                            @foreach ($liveCheck['checks'] as $check)
                                <tr wire:key="check-{{ $loop->index }}">
                                    <td class="py-2 pr-4">{{ $check['area'] }}</td>
                                    <td class="py-2 pr-4 text-zinc-600 dark:text-zinc-400">{{ $check['check'] }}</td>
                                    <td class="py-2 pr-4 font-mono text-xs">{{ $check['expected'] }}</td>
                                    <td class="py-2 pr-4 font-mono text-xs">{{ $check['actual'] }}</td>
                                    <td class="py-2">
                                        @if ($check['status'] === 'ok')
                                            <flux:badge size="sm" color="green">{{ __('Match') }}</flux:badge>
                                        @elseif ($check['status'] === 'warning')
                                            <flux:badge size="sm" color="amber">{{ __('Warning') }}</flux:badge>
                                        @elseif ($check['status'] === 'missing')
                                            <flux:badge size="sm" color="red">{{ __('Missing') }}</flux:badge>
                                        @else
                                            <flux:badge size="sm" color="red">{{ __('Different') }}</flux:badge>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    @endif

    <section class="min-w-0 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 shadow-sm">
        <h3 class="text-sm font-semibold">{{ __('Networks (VLANs)') }}</h3>
        <div class="mt-4 overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="text-left text-xs text-zinc-500 dark:text-zinc-400">
                    <tr><th class="py-2 pr-4">{{ __('Network') }}</th><th class="py-2 pr-4">{{ __('VLAN') }}</th><th class="py-2 pr-4">{{ __('Gateway') }}</th><th class="py-2 pr-4">{{ __('Addresses') }}</th><th class="py-2 pr-4">{{ __('Access ports') }}</th><th class="py-2 pr-4">{{ __('Tagged on') }}</th><th class="py-2 pr-4">{{ __('Wi-Fi') }}</th><th class="py-2">{{ __('Who can join') }}</th></tr>
                </thead>
                <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                    @foreach ($doc['networks'] as $network)
                        <tr wire:key="net-{{ $network['key'] }}">
                            <td class="py-2 pr-4"><flux:badge size="sm" color="{{ $network['color'] }}">{{ $network['name'] }}</flux:badge></td>
                            <td class="py-2 pr-4 font-mono text-xs">{{ $network['vlan_id'] }}<span class="block text-zinc-500">{{ $network['interface'] }}</span></td>
                            <td class="py-2 pr-4 font-mono text-xs">{{ $network['gateway'] }}</td>
                            <td class="py-2 pr-4 font-mono text-xs">{{ $network['pool'] }}<span class="block font-sans text-zinc-500">{{ $network['addressing'] }}</span></td>
                            <td class="py-2 pr-4 font-mono text-xs">{{ implode(', ', $network['access_ports']) ?: '-' }}</td>
                            <td class="py-2 pr-4 font-mono text-xs">{{ implode(', ', $network['tagged_ports']) ?: '-' }}</td>
                            <td class="py-2 pr-4 font-mono text-xs">{{ implode(', ', $network['wifi_interfaces']) ?: '-' }}</td>
                            <td class="py-2 text-xs text-zinc-600 dark:text-zinc-400">{{ $network['access'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    <section class="min-w-0 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 shadow-sm">
        <h3 class="text-sm font-semibold">{{ __('Ports') }}</h3>
        <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ __('Access ports carry one network untagged. Trunk ports carry every network tagged, for an access point or managed switch.') }}</p>
        <div class="mt-4 overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="text-left text-xs text-zinc-500 dark:text-zinc-400">
                    <tr><th class="py-2 pr-4">{{ __('Port') }}</th><th class="py-2 pr-4">{{ __('Role') }}</th><th class="py-2 pr-4">{{ __('Mode') }}</th><th class="py-2 pr-4">{{ __('Untagged (PVID)') }}</th><th class="py-2 pr-4">{{ __('Tagged VLANs') }}</th><th class="py-2">{{ __('Notes') }}</th></tr>
                </thead>
                <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                    @foreach ($doc['ports'] as $port)
                        <tr wire:key="port-{{ $port['interface'] }}">
                            <td class="py-2 pr-4 font-mono text-xs">{{ $port['interface'] }}</td>
                            <td class="py-2 pr-4"><flux:badge size="sm" color="{{ $port['color'] }}">{{ $port['label'] }}</flux:badge></td>
                            <td class="py-2 pr-4 text-xs">{{ ['wan' => 'WAN', 'trunk' => 'Trunk', 'access' => 'Access', 'disabled' => 'Disabled'][$port['mode']] ?? $port['mode'] }}</td>
                            <td class="py-2 pr-4 font-mono text-xs">{{ $port['pvid'] ?? '-' }}</td>
                            <td class="py-2 pr-4 font-mono text-xs">{{ implode(', ', $port['tagged_vlans']) ?: '-' }}</td>
                            <td class="py-2 text-xs text-zinc-600 dark:text-zinc-400">{{ $port['description'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    @if ($doc['wifi'] !== [])
        <section class="min-w-0 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 shadow-sm">
            <h3 class="text-sm font-semibold">{{ __('Wi-Fi networks') }}</h3>
            <div class="mt-4 overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="text-left text-xs text-zinc-500 dark:text-zinc-400">
                        <tr><th class="py-2 pr-4">{{ __('Name (SSID)') }}</th><th class="py-2 pr-4">{{ __('Interface') }}</th><th class="py-2 pr-4">{{ __('Radio') }}</th><th class="py-2 pr-4">{{ __('Network') }}</th><th class="py-2 pr-4">{{ __('VLAN') }}</th><th class="py-2">{{ __('Security') }}</th></tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                        @foreach ($doc['wifi'] as $wifi)
                            <tr wire:key="wifi-{{ $wifi['interface'] }}">
                                <td class="py-2 pr-4 font-medium">{{ $wifi['ssid'] }}</td>
                                <td class="py-2 pr-4 font-mono text-xs">{{ $wifi['interface'] }}</td>
                                <td class="py-2 pr-4 font-mono text-xs">{{ $wifi['radio'] }}</td>
                                <td class="py-2 pr-4 text-xs">{{ $wifi['network'] }}</td>
                                <td class="py-2 pr-4 font-mono text-xs">{{ $wifi['vlan_id'] }}</td>
                                <td class="py-2 text-xs text-zinc-600 dark:text-zinc-400">{{ $wifi['security'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif
</div>
