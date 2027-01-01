<x-layouts.admin
    :title="$router->name"
    :heading="$router->name"
    subheading="{{ __('Guided MikroTik RouterOS onboarding for this NAS.') }}"
>
    <x-slot:action>
        <a href="{{ route('admin.routers.edit', $router) }}" wire:navigate class="rounded-md border border-zinc-200 dark:border-zinc-700 px-4 py-2 text-sm">{{ __('Edit Router') }}</a>
    </x-slot:action>

    <div class="grid min-w-0 gap-6 xl:grid-cols-[minmax(0,340px)_minmax(0,1fr)]">
        <aside class="min-w-0 space-y-4">
            <x-admin.router-heartbeat-card :router="$router" />

            <section class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 shadow-sm">
                <h2 class="text-base font-semibold">{{ __('Router Details') }}</h2>
                <dl class="mt-4 space-y-3 text-sm">
                    <div>
                        <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Shop') }}</dt>
                        <dd class="font-medium">{{ $router->shop->name }}</dd>
                    </div>
                    <div>
                        <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Tenant') }}</dt>
                        <dd class="font-medium">{{ $router->shop->tenant->company_name }}</dd>
                    </div>
                    <div>
                        <dt class="text-zinc-500 dark:text-zinc-400">{{ __('NAS identifier') }}</dt>
                        <dd class="font-mono">{{ $router->nas_identifier }}</dd>
                    </div>
                    <div>
                        <dt class="text-zinc-500 dark:text-zinc-400">{{ __('WireGuard IP') }}</dt>
                        <dd class="font-mono">{{ $router->wireguard_internal_ip }}</dd>
                    </div>
                    <livewire:admin.router-credentials-card :router="$router" :key="'credentials-'.$router->id" />
                    <div>
                        <dt class="text-zinc-500 dark:text-zinc-400">{{ __('RADIUS status') }}</dt>
                        <dd class="font-medium">{{ __('Synced to nas on save') }}</dd>
                    </div>
                </dl>
            </section>

            <section class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 shadow-sm">
                <h2 class="text-base font-semibold">{{ __('Config In Use') }}</h2>
                <dl class="mt-4 space-y-3 text-sm">
                    <div>
                        <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Portal URL') }}</dt>
                        <dd class="break-all font-medium">{{ $provisioningConfig['portal_url'] }}</dd>
                    </div>
                    <div>
                        <dt class="text-zinc-500 dark:text-zinc-400">{{ __('RADIUS server') }}</dt>
                        <dd class="font-mono">{{ $provisioningConfig['radius_server_ip'] }}</dd>
                    </div>
                    <div>
                        <dt class="text-zinc-500 dark:text-zinc-400">{{ __('WireGuard endpoint') }}</dt>
                        <dd class="font-mono">{{ $provisioningConfig['wireguard_endpoint_host'] }}:{{ $provisioningConfig['wireguard_endpoint_port'] }}</dd>
                    </div>
                    <div>
                        <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Hotspot DNS name') }}</dt>
                        <dd class="font-mono">{{ $provisioningConfig['hotspot_dns_name'] }}</dd>
                    </div>
                </dl>
            </section>

        </aside>

        <div class="min-w-0">
            <flux:tab.group>
                <flux:tabs variant="segmented" scrollable>
                    <flux:tab name="overview" icon="chart-bar">{{ __('Overview') }}</flux:tab>
                    <flux:tab name="port-map" icon="squares-2x2">{{ __('Network Docs') }}</flux:tab>
                    <flux:tab name="fresh-infra" icon="sparkles">{{ __('Fresh Infrastructure Script') }}</flux:tab>
                    <flux:tab name="hotspot" icon="wifi">{{ __('Hotspot Script') }}</flux:tab>
                    <flux:tab name="pppoe" icon="signal">{{ __('PPPoE Script') }}</flux:tab>
                    <flux:tab name="pos" icon="credit-card">{{ __('POS Script') }}</flux:tab>
                    <flux:tab name="staff" icon="shield-check">{{ __('Staff Script') }}</flux:tab>
                    <flux:tab name="lan" icon="server-stack">{{ __('LAN Script') }}</flux:tab>
                    <flux:tab name="ap-guide" icon="book-open">{{ __('AP / SSID Guide') }}</flux:tab>
                    <flux:tab name="live" icon="bolt">{{ __('Live') }}</flux:tab>
                    <flux:tab name="insight" icon="cpu-chip">{{ __('Insight') }}</flux:tab>
                    <flux:tab name="availability" icon="signal">{{ __('Availability') }}</flux:tab>
                </flux:tabs>

                <flux:tab.panel name="overview" class="space-y-6">
                    <section class="min-w-0 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 shadow-sm">
                        <div class="border-b border-zinc-200 dark:border-zinc-700 px-5 py-4">
                            <div class="flex flex-col justify-between gap-3 md:flex-row md:items-start">
                                <div>
                                    <h2 class="text-base font-semibold">{{ __('Bootstrap Script') }}</h2>
                                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('The one script to paste by hand on a brand-new router: identity, WireGuard, and the RouterOS API user. Once it\'s applied and the router is reachable, the app checks automatically every few minutes and pushes the rest of the hotspot/PPPoE config on its own — no more pasting, no need to come back and click anything. You can still push it immediately from the Hotspot Script / PPPoE Script tabs instead of waiting.') }}</p>
                                </div>
                                <flux:badge color="blue">{{ __('Paste this first') }}</flux:badge>
                            </div>
                        </div>
                        <x-script-block>{{ $bootstrapScript }}</x-script-block>
                        <div class="border-t border-zinc-200 dark:border-zinc-700 px-5 py-3 text-sm">
                            @if ($router->auto_provisioned_at)
                                <span class="text-emerald-600 dark:text-emerald-400">&check; {{ __('Provisioning confirmed :time', ['time' => $router->auto_provisioned_at->diffForHumans()]) }}</span>
                            @else
                                <span class="text-zinc-500 dark:text-zinc-400">{{ __('Awaiting first connection — provisioning will complete automatically once this router is reachable.') }}</span>
                            @endif
                        </div>
                    </section>

                    <section class="min-w-0 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 shadow-sm">
                        <div class="border-b border-zinc-200 dark:border-zinc-700 px-5 py-4">
                            <h2 class="text-base font-semibold">{{ __('Customer Self-Service Link') }}</h2>
                            <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                                {{ __('A free trial\'s internet access only lasts as long as the device\'s captive-portal sign-in browser stays open -- both iOS and Android close it automatically the instant real internet is confirmed, before a customer can browse back to packages. Print or post this flyer at the location, and the trial\'s own confirmation screen links to it too, so a customer can scan it from their own browser anytime to view packages, check their balance, or buy a voucher -- no mac/nasid parameters needed, it recognizes the device from a cookie set on its first captive-portal visit.') }}
                            </p>
                        </div>
                        @php
                            $connectQrFilename = str($router->shop->name.'-'.$router->name)->slug().'-qr.png';
                            $hotspotSsid = $router->provisioning_settings['hotspot_ssid'] ?? 'MMS Hotspot';
                        @endphp
                        <div
                            id="router-connect-link-print-area"
                            class="p-5"
                            x-data="{ copied: false, downloading: false }"
                            data-connect-url="{{ $connectUrl }}"
                            data-qr-filename="{{ $connectQrFilename }}"
                        >
                            {{--
                                2026-10-05, direct request: printed/posted at the
                                shop as a flyer, not just an admin-facing QR card --
                                the same box is what's shown on screen (so an admin
                                can preview exactly what will print before printing
                                it) and what prints, sized for A4 via the @page rule
                                below. Portrait is the sensible default for a
                                flyer-shaped poster (logo/steps stacked above a
                                centered QR) -- landscape is left to the browser's
                                own print dialog, which every browser already offers
                                as a one-click override, rather than building a
                                second custom layout/toggle for it.
                            --}}
                            <div class="mx-auto max-w-md rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white p-6 text-center text-zinc-950 print:max-w-none print:rounded-none print:border-0 print:p-0">
                                <p class="text-sm font-medium" style="color: {{ $router->shop->tenant->brand_color ?? '#0f766e' }}">{{ $router->shop->tenant->company_name }}</p>
                                <h1 class="mt-1 text-2xl font-bold">{{ $router->shop->name }} Wi-Fi</h1>

                                {{--
                                    2026-10-10, confirmed live: a device's
                                    OS-owned captive-portal login browser
                                    (iOS Captive Network Assistant, Android
                                    CaptivePortalLogin) does not reliably
                                    carry cookies across separate portal
                                    visits, so the automated MAC-recovery
                                    feature (shops.auto_recover_mac_changes)
                                    cannot be counted on for phones -- the
                                    one device category a randomized MAC
                                    actually affects. Prevention beats
                                    recovery here: this note tells a
                                    customer how to turn off per-network MAC
                                    randomization BEFORE they ever pay, so
                                    the problem never happens for them at
                                    all, regardless of whether that setting
                                    is on for this shop.
                                --}}
                                <div class="mx-auto mt-4 max-w-sm rounded-md border border-amber-200 bg-amber-50 p-3 text-left text-xs leading-5 text-amber-900">
                                    <p class="font-semibold">{{ __('Before you connect: turn off "Private Address"') }}</p>
                                    <p class="mt-1"><span class="font-medium">{{ __('iPhone:') }}</span> {{ __('Settings → Wi-Fi → tap the (i) next to this network → turn off') }} <span class="font-medium">{{ __('Private Wi-Fi Address') }}</span>.</p>
                                    <p class="mt-1"><span class="font-medium">{{ __('Android:') }}</span> {{ __('Wi-Fi settings → tap this network → Privacy → choose') }} <span class="font-medium">{{ __('Use device MAC') }}</span>.</p>
                                    <p class="mt-1">{{ __('Skipping this can get you asked to pay again later for access you already own.') }}</p>
                                </div>

                                <ol class="mx-auto mt-5 max-w-sm space-y-3 text-left text-sm leading-6">
                                    <li class="flex gap-3">
                                        <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-zinc-950 text-xs font-bold text-white">1</span>
                                        <span>{{ __('Connect your phone\'s Wi-Fi to') }} <span class="font-semibold">&ldquo;{{ $hotspotSsid }}&rdquo;</span>.</span>
                                    </li>
                                    <li class="flex gap-3">
                                        <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-zinc-950 text-xs font-bold text-white">2</span>
                                        <span>{{ __('Open your browser -- a sign-in page opens automatically.') }}</span>
                                    </li>
                                    <li class="flex gap-3">
                                        <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-zinc-950 text-xs font-bold text-white">3</span>
                                        <span>{{ __('Pick a package (or start the free trial) and follow the payment steps.') }}</span>
                                    </li>
                                    <li class="flex gap-3">
                                        <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-zinc-950 text-xs font-bold text-white">4</span>
                                        <span>{{ __('Stuck, or asked to pay again? Scan the code below anytime to check your balance, buy more, or get a voucher.') }}</span>
                                    </li>
                                </ol>

                                {{-- 2026-10-02: the download button reads this rendered SVG straight
                                     back out of the DOM ($refs.qrSvgHolder.innerHTML) rather than
                                     piping the (very long) SVG markup through a Blade @js() call --
                                     a @js() call embedded inside a long/multi-line Alpine attribute
                                     on a component tag tripped Livewire's morph-aware Blade compiler
                                     ("regular expression is too large"), confirmed by reproducing it
                                     with this exact combination and resolving it by never putting the
                                     SVG string through that path at all. --}}
                                <div class="[&_svg]:h-48 [&_svg]:w-48 mx-auto mt-5 w-fit rounded-md border border-zinc-200 bg-white p-2" x-ref="qrSvgHolder">
                                    {!! $connectQrSvg !!}
                                </div>

                                <p class="mt-3 text-xs text-zinc-500">{{ __('Or visit:') }}</p>
                                <p class="break-all font-mono text-xs font-medium text-zinc-700">{{ $connectUrl }}</p>

                                @if ($router->shop->contactPhone())
                                    <p class="mt-3 text-xs text-zinc-500">{{ __('Need help? Call :phone', ['phone' => $router->shop->contactPhone()]) }}</p>
                                @endif
                            </div>

                            <div class="mx-auto mt-4 max-w-md print:hidden">
                                <input
                                    type="text"
                                    readonly
                                    value="{{ $connectUrl }}"
                                    x-ref="connectUrlInput"
                                    onclick="this.select()"
                                    class="w-full rounded-md border border-zinc-300 dark:border-zinc-600 bg-white dark:bg-zinc-800 px-3 py-2 font-mono text-sm text-zinc-700 dark:text-zinc-300"
                                >
                                <p class="mt-1 text-xs text-zinc-400 dark:text-zinc-500">{{ __('Tap the link to select it if the copy button doesn\'t work in this browser. Need landscape instead of portrait? Pick it in the print dialog that opens -- every browser offers that as a built-in option.') }}</p>
                                <div class="mt-3 flex flex-wrap justify-center gap-2">
                                    <flux:button type="button" variant="outline" size="sm" icon="clipboard" @click="try { copied = await window.copyText($root.dataset.connectUrl) } catch (e) { copied = false }; if (! copied) { $refs.connectUrlInput.select() }; setTimeout(() => copied = false, 1800)">
                                        <span x-show="! copied">{{ __('Copy link') }}</span>
                                        <span x-cloak x-show="copied">{{ __('Copied') }}</span>
                                    </flux:button>
                                    <flux:button type="button" variant="outline" size="sm" icon="printer" @click="window.print()">
                                        {{ __('Print flyer') }}
                                    </flux:button>
                                    <flux:button type="button" variant="outline" size="sm" icon="arrow-down-tray" x-bind:disabled="downloading" @click="downloading = true; await window.downloadSvgAsPng($refs.qrSvgHolder.innerHTML, $root.dataset.qrFilename); downloading = false">
                                        <span x-show="! downloading">{{ __('Download QR') }}</span>
                                        <span x-cloak x-show="downloading">{{ __('Downloading...') }}</span>
                                    </flux:button>
                                </div>
                            </div>
                        </div>
                    </section>

                    {{--
                        2026-10-02: scoped so "Print" above only ever prints this
                        one card, not the whole admin page (sidebar, tabs, every
                        other section) -- the standard "hide everything, then
                        re-reveal one subtree and pull it to the page origin"
                        trick, since the target is nested deep inside layout
                        wrappers rather than a direct child of <body>. A4 sizing
                        (2026-10-05, direct request) is a hint most browsers honor
                        but still let the user override in their own print
                        dialog -- orientation is deliberately left to that same
                        dialog rather than a second custom layout.
                    --}}
                    <style>
                        @media print {
                            @page { size: A4 portrait; margin: 1.5cm; }
                            body * { visibility: hidden; }
                            #router-connect-link-print-area, #router-connect-link-print-area * { visibility: visible; }
                            #router-connect-link-print-area { position: absolute; left: 0; top: 0; width: 100%; padding: 0; }
                        }
                    </style>

                    <section class="min-w-0 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 shadow-sm">
                        <div class="border-b border-zinc-200 dark:border-zinc-700 px-5 py-4">
                            <h2 class="text-base font-semibold">{{ __('Usage History') }}</h2>
                            <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Daily download/upload from FreeRADIUS accounting, last 30 days. A session\'s data is counted on the day it started.') }}</p>
                        </div>
                        <div class="p-5">
                            @if ($hasUsageHistory)
                                <flux:chart :value="$dailyUsage" class="aspect-[3/1]">
                                    <flux:chart.svg>
                                        <flux:chart.line field="download_gb" class="text-blue-500" />
                                        <flux:chart.line field="upload_gb" class="text-violet-500" />

                                        <flux:chart.axis axis="x" field="date">
                                            <flux:chart.axis.tick />
                                            <flux:chart.axis.line />
                                        </flux:chart.axis>
                                        <flux:chart.axis axis="y">
                                            <flux:chart.axis.grid />
                                            <flux:chart.axis.tick />
                                        </flux:chart.axis>
                                    </flux:chart.svg>

                                    <flux:chart.tooltip>
                                        <flux:chart.tooltip.heading field="date" />
                                        <flux:chart.tooltip.value field="download_gb" label="{{ __('Download') }}" suffix=" GB" />
                                        <flux:chart.tooltip.value field="upload_gb" label="{{ __('Upload') }}" suffix=" GB" />
                                    </flux:chart.tooltip>
                                </flux:chart>

                                <div class="mt-3 flex justify-center gap-4">
                                    <flux:chart.legend label="{{ __('Download') }}">
                                        <flux:chart.legend.indicator class="bg-blue-500" />
                                    </flux:chart.legend>
                                    <flux:chart.legend label="{{ __('Upload') }}">
                                        <flux:chart.legend.indicator class="bg-violet-500" />
                                    </flux:chart.legend>
                                </div>
                            @else
                                <p class="py-8 text-center text-sm text-zinc-500 dark:text-zinc-400">{{ __('No accounting data yet for this router in the last 30 days.') }}</p>
                            @endif
                        </div>
                    </section>

                    <section class="min-w-0 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 shadow-sm">
                        <h2 class="text-base font-semibold">{{ __('First-Setup Test Order') }}</h2>
                        <ol class="mt-4 space-y-3 text-sm text-zinc-600 dark:text-zinc-400">
                            <li><span class="font-medium text-zinc-950 dark:text-zinc-100">1.</span> {{ __('Paste the RouterOS script.') }}</li>
                            <li><span class="font-medium text-zinc-950 dark:text-zinc-100">2.</span> {{ __('Upload the generated') }} <code>{{ __('login.html') }}</code> {{ __('to the MikroTik hotspot files.') }}</li>
                            <li><span class="font-medium text-zinc-950 dark:text-zinc-100">3.</span> {{ __('On the Pi, run') }} <code>{{ __('sudo freeradius -X') }}</code> {{ __('while testing.') }}</li>
                            <li><span class="font-medium text-zinc-950 dark:text-zinc-100">4.</span> {{ __('Clear the phone from MikroTik active/host lists before retesting.') }}</li>
                        </ol>
                    </section>

                    <section class="min-w-0 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 shadow-sm">
                        <h2 class="text-base font-semibold">{{ __('Retest Commands') }}</h2>
                        <div class="mt-4 grid min-w-0 gap-4 md:grid-cols-2">
                            <div class="min-w-0 rounded-md bg-zinc-50 dark:bg-zinc-800 p-4">
                                <p class="text-sm font-medium">{{ __('MikroTik') }}</p>
                                <pre class="mt-2 block max-w-full overflow-x-auto text-xs leading-5 text-zinc-800 dark:text-zinc-200"><code class="block min-w-max">{{ __('/ip hotspot active remove [find mac-address="AA:BB:CC:DD:EE:FF"]') }}
{{ __('/ip hotspot host remove [find mac-address="AA:BB:CC:DD:EE:FF"]') }}</code></pre>
                            </div>
                            <div class="min-w-0 rounded-md bg-zinc-50 dark:bg-zinc-800 p-4">
                                <p class="text-sm font-medium">{{ __('Pi') }}</p>
                                <pre class="mt-2 block max-w-full overflow-x-auto text-xs leading-5 text-zinc-800 dark:text-zinc-200"><code class="block min-w-max">{{ __('sudo systemctl stop freeradius') }}
{{ __('sudo freeradius -X') }}</code></pre>
                            </div>
                        </div>
                    </section>
                </flux:tab.panel>

                <flux:tab.panel name="port-map" class="space-y-6">
                    <div class="flex justify-end">
                        <a href="{{ route('admin.routers.index', ['open_edit' => $router->id, 'step' => 2]) }}" wire:navigate class="rounded-md border border-zinc-200 dark:border-zinc-700 px-3 py-1.5 text-xs font-medium text-blue-600 hover:bg-zinc-50 dark:hover:bg-zinc-800">{{ __('Edit ports') }}</a>
                    </div>
                    <livewire:admin.router-port-map :router="$router" :key="'port-map-'.$router->id" />
                    <livewire:admin.router-network-docs :router="$router" :key="'network-docs-'.$router->id" />
                </flux:tab.panel>

                <flux:tab.panel name="fresh-infra" class="space-y-6">
                    <section class="min-w-0 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 shadow-sm">
                        <div class="border-b border-zinc-200 dark:border-zinc-700 px-5 py-4">
                            <div class="flex flex-col justify-between gap-3 md:flex-row md:items-start">
                                <div>
                                    <h2 class="text-base font-semibold">{{ __('Fresh MikroTik Infrastructure Script') }}</h2>
                                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Use this for new/no-default-config routers. It prepares VLANs, Starlink-friendly PCQ queues, POS access, PPPoE, hotspot, WireGuard, and RADIUS.') }}</p>
                                </div>
                                <div class="flex items-center gap-3">
                                    <flux:badge color="amber">{{ __('Review variables first') }}</flux:badge>
                                    @if ($router->api_username)
                                        <form method="POST" action="{{ route('admin.routers.push-fresh-infrastructure', $router) }}" onsubmit="return confirm('This pushes the FULL VLAN/bridge/hotspot/POS/staff/QoS/firewall configuration live to the router over the API -- the same effect as pasting this whole script by hand. Only run this on a router that has not had it applied yet: unlike \'Provision via API\' elsewhere on this page, this is NOT safe to run twice -- running it again will create duplicate VLANs, firewall rules, and DHCP servers, the same as pasting the script twice. Continue?');">
                                            @csrf
                                            <button type="submit" class="rounded-md border border-zinc-200 dark:border-zinc-700 px-3 py-1.5 text-xs font-medium text-blue-600 hover:bg-zinc-50 dark:hover:bg-zinc-800">{{ __('Push via API (run once)') }}</button>
                                        </form>
                                    @endif
                                </div>
                            </div>
                        </div>
                        <x-script-block>{{ $freshInfrastructureScript }}</x-script-block>
                    </section>

                    <section class="min-w-0 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 shadow-sm">
                        <div class="border-b border-zinc-200 dark:border-zinc-700 px-5 py-4">
                            <div class="flex flex-col justify-between gap-3 md:flex-row md:items-start">
                                <div>
                                    <h2 class="text-base font-semibold">{{ __('Trunk Port Sync') }}</h2>
                                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Pushes just the configured AP/switch trunk port(s)\' bridge membership and VLAN tagging live -- unlike the script above, this is additive-only and safe to re-run. It only ever adds what\'s missing (a trunk port\'s bridge membership, a missing VLAN tag); it never removes anything, and it refuses outright on a router whose trunk port reports a hardware switch chip. A VLAN with no existing bridge-vlan row yet is reported, not created -- run Fresh Infrastructure Script (or add it by hand) for that VLAN first.') }}</p>
                                </div>
                                <div class="flex items-center gap-3">
                                    <flux:badge color="blue">{{ __('Safe to re-run') }}</flux:badge>
                                    @if ($router->api_username)
                                        <form method="POST" action="{{ route('admin.routers.sync-trunk-ports', $router) }}" onsubmit="return confirm('This checks the trunk port(s) configured in your saved settings and, over the live API: adds any missing as a bridge-lan member, and tags any missing onto an already-existing VLAN\'s bridge-vlan row. It never removes a bridge port or VLAN tag, and refuses entirely if this router\'s trunk port reports a hardware switch chip. Continue?');">
                                            @csrf
                                            <button type="submit" class="rounded-md border border-zinc-200 dark:border-zinc-700 px-3 py-1.5 text-xs font-medium text-blue-600 hover:bg-zinc-50 dark:hover:bg-zinc-800">{{ __('Sync trunk ports') }}</button>
                                        </form>
                                    @endif
                                </div>
                            </div>
                        </div>
                    </section>

                    <section class="min-w-0 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 shadow-sm">
                        <h2 class="text-base font-semibold">{{ __('Infrastructure Profiles') }}</h2>
                        <div class="mt-4 space-y-3">
                            @foreach ($infrastructureProfiles as $key => $profile)
                                <div class="rounded-md border border-zinc-200 dark:border-zinc-700 p-3">
                                    <div class="flex items-start justify-between gap-3">
                                        <p class="text-sm font-medium">{{ $profile['name'] }}</p>
                                        @if ($key === 'starlink_plaza')
                                            <flux:badge color="blue">{{ __('Default') }}</flux:badge>
                                        @endif
                                    </div>
                                    <p class="mt-1 text-xs leading-5 text-zinc-500 dark:text-zinc-400">{{ $profile['summary'] }}</p>
                                    <p class="mt-2 text-xs font-medium text-zinc-600 dark:text-zinc-400">{{ $profile['capacity'] }}</p>
                                </div>
                            @endforeach
                        </div>
                    </section>
                </flux:tab.panel>

                <flux:tab.panel name="hotspot" class="space-y-6">
                    <livewire:admin.router-network-settings-card :router="$router" network="hotspot" :key="'hotspot-settings-'.$router->id" />

                    <section class="min-w-0 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 shadow-sm">
                        <div class="border-b border-zinc-200 dark:border-zinc-700 px-5 py-4">
                            <div class="flex flex-col justify-between gap-3 md:flex-row md:items-start">
                                <div>
                                    <h2 class="text-base font-semibold">{{ __('RouterOS Script') }}</h2>
                                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Paste this into MikroTik RouterOS terminal after confirming the config values, or apply it live over the API once the Bootstrap Script (Overview tab) has run.') }}</p>
                                </div>
                                @if ($router->api_username)
                                    <flux:modal.trigger name="provision-hotspot-confirm">
                                        <button type="button" class="rounded-md border border-zinc-200 dark:border-zinc-700 px-3 py-1.5 text-xs font-medium text-blue-600 hover:bg-zinc-50 dark:hover:bg-zinc-800">{{ __('Provision via API') }}</button>
                                    </flux:modal.trigger>
                                    <flux:modal name="provision-hotspot-confirm" class="md:w-lg" :dismissible="true">
                                        <div class="space-y-5">
                                            <div>
                                                <flux:heading size="lg">{{ __('Provision hotspot via API') }}</flux:heading>
                                                <flux:text class="mt-2">{{ __('This pushes the RADIUS client, hotspot profile, walled-garden entries, and the hotspot login page to the router live over the API.') }}</flux:text>
                                            </div>
                                            <div class="flex justify-end gap-3">
                                                <flux:modal.close>
                                                    <flux:button type="button" variant="ghost">{{ __('Cancel') }}</flux:button>
                                                </flux:modal.close>
                                                <form method="POST" action="{{ route('admin.routers.provision-hotspot', $router) }}">
                                                    @csrf
                                                    <flux:button type="submit" variant="primary">{{ __('Provision via API') }}</flux:button>
                                                </form>
                                            </div>
                                        </div>
                                    </flux:modal>
                                @endif
                            </div>
                        </div>
                        <x-script-block>{{ $script }}</x-script-block>
                    </section>

                    <section class="min-w-0 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 shadow-sm">
                        <div class="border-b border-zinc-200 dark:border-zinc-700 px-5 py-4">
                            <h2 class="text-base font-semibold">{{ __('MikroTik login.html') }}</h2>
                            <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Upload this file to the MikroTik hotspot folder so phones redirect to the package picker.') }}</p>
                        </div>
                        <x-script-block>{{ $loginTemplate }}</x-script-block>
                    </section>
                </flux:tab.panel>

                <flux:tab.panel name="pppoe" class="space-y-6">
                    <livewire:admin.router-network-settings-card :router="$router" network="pppoe" :key="'pppoe-settings-'.$router->id" />

                    <section class="min-w-0 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 shadow-sm">
                        <div class="border-b border-zinc-200 dark:border-zinc-700 px-5 py-4">
                            <div class="flex flex-col justify-between gap-3 md:flex-row md:items-start">
                                <div>
                                    <h2 class="text-base font-semibold">{{ __('RouterOS PPPoE Script') }}</h2>
                                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Use this when this router will serve PPPoE subscribers instead of, or alongside, hotspot users. Creates the PPPoE VLAN, addressing, and untagged ports itself -- no need for Fresh Infrastructure Script to have run first. Package bandwidth is applied by RADIUS, so the router profile should remain generic. Or apply it live over the API once the Bootstrap Script (Overview tab) has run.') }}</p>
                                </div>
                                @if ($router->api_username)
                                    <flux:modal.trigger name="provision-pppoe-confirm">
                                        <button type="button" class="rounded-md border border-zinc-200 dark:border-zinc-700 px-3 py-1.5 text-xs font-medium text-blue-600 hover:bg-zinc-50 dark:hover:bg-zinc-800">{{ __('Provision via API') }}</button>
                                    </flux:modal.trigger>
                                    <flux:modal name="provision-pppoe-confirm" class="md:w-lg" :dismissible="true">
                                        <div class="space-y-5">
                                            <div>
                                                <flux:heading size="lg">{{ __('Provision PPPoE via API') }}</flux:heading>
                                                <flux:text class="mt-2">{{ __('This pushes the PPPoE VLAN/addressing/pool, RADIUS client, PPP/RADIUS settings, profile, and PPPoE server to the router live over the API.') }}</flux:text>
                                            </div>
                                            <div class="flex justify-end gap-3">
                                                <flux:modal.close>
                                                    <flux:button type="button" variant="ghost">{{ __('Cancel') }}</flux:button>
                                                </flux:modal.close>
                                                <form method="POST" action="{{ route('admin.routers.provision-pppoe', $router) }}">
                                                    @csrf
                                                    <flux:button type="submit" variant="primary">{{ __('Provision via API') }}</flux:button>
                                                </form>
                                            </div>
                                        </div>
                                    </flux:modal>
                                @endif
                            </div>
                        </div>
                        <x-script-block>{{ $pppoeScript }}</x-script-block>
                    </section>

                    <section class="min-w-0 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 shadow-sm">
                        <div class="flex flex-col justify-between gap-3 md:flex-row md:items-start">
                            <div>
                                <h2 class="text-base font-semibold">{{ __('PPPoE Bandwidth Check') }}</h2>
                                <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('After a customer connects, confirm MikroTik received the RADIUS package speed and accounting is updating.') }}</p>
                            </div>
                            <flux:badge color="blue">{{ __('Mikrotik-Rate-Limit') }}</flux:badge>
                        </div>

                        <div class="mt-4 grid min-w-0 gap-4 md:grid-cols-2">
                            <div class="min-w-0 rounded-md bg-zinc-50 dark:bg-zinc-800 p-4">
                                <p class="text-sm font-medium">{{ __('Active PPPoE user') }}</p>
                                <pre class="mt-2 block max-w-full overflow-x-auto text-xs leading-5 text-zinc-800 dark:text-zinc-200"><code class="block min-w-max">{{ __('/ppp active print detail where name="customer001"') }}</code></pre>
                                <p class="mt-2 text-xs leading-5 text-zinc-500 dark:text-zinc-400">{{ __('Look for the customer username, caller ID, uptime, and assigned address.') }}</p>
                            </div>
                            <div class="min-w-0 rounded-md bg-zinc-50 dark:bg-zinc-800 p-4">
                                <p class="text-sm font-medium">{{ __('Dynamic bandwidth queue') }}</p>
                                <pre class="mt-2 block max-w-full overflow-x-auto text-xs leading-5 text-zinc-800 dark:text-zinc-200"><code class="block min-w-max">{{ __('/queue simple print where dynamic=yes') }}</code></pre>
                                <p class="mt-2 text-xs leading-5 text-zinc-500 dark:text-zinc-400">{{ __('The dynamic queue should reflect the selected package bandwidth, for example 5M/10M.') }}</p>
                            </div>
                        </div>
                    </section>

                    <section class="min-w-0 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 shadow-sm">
                        <h2 class="text-base font-semibold">{{ __('PPPoE Notes') }}</h2>
                        <ul class="mt-4 space-y-3 text-sm text-zinc-600 dark:text-zinc-400">
                            <li>{{ __('Use PPPoE for fixed subscribers with username/password credentials.') }}</li>
                            <li>{{ __('Client addressing uses a real PPP address pool (') }}<code>{{ __('pool-pppoe') }}</code>{{ __(', via') }} <code>{{ __('remote-address') }}</code>{{ __(') -- PPP assigns each session\'s IP itself via IPCP, not DHCP, so there\'s no DHCP server for PPPoE. If this router doesn\'t use this app\'s own VLAN scheme at all, change') }} <code>{{ __('interface=vlan-pppoe') }}</code> {{ __('in the script to the subscriber VLAN or LAN bridge.') }}</li>
                            <li>{{ __('Set bandwidth on the package in MMS Radius. FreeRADIUS sends it to MikroTik as') }} <code>{{ __('Mikrotik-Rate-Limit') }}</code>.</li>
                            <li>{{ __('Customer CPE WAN mode should be PPPoE client.') }}</li>
                        </ul>
                    </section>
                </flux:tab.panel>

                <flux:tab.panel name="pos" class="space-y-6">
                    <livewire:admin.router-network-settings-card :router="$router" network="pos" :key="'pos-settings-'.$router->id" />

                    <section class="min-w-0 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 shadow-sm">
                        <div class="border-b border-zinc-200 dark:border-zinc-700 px-5 py-4">
                            <div class="flex flex-col justify-between gap-3 md:flex-row md:items-start">
                                <div>
                                    <h2 class="text-base font-semibold">{{ __('RouterOS POS Script') }}</h2>
                                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Binds the POS SSID to MAC-auth against MMS Radius -- only a MAC address registered and active in POS Devices gets past this VLAN, even though every device shares the same Wi-Fi password to associate. Requires the POS VLAN already set up (Fresh Infrastructure Script tab) and the Hotspot Script already applied at least once for its shared RADIUS client. Apply live over the API independently of the Hotspot/PPPoE scripts, or paste by hand.') }}</p>
                                </div>
                                @if ($router->api_username)
                                    <flux:modal.trigger name="provision-pos-confirm">
                                        <button type="button" class="rounded-md border border-zinc-200 dark:border-zinc-700 px-3 py-1.5 text-xs font-medium text-blue-600 hover:bg-zinc-50 dark:hover:bg-zinc-800">{{ __('Provision via API') }}</button>
                                    </flux:modal.trigger>
                                    <flux:modal name="provision-pos-confirm" class="md:w-lg" :dismissible="true">
                                        <div class="space-y-5">
                                            <div>
                                                <flux:heading size="lg">{{ __('Provision POS via API') }}</flux:heading>
                                                <flux:text class="mt-2">{{ __('This pushes only the POS MAC-auth hotspot profile and server to the router live over the API -- it does not touch the customer hotspot or PPPoE.') }}</flux:text>
                                            </div>
                                            <div class="flex justify-end gap-3">
                                                <flux:modal.close>
                                                    <flux:button type="button" variant="ghost">{{ __('Cancel') }}</flux:button>
                                                </flux:modal.close>
                                                <form method="POST" action="{{ route('admin.routers.provision-pos', $router) }}">
                                                    @csrf
                                                    <flux:button type="submit" variant="primary">{{ __('Provision via API') }}</flux:button>
                                                </form>
                                            </div>
                                        </div>
                                    </flux:modal>
                                @endif
                            </div>
                        </div>
                        <x-script-block>{{ $posScript }}</x-script-block>
                    </section>

                    <section class="min-w-0 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 shadow-sm">
                        <h2 class="text-base font-semibold">{{ __('POS Notes') }}</h2>
                        <ul class="mt-4 space-y-3 text-sm text-zinc-600 dark:text-zinc-400">
                            <li>{{ __('Register each POS terminal\'s MAC address under') }} <a href="{{ route('admin.pos-devices.index') }}" wire:navigate class="text-blue-600 hover:underline">{{ __('POS Devices') }}</a> {{ __('before relying on this -- an unregistered MAC will not pass MAC-auth once this is applied.') }}</li>
                            <li>{{ __('Renewing or letting a device expire in POS Devices takes effect the next time it associates -- no re-provisioning needed for that.') }}</li>
                            <li>{{ __('If this router has never had the Hotspot Script (or Bootstrap/Fresh Infrastructure scripts) applied, POS MAC-auth will fail RADIUS lookups even if this push itself reports success -- POS shares that RADIUS client rather than adding its own.') }}</li>
                        </ul>
                    </section>
                </flux:tab.panel>

                <flux:tab.panel name="staff" class="space-y-6">
                    <section class="min-w-0 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 shadow-sm">
                        <div class="border-b border-zinc-200 dark:border-zinc-700 px-5 py-4">
                            <div class="flex flex-col justify-between gap-3 md:flex-row md:items-start">
                                <div>
                                    <h2 class="text-base font-semibold">{{ __('RouterOS Staff & Management Wi-Fi Script') }}</h2>
                                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Binds a MAC-auth hotspot to the Staff/Management VLANs -- only a MAC address registered and active under Trusted Wi-Fi Devices gets access, whether the device reaches the VLAN via MikroTik\'s built-in Wi-Fi, an external AP bridged into an extra access port, or a directly wired connection (the same way POS already works with or without wireless). When "This router has built-in Wi-Fi" is on, the script also creates the virtual SSID itself plus a second, wireless-only access-list layer. Apply live over the API independently of the Hotspot/PPPoE/POS scripts, or paste by hand.') }}</p>
                                </div>
                                @if ($router->api_username)
                                    <flux:modal.trigger name="provision-staff-confirm">
                                        <button type="button" class="rounded-md border border-zinc-200 dark:border-zinc-700 px-3 py-1.5 text-xs font-medium text-blue-600 hover:bg-zinc-50 dark:hover:bg-zinc-800">{{ __('Provision via API') }}</button>
                                    </flux:modal.trigger>
                                    <flux:modal name="provision-staff-confirm" class="md:w-lg" :dismissible="true">
                                        <div class="space-y-5">
                                            <div>
                                                <flux:heading size="lg">{{ __('Provision Staff/Management Wi-Fi via API') }}</flux:heading>
                                                <flux:text class="mt-2">{{ __('This pushes the Staff/Management MAC-auth hotspot and, when this router has built-in Wi-Fi, the trusted-device access list too -- it does not touch the customer hotspot, PPPoE, or POS. Re-run any time after registering, editing, or removing a Trusted Wi-Fi Device; the scheduled auto-provisioning sync also does this automatically every few minutes.') }}</flux:text>
                                            </div>
                                            <div class="flex justify-end gap-3">
                                                <flux:modal.close>
                                                    <flux:button type="button" variant="ghost">{{ __('Cancel') }}</flux:button>
                                                </flux:modal.close>
                                                <form method="POST" action="{{ route('admin.routers.provision-staff-wifi', $router) }}">
                                                    @csrf
                                                    <flux:button type="submit" variant="primary">{{ __('Provision via API') }}</flux:button>
                                                </form>
                                            </div>
                                        </div>
                                    </flux:modal>
                                @endif
                            </div>
                        </div>
                        <x-script-block>{{ $staffScript }}</x-script-block>
                    </section>

                    <section class="min-w-0 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 shadow-sm">
                        <h2 class="text-base font-semibold">{{ __('Staff / Management Wi-Fi Notes') }}</h2>
                        <ul class="mt-4 space-y-3 text-sm text-zinc-600 dark:text-zinc-400">
                            <li>{{ __('Register each staff/admin device\'s MAC address under') }} <a href="{{ route('admin.trusted-wifi-devices.index') }}" wire:navigate class="text-blue-600 hover:underline">{{ __('Trusted Wi-Fi Devices') }}</a> {{ __('(network: Staff or Management) -- an unregistered MAC will not get access once this is applied, whether it\'s connecting over built-in Wi-Fi, an external AP, or a wired port.') }}</li>
                            <li>{{ __('The MAC-auth hotspot works with or without "This router has built-in Wi-Fi" -- it\'s bound to the VLAN itself, the same way POS\'s already does. The wifi access-list is an additional, wireless-only layer on top of it.') }}</li>
                            <li>{{ __('If no devices are registered yet for a network, its wifi access-list is left open (no default-deny) so a brand-new setup can\'t accidentally lock out the admin\'s own device before anything has been registered. The MAC-auth hotspot has no such exception -- it always requires a registered MAC.') }}</li>
                            <li>{{ __('"Provision via API" syncs the MAC-auth hotspot and (when built-in Wi-Fi is on) the wifi access-list -- it does not create the Staff/Management SSID itself if it doesn\'t exist yet. Paste this script by hand first (or re-run Fresh Infrastructure Script) if a wireless SSID is missing.') }}</li>
                            <li>{{ __('Requires a RADIUS client for the "hotspot" service already added (Hotspot Script tab, or the Bootstrap/Fresh Infrastructure scripts) -- Staff/Management share that RADIUS client rather than adding their own.') }}</li>
                        </ul>
                    </section>
                </flux:tab.panel>

                <flux:tab.panel name="lan" class="space-y-6">
                    <livewire:admin.router-network-settings-card :router="$router" network="lan" :key="'lan-settings-'.$router->id" />

                    <section class="min-w-0 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 shadow-sm">
                        <div class="border-b border-zinc-200 dark:border-zinc-700 px-5 py-4">
                            <div class="flex flex-col justify-between gap-3 md:flex-row md:items-start">
                                <div>
                                    <h2 class="text-base font-semibold">{{ __('RouterOS LAN Script') }}</h2>
                                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('A plain routed network for other routers/devices to plug into directly -- open and plug-and-go (no registration, no captive portal), trusted because it\'s a physical cable into a dedicated port/VLAN. Each connected device is throttled independently to the same cap via PCQ, so it never shares one pipe with the others. Apply live over the API independently of the other scripts, or paste by hand.') }}</p>
                                </div>
                                @if ($router->api_username)
                                    <flux:modal.trigger name="provision-lan-confirm">
                                        <button type="button" class="rounded-md border border-zinc-200 dark:border-zinc-700 px-3 py-1.5 text-xs font-medium text-blue-600 hover:bg-zinc-50 dark:hover:bg-zinc-800">{{ __('Provision via API') }}</button>
                                    </flux:modal.trigger>
                                    <flux:modal name="provision-lan-confirm" class="md:w-lg" :dismissible="true">
                                        <div class="space-y-5">
                                            <div>
                                                <flux:heading size="lg">{{ __('Provision LAN port via API') }}</flux:heading>
                                                <flux:text class="mt-2">{{ __('This pushes only the LAN VLAN/addressing and its per-device bandwidth cap to the router live over the API -- it does not touch the customer hotspot, PPPoE, POS, or Staff/Management.') }}</flux:text>
                                            </div>
                                            <div class="flex justify-end gap-3">
                                                <flux:modal.close>
                                                    <flux:button type="button" variant="ghost">{{ __('Cancel') }}</flux:button>
                                                </flux:modal.close>
                                                <form method="POST" action="{{ route('admin.routers.provision-lan', $router) }}">
                                                    @csrf
                                                    <flux:button type="submit" variant="primary">{{ __('Provision via API') }}</flux:button>
                                                </form>
                                            </div>
                                        </div>
                                    </flux:modal>
                                @endif
                            </div>
                        </div>
                        <x-script-block>{{ $lanScript }}</x-script-block>
                    </section>

                    <section class="min-w-0 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 shadow-sm">
                        <h2 class="text-base font-semibold">{{ __('LAN Notes') }}</h2>
                        <ul class="mt-4 space-y-3 text-sm text-zinc-600 dark:text-zinc-400">
                            <li>{{ __('No registration and no login page -- any device plugged into this port (or an extra LAN port) gets a DHCP lease and routed internet access automatically. Trusted because it\'s a physical cable into a dedicated port/VLAN, the same reasoning the Pi/management port already relies on.') }}</li>
                            <li>{{ __('Per-device download/upload limits (Features step of the wizard, or the "Edit LAN settings" button above) cap each connected device independently via PCQ -- three downstream routers each get up to the configured rate, not one shared pipe split three ways.') }}</li>
                            <li>{{ __('Isolated from the management/hotspot/staff/POS networks the same way POS is isolated from them -- a LAN client cannot reach those private subnets, only the internet.') }}</li>
                            <li>{{ __('This script is NOT idempotent, same as the Fresh Infrastructure Script -- do not paste it twice on a router that already has the LAN VLAN/addressing, whether from an earlier paste of this script or from Fresh Infrastructure Script having already included it.') }}</li>
                        </ul>
                    </section>
                </flux:tab.panel>

                <flux:tab.panel name="ap-guide">
                    <section class="min-w-0 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 shadow-sm">
                        <div class="border-b border-zinc-200 dark:border-zinc-700 px-5 py-4">
                            <h2 class="text-base font-semibold">{{ __('AP / SSID / VLAN Guide') }}</h2>
                            <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Use this when configuring Ruijie, Omada, Wavlink, or any tenant access point that supports multiple SSIDs.') }}</p>
                        </div>
                        <x-script-block>{{ $accessPointGuide }}</x-script-block>
                    </section>
                </flux:tab.panel>

                <flux:tab.panel name="live" class="space-y-6">
                    @if ($router->api_username)
                        <section class="min-w-0 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 shadow-sm">
                            <div class="border-b border-zinc-200 dark:border-zinc-700 px-5 py-4">
                                <h2 class="text-base font-semibold">{{ __('Live Bandwidth') }}</h2>
                                <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Polls the RouterOS API every 5 seconds. Requires the script\'s RouterOS API section to be applied on the physical router.') }}</p>
                            </div>
                            <div class="p-5">
                                <livewire:admin.router-live-monitor :router="$router" :key="'live-'.$router->id" />
                            </div>
                        </section>

                        <section class="min-w-0 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 shadow-sm">
                            <div class="border-b border-zinc-200 dark:border-zinc-700 px-5 py-4">
                                <h2 class="text-base font-semibold">{{ __('Wi-Fi Scan') }}</h2>
                                <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('On-demand scan of nearby Wi-Fi networks from this router\'s radio.') }}</p>
                            </div>
                            <div class="p-5">
                                <livewire:admin.router-wifi-scan :router="$router" :key="'wifi-scan-'.$router->id" />
                            </div>
                        </section>

                        <section class="min-w-0 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 shadow-sm">
                            <div class="border-b border-zinc-200 dark:border-zinc-700 px-5 py-4">
                                <h2 class="text-base font-semibold">{{ __('Connected Devices') }}</h2>
                                <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Live DHCP leases per network -- works regardless of which access point (built-in Wi-Fi or an external AP like Ruijie) the client associated to.') }}</p>
                            </div>
                            <div class="p-5">
                                <livewire:admin.router-connected-devices :router="$router" :key="'connected-devices-'.$router->id" />
                            </div>
                        </section>

                        <section class="min-w-0 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 shadow-sm">
                            <div class="border-b border-zinc-200 dark:border-zinc-700 px-5 py-4">
                                <h2 class="text-base font-semibold">{{ __('Hotspot Login Page') }}</h2>
                                <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('"Provision via API" already pushes this to the default directory automatically. Use this if the router\'s hotspot server uses a different directory.') }}</p>
                            </div>
                            <div class="p-5">
                                <livewire:admin.router-hotspot-login-page :router="$router" :key="'hotspot-login-page-'.$router->id" />
                            </div>
                        </section>

                        <section class="min-w-0 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 shadow-sm">
                            <div class="border-b border-zinc-200 dark:border-zinc-700 px-5 py-4">
                                <h2 class="text-base font-semibold">{{ __('Console') }}</h2>
                                <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Read-only RouterOS terminal — run any') }} <code>{{ __('print') }}</code> {{ __('command against this router over the API.') }}</p>
                            </div>
                            <div class="p-5">
                                <livewire:admin.router-console :router="$router" :key="'console-'.$router->id" />
                            </div>
                        </section>
                    @else
                        <section class="min-w-0 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 shadow-sm">
                            <p class="text-sm text-zinc-500 dark:text-zinc-400">{{ __('Live bandwidth and Wi-Fi scanning need RouterOS API credentials first. Generate them from the Router Details card, then re-run the script on this router.') }}</p>
                        </section>
                    @endif
                </flux:tab.panel>

                <flux:tab.panel name="insight" class="space-y-6">
                    <section class="min-w-0 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 shadow-sm">
                        <livewire:admin.router-insight :router="$router" :key="'insight-'.$router->id" />
                    </section>
                </flux:tab.panel>

                <flux:tab.panel name="availability" class="space-y-6">
                    <section class="min-w-0 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 shadow-sm">
                        <livewire:admin.router-availability :router="$router" :key="'availability-'.$router->id" />
                    </section>
                </flux:tab.panel>
            </flux:tab.group>
        </div>
    </div>
</x-layouts.admin>
