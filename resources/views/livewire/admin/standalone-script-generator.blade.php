<div>
    <style>
        @media print {
            .no-print { display: none !important; }
            .print-only { display: block !important; }
        }
        .print-only { display: none; }
    </style>

    <div class="no-print">
        <div class="mb-5 flex items-center gap-2 text-sm">
            @foreach (['Router basics', 'Management network', 'Hotspot & profiles', 'Voucher template', 'Review & generate'] as $index => $label)
                @php($stepNumber = $index + 1)
                {{--
                    Only an already-reached step is clickable (goToStep() itself
                    also refuses to jump past the current step) -- a future,
                    not-yet-validated step has no "jump ahead" affordance, only
                    the Next button at the bottom, which validates first.
                --}}
                @if ($stepNumber < $step)
                    <button type="button" wire:click="goToStep({{ $stepNumber }})" class="flex items-center gap-2 cursor-pointer" title="Back to {{ $label }}">
                        <span class="flex h-6 w-6 items-center justify-center rounded-full text-xs font-semibold bg-zinc-950 text-white hover:bg-zinc-700 dark:hover:bg-zinc-300">{{ $stepNumber }}</span>
                        <span class="hidden text-xs font-medium text-zinc-500 dark:text-zinc-400 hover:text-zinc-950 dark:hover:text-zinc-100 md:inline">{{ $label }}</span>
                    </button>
                @else
                    <div class="flex items-center gap-2">
                        <span class="flex h-6 w-6 items-center justify-center rounded-full text-xs font-semibold {{ $step >= $stepNumber ? 'bg-zinc-950 text-white' : 'bg-zinc-100 dark:bg-zinc-800 text-zinc-500 dark:text-zinc-400' }}">{{ $stepNumber }}</span>
                        <span class="hidden text-xs font-medium {{ $step === $stepNumber ? 'text-zinc-950 dark:text-zinc-100' : 'text-zinc-500 dark:text-zinc-400' }} md:inline">{{ $label }}</span>
                    </div>
                @endif
                @if (! $loop->last)
                    <span class="h-px w-6 bg-zinc-200 dark:bg-zinc-700"></span>
                @endif
            @endforeach
        </div>

        @if ($step === 1)
            <div class="space-y-5 rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 shadow-sm">
                <div class="grid gap-5 md:grid-cols-2">
                    <flux:field>
                        <flux:label>{{ __('Router identity') }}</flux:label>
                        <flux:input wire:model.blur="router_identity" placeholder="{{ __('e.g. Bebeji-Router01') }}" />
                        <flux:description>{{ __('Internal admin-facing label (') }}<code>{{ __('/system identity') }}</code>{{ __('). Can differ from the hotspot name customers see.') }}</flux:description>
                        <flux:error name="router_identity" />
                    </flux:field>

                    <flux:field>
                        <flux:label>{{ __('Hotspot name') }}</flux:label>
                        <flux:input wire:model.blur="hotspot_name" placeholder="{{ __('e.g. Bebeji Hotspot') }}" />
                        <flux:description>{{ __('Shown to customers as the SSID and portal branding.') }}</flux:description>
                        <flux:error name="hotspot_name" />
                    </flux:field>
                </div>

                <flux:field>
                    <flux:label>{{ __('RouterOS version') }}</flux:label>
                    <flux:select wire:model.live="ros_version">
                        <flux:select.option value="7">{{ __('RouterOS 7') }}</flux:select.option>
                        <flux:select.option value="6">{{ __('RouterOS 6') }}</flux:select.option>
                    </flux:select>
                    <flux:description>{{ __('RouterOS 7 uses User Manager with the profiles and vouchers set up here (validity starts at first login). RouterOS 6 sets up User Manager with these profiles and limitations; you add users in the /userman web interface.') }}</flux:description>
                    <flux:error name="ros_version" />
                </flux:field>

                <flux:field>
                    <flux:checkbox wire:model.live="has_wireless" label="{{ __('This router has built-in wireless') }}" />
                    <flux:description>{{ __('Turn off for wired-only routers (e.g. hEX, CCR) -- the hotspot SSID will instead be provided by an external access point.') }}</flux:description>
                </flux:field>

                <div class="grid gap-5 md:grid-cols-2">
                    <flux:field>
                        <flux:label>{{ __('WAN port') }}</flux:label>
                        <flux:input wire:model.blur="wan_port" placeholder="{{ __('ether1') }}" />
                        <flux:description>{{ __('The port connected to the internet (ISP/Starlink router).') }}</flux:description>
                        <flux:error name="wan_port" />
                    </flux:field>

                    <flux:field>
                        <flux:label>{{ __('Total Ethernet ports') }}</flux:label>
                        <flux:input type="number" min="2" wire:model.blur="ethernet_port_count" />
                        <flux:description>{{ __('Every port except WAN is bridged into the hotspot -- e.g. a 5-port router with WAN on ether1 bridges ether2-ether5.') }}</flux:description>
                        <flux:error name="ethernet_port_count" />
                    </flux:field>
                </div>

                @if ($has_wireless)
                    @if ($ros_version === '7')
                        <flux:field>
                            <flux:label>{{ __('Wireless driver') }}</flux:label>
                            <flux:select wire:model.live="wireless_driver">
                                <flux:select.option value="wifiwave2">{{ __('Newer wifi package (ARM boards: hAP ac³, Audience, RB4011, Chateau, etc.)') }}</flux:select.option>
                                <flux:select.option value="legacy">{{ __('Legacy wireless package (older/MIPS boards: RB951Ui, hAP lite, SXT, etc.)') }}</flux:select.option>
                            </flux:select>
                            {{--
                                2026-10-18, confirmed live on an RB951Ui: the newer
                                wifi/wifiwave2 package only runs on specific ARM chips --
                                older MIPS-based boards stay on the legacy driver forever,
                                regardless of RouterOS version. Check /interface wireless
                                print vs /interface wifi print on the router if unsure --
                                whichever one actually lists an interface is the real
                                driver for this hardware.
                            --}}
                            <flux:description>{{ __('Depends on the wireless chipset, not the RouterOS version -- check') }} <code>{{ __('/interface wireless print') }}</code> {{ __('vs') }} <code>{{ __('/interface wifi print') }}</code> {{ __('on the router if unsure.') }}</flux:description>
                            <flux:error name="wireless_driver" />
                        </flux:field>
                    @endif

                    <?php $isLegacyWireless = $ros_version === '6' || $wireless_driver === 'legacy'; ?>
                    <flux:field>
                        <flux:label>{{ __('Wireless interface') }}</flux:label>
                        <flux:input wire:model.blur="wireless_interface" placeholder="{{ $isLegacyWireless ? 'wlan1' : 'wifi1' }}" />
                        <flux:description>{{ __('The built-in radio\'s interface name (check') }} <code>/interface {{ $isLegacyWireless ? 'wireless' : 'wifi' }} print</code> {{ __('on the router).') }}</flux:description>
                        <flux:error name="wireless_interface" />
                    </flux:field>
                @endif

                <div class="flex justify-end">
                    <flux:button type="button" variant="primary" wire:click="nextStep">{{ __('Next: Management network') }}</flux:button>
                </div>
            </div>
        @endif

        @if ($step === 2)
            <div class="space-y-5 rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 shadow-sm">
                <flux:field>
                    <flux:checkbox wire:model.live="enable_mgmt_network" label="{{ __('Add an isolated management network') }}" />
                    <flux:description>{{ __('A separate network for administering the router, kept off-limits to hotspot customers.') }}</flux:description>
                </flux:field>

                @if ($enable_mgmt_network)
                    <flux:field>
                        <flux:label>{{ __('Management network') }}</flux:label>
                        <flux:input wire:model.blur="mgmt_network" placeholder="10.10.20.1/24" />
                        <flux:description>{{ __('Gateway address and subnet size, e.g.') }} <code>10.10.20.1/24</code>.</flux:description>
                        <flux:error name="mgmt_network" />
                    </flux:field>

                    @if ($has_wireless)
                        <flux:field>
                            <flux:label>{{ __('Management Wi-Fi password') }}</flux:label>
                            <flux:input wire:model.blur="mgmt_password" type="password" viewable placeholder="{{ __('At least 8 characters') }}" />
                            <flux:description>{{ __('A second, WPA2/WPA3-protected SSID (named ":ssid") is created for this network, separate from the open hotspot SSID.', ['ssid' => $hotspot_name.' Mgmt']) }}</flux:description>
                            <flux:error name="mgmt_password" />
                        </flux:field>
                    @else
                        <div class="rounded-md border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-3 text-sm text-zinc-600 dark:text-zinc-400">
                            {{ __('This router has no built-in wireless, so the management network needs its own wired port -- wire a dedicated cable to it rather than sharing a hotspot LAN port.') }}
                        </div>
                    @endif
                @endif

                <div class="flex justify-between">
                    <flux:button type="button" variant="outline" wire:click="previousStep">{{ __('Back') }}</flux:button>
                    <flux:button type="button" variant="primary" wire:click="nextStep">{{ __('Next: Hotspot & profiles') }}</flux:button>
                </div>
            </div>
        @endif

        @if ($step === 3)
            <div class="space-y-5 rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 shadow-sm">
                <flux:field>
                    <flux:label>{{ __('Hotspot network') }}</flux:label>
                    <flux:input wire:model.blur="hotspot_network" placeholder="10.10.10.1/24" />
                    <flux:description>{{ __('Gateway address and subnet size for customer devices, e.g.') }} <code>10.10.10.1/24</code>.</flux:description>
                    <flux:error name="hotspot_network" />
                </flux:field>

                @if ($ros_version === '6')
                    <div class="rounded-lg border border-sky-200 bg-sky-50 p-4 text-sm text-sky-900 dark:border-sky-900/60 dark:bg-sky-950/30 dark:text-sky-100">
                        <div class="font-semibold">{{ __('Users are added in User Manager') }}</div>
                        <p class="mt-1">{{ __('On RouterOS 6 the script creates these profiles and their limitations in User Manager. Add users afterwards at') }} <code>{{ __('http://<router-ip>/userman') }}</code> {{ __('and give each one a profile, or their logins are rejected.') }}</p>
                    </div>
                @endif
                <div>
                    <div class="mb-2 flex items-center justify-between">
                        <flux:label>{{ __('Profiles & limits') }}</flux:label>
                        <flux:button type="button" size="sm" variant="outline" icon="plus" wire:click="addProfile">{{ __('Add profile') }}</flux:button>
                    </div>
                    <flux:error name="profiles" />

                    <div class="space-y-4">
                        @foreach ($profiles as $index => $profile)
                            <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 p-4" wire:key="profile-{{ $index }}">
                                <div class="grid gap-3 md:grid-cols-8">
                                    <flux:field class="md:col-span-2">
                                        <flux:label size="sm">{{ __('Name') }}</flux:label>
                                        <flux:input wire:model.blur="profiles.{{ $index }}.name" placeholder="{{ __('1 Hour') }}" />
                                        <flux:error name="profiles.{{ $index }}.name" />
                                    </flux:field>
                                    <flux:field>
                                        <flux:label size="sm">{{ __('Download (Mbps)') }}</flux:label>
                                        <flux:input type="number" min="1" wire:model.blur="profiles.{{ $index }}.download_mbps" />
                                        <flux:error name="profiles.{{ $index }}.download_mbps" />
                                    </flux:field>
                                    <flux:field>
                                        <flux:label size="sm">{{ __('Upload (Mbps)') }}</flux:label>
                                        <flux:input type="number" min="1" wire:model.blur="profiles.{{ $index }}.upload_mbps" />
                                        <flux:error name="profiles.{{ $index }}.upload_mbps" />
                                    </flux:field>
                                    <flux:field>
                                        <flux:label size="sm">{{ __('Valid for') }}</flux:label>
                                        <flux:select wire:model.blur="profiles.{{ $index }}.session_minutes">
                                            @foreach (\App\Services\StandaloneHotspotScriptGenerator::VALIDITY_PRESETS as $label => $minutes)
                                                <flux:select.option value="{{ $minutes }}">{{ __($label) }}</flux:select.option>
                                            @endforeach
                                        </flux:select>
                                        <flux:description>{{ __('How long the account lasts after first login.') }}</flux:description>
                                        <flux:error name="profiles.{{ $index }}.session_minutes" />
                                    </flux:field>
                                    <flux:field>
                                        <flux:label size="sm">{{ __('Usage time') }}</flux:label>
                                        <flux:select wire:model.blur="profiles.{{ $index }}.uptime_minutes">
                                            @foreach (\App\Services\StandaloneHotspotScriptGenerator::UPTIME_PRESETS as $label => $minutes)
                                                <flux:select.option value="{{ $minutes }}">{{ __($label) }}</flux:select.option>
                                            @endforeach
                                        </flux:select>
                                        <flux:description>{{ __('Total time online within that period.') }}</flux:description>
                                        <flux:error name="profiles.{{ $index }}.uptime_minutes" />
                                    </flux:field>
                                    <flux:field>
                                        <flux:label size="sm">{{ __('Shared devices') }}</flux:label>
                                        <flux:input type="number" min="1" wire:model.blur="profiles.{{ $index }}.shared_users" />
                                        <flux:error name="profiles.{{ $index }}.shared_users" />
                                    </flux:field>
                                    <flux:field>
                                        <flux:label size="sm">{{ __('Data cap') }}</flux:label>
                                        <flux:select wire:model.blur="profiles.{{ $index }}.data_limit_bytes">
                                            @foreach (\App\Services\StandaloneHotspotScriptGenerator::DATA_LIMIT_PRESETS as $label => $bytes)
                                                <flux:select.option value="{{ $bytes }}">{{ __($label) }}</flux:select.option>
                                            @endforeach
                                        </flux:select>
                                        <flux:error name="profiles.{{ $index }}.data_limit_bytes" />
                                    </flux:field>
                                </div>
                                @if ($ros_version === '7')
                                <div class="mt-3 grid gap-3 md:grid-cols-4">
                                    <flux:field>
                                        <flux:label size="sm">{{ __('Vouchers to generate') }}</flux:label>
                                        <flux:input type="number" min="0" wire:model.blur="profiles.{{ $index }}.voucher_count" />
                                        <flux:error name="profiles.{{ $index }}.voucher_count" />
                                    </flux:field>
                                    <flux:field>
                                        <flux:label size="sm">{{ __('Code prefix (optional)') }}</flux:label>
                                        <flux:input wire:model.blur="profiles.{{ $index }}.voucher_prefix" placeholder="{{ __('e.g. DLY-') }}" maxlength="8" />
                                        <flux:error name="profiles.{{ $index }}.voucher_prefix" />
                                    </flux:field>
                                    <flux:field>
                                        <flux:label size="sm">{{ __('Code length') }}</flux:label>
                                        <flux:input type="number" min="4" max="16" wire:model.blur="profiles.{{ $index }}.voucher_code_length" />
                                        <flux:error name="profiles.{{ $index }}.voucher_code_length" />
                                    </flux:field>
                                    <flux:field>
                                        <flux:label size="sm">{{ __('Characters') }}</flux:label>
                                        <flux:select wire:model.blur="profiles.{{ $index }}.voucher_character_set">
                                            <flux:select.option value="alnum_safe">{{ __('Letters & numbers (recommended)') }}</flux:select.option>
                                            <flux:select.option value="numeric">{{ __('Numbers only') }}</flux:select.option>
                                            <flux:select.option value="alpha_safe">{{ __('Letters only') }}</flux:select.option>
                                            <flux:select.option value="alnum_full">{{ __('Letters & numbers (all, case-sensitive)') }}</flux:select.option>
                                        </flux:select>
                                        <flux:error name="profiles.{{ $index }}.voucher_character_set" />
                                    </flux:field>
                                </div>
                                @endif
                                <div class="mt-3 flex items-end justify-between gap-3">
                                    @if ($ros_version === '7')
                                    <flux:field>
                                        <flux:checkbox wire:model.blur="profiles.{{ $index }}.voucher_username_password_same" label="{{ __('Username and password are the same') }}" />
                                        <flux:description>{{ __('Turn off to generate a different, independent password for each voucher.') }}</flux:description>
                                    </flux:field>
                                    @else
                                    <span></span>
                                    @endif
                                    @if (count($profiles) > 1)
                                        <flux:button type="button" size="sm" variant="danger" icon="trash" wire:click="removeProfile({{ $index }})">{{ __('Remove') }}</flux:button>
                                    @endif
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>

                <div class="flex justify-between">
                    <flux:button type="button" variant="outline" wire:click="previousStep">{{ __('Back') }}</flux:button>
                    <flux:button type="button" variant="primary" wire:click="nextStep">{{ __('Next: Voucher template') }}</flux:button>
                </div>
            </div>
        @endif

        @if ($step === 4)
            <div class="space-y-5 rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 shadow-sm">
                <flux:label>{{ __('Voucher print template') }}</flux:label>
                <flux:error name="voucher_template" />

                <div class="grid gap-3 md:grid-cols-3">
                    <button
                        type="button"
                        wire:click="$set('voucher_template', 'grid')"
                        class="rounded-lg border p-4 text-left {{ $voucher_template === 'grid' ? 'border-zinc-950 dark:border-zinc-100 bg-zinc-50 dark:bg-zinc-800 ring-2 ring-zinc-950/10 dark:ring-zinc-100/10' : 'border-zinc-200 dark:border-zinc-700 hover:border-zinc-400 dark:hover:border-zinc-500' }}"
                    >
                        <p class="text-sm font-semibold text-zinc-950 dark:text-zinc-100">{{ __('Card grid') }}</p>
                        <p class="mt-1 text-xs leading-5 text-zinc-500 dark:text-zinc-400">{{ __('Dashed-border cards, 3 per row -- good for cutting apart with scissors.') }}</p>
                    </button>
                    <button
                        type="button"
                        wire:click="$set('voucher_template', 'compact')"
                        class="rounded-lg border p-4 text-left {{ $voucher_template === 'compact' ? 'border-zinc-950 dark:border-zinc-100 bg-zinc-50 dark:bg-zinc-800 ring-2 ring-zinc-950/10 dark:ring-zinc-100/10' : 'border-zinc-200 dark:border-zinc-700 hover:border-zinc-400 dark:hover:border-zinc-500' }}"
                    >
                        <p class="text-sm font-semibold text-zinc-950 dark:text-zinc-100">{{ __('Compact grid') }}</p>
                        <p class="mt-1 text-xs leading-5 text-zinc-500 dark:text-zinc-400">{{ __('Minimal text, 6 per row -- fits far more vouchers per sheet to cut printing cost.') }}</p>
                    </button>
                    <button
                        type="button"
                        wire:click="$set('voucher_template', 'receipt')"
                        class="rounded-lg border p-4 text-left {{ $voucher_template === 'receipt' ? 'border-zinc-950 dark:border-zinc-100 bg-zinc-50 dark:bg-zinc-800 ring-2 ring-zinc-950/10 dark:ring-zinc-100/10' : 'border-zinc-200 dark:border-zinc-700 hover:border-zinc-400 dark:hover:border-zinc-500' }}"
                    >
                        <p class="text-sm font-semibold text-zinc-950 dark:text-zinc-100">{{ __('Receipt / narrow strip') }}</p>
                        <p class="mt-1 text-xs leading-5 text-zinc-500 dark:text-zinc-400">{{ __('One code per strip, large text -- good for 58-80mm thermal receipt printers.') }}</p>
                    </button>
                </div>

                <div class="flex justify-between">
                    <flux:button type="button" variant="outline" wire:click="previousStep">{{ __('Back') }}</flux:button>
                    <flux:button type="button" variant="primary" wire:click="generate" wire:loading.attr="disabled" wire:target="generate">
                        <span wire:loading.remove wire:target="generate">{{ __('Generate script & vouchers') }}</span>
                        <span wire:loading wire:target="generate">{{ __('Generating...') }}</span>
                    </flux:button>
                </div>
            </div>
        @endif

        @if ($step === 5 && $generatedScript)
            <div class="space-y-5">
                <div class="flex items-center justify-between">
                    <flux:heading size="lg">{{ __('Script & vouchers ready') }}</flux:heading>
                    <div class="flex gap-2">
                        <flux:button type="button" variant="outline" wire:click="previousStep">{{ __('Back to change settings') }}</flux:button>
                        <flux:button type="button" variant="ghost" wire:click="startOver">{{ __('Start over') }}</flux:button>
                    </div>
                </div>

                <div>
                    <div class="mb-2 flex items-center justify-between">
                        <flux:label>{{ __('RouterOS script') }}</flux:label>
                        <div x-data="{}">
                            <flux:button
                                type="button"
                                size="sm"
                                variant="outline"
                                x-on:click="const blob = new Blob([@js($generatedScript)], {type: 'text/plain'}); const url = URL.createObjectURL(blob); const a = document.createElement('a'); a.href = url; a.download = @js(\App\Services\StandaloneHotspotScriptGenerator::BOOTSTRAP_FILE); a.click(); URL.revokeObjectURL(url);"
                            >{{ __('Download .rsc') }}</flux:button>
                        </div>
                    </div>
                    <div class="overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 shadow-sm">
                        <x-script-block>{{ $generatedScript }}</x-script-block>
                    </div>
                    <p class="mt-2 text-xs text-zinc-500 dark:text-zinc-400">{{ __('Paste this into a RouterOS terminal (Winbox > New Terminal, or SSH) on a fresh or lightly-configured router. Review port names against your hardware first.') }}</p>
                </div>

                <x-router-bootstrap :file="\App\Services\StandaloneHotspotScriptGenerator::BOOTSTRAP_FILE" />

                @if ($generatedUserManagerTemplate)
                    <div x-data="{ copied: false }">
                        <div class="mb-2 flex items-center justify-between">
                            <flux:label>{{ __('User Manager voucher template') }}</flux:label>
                            <flux:button
                                type="button"
                                size="sm"
                                variant="outline"
                                icon="clipboard"
                                x-on:click="navigator.clipboard.writeText(@js($generatedUserManagerTemplate)); copied = true; setTimeout(() => copied = false, 2000)"
                            ><span x-text="copied ? @js(__('Copied')) : @js(__('Copy template'))"></span></flux:button>
                        </div>
                        <div class="rounded-lg border border-zinc-200 bg-white p-3 dark:border-zinc-700">
                            {!! str_replace(['%u_actualProfileName%', '%u_username%', '%u_password%'], ['1 Hour', 'AB12CD34', 'AB12CD34'], $generatedUserManagerTemplate) !!}
                        </div>
                        <div class="mt-2 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 shadow-sm">
                            <x-script-block>{{ $generatedUserManagerTemplate }}</x-script-block>
                        </div>
                        <p class="mt-2 text-xs text-zinc-500 dark:text-zinc-400">{{ __('After running the script, open') }} <code>{{ __('http://<router-ip>/userman') }}</code>{{ __(', go to Settings > Templates, and paste this as the voucher template. The preview above uses sample values; User Manager fills in each voucher\'s profile, username and password.') }}</p>
                    </div>
                @endif

                @if ($generatedVouchers !== [])
                    <div>
                        <div class="mb-2 flex items-center justify-between">
                            <flux:label>{{ trans_choice(':count voucher code|:count voucher codes', count($generatedVouchers)) }}</flux:label>
                            <flux:button type="button" size="sm" variant="primary" icon="printer" x-data @click="window.print()">{{ __('Print vouchers') }}</flux:button>
                        </div>
                        <p class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('Each voucher above is also created as a local hotspot user on the router with the username and password shown on the printable sheet.') }}</p>
                    </div>
                @endif
            </div>
        @endif
    </div>

    @if ($step === 5 && $generatedVouchers !== [])
        <div class="print-only">
            @if ($voucher_template === 'compact')
                <div style="display: grid; grid-template-columns: repeat(6, minmax(0, 1fr)); gap: 3mm; font-family: Arial, sans-serif; color: #111827;">
                    @foreach ($generatedVouchers as $voucher)
                        <div style="min-height: 22mm; border: 1px dashed #71717a; border-radius: 4px; padding: 2mm; break-inside: avoid; text-align: center;">
                            <div style="font-size: 8px; color: #52525b;">{{ $voucher['profile'] }}</div>
                            @if ($voucher['username'] === $voucher['password'])
                                <div style="margin: 3px 0; padding: 3px; border-radius: 3px; background: #111827; color: #fff; font-size: 11px; font-weight: 700; letter-spacing: .3px; overflow-wrap: anywhere;">{{ $voucher['username'] }}</div>
                            @else
                                <div style="margin-top: 3px; padding: 2px; border-radius: 3px; background: #111827; color: #fff; font-size: 9px; font-weight: 700; overflow-wrap: anywhere;">U: {{ $voucher['username'] }}</div>
                                <div style="margin-top: 2px; padding: 2px; border-radius: 3px; background: #52525b; color: #fff; font-size: 9px; font-weight: 700; overflow-wrap: anywhere;">P: {{ $voucher['password'] }}</div>
                            @endif
                        </div>
                    @endforeach
                </div>
            @elseif ($voucher_template === 'receipt')
                <div style="font-family: Arial, sans-serif; color: #111827;">
                    @foreach ($generatedVouchers as $voucher)
                        <div style="width: 72mm; padding: 4mm; border-bottom: 1px dashed #71717a; page-break-inside: avoid;">
                            <div style="font-size: 12px; font-weight: 700; text-transform: uppercase;">{{ $hotspot_name }}</div>
                            <div style="margin-top: 2px; font-size: 10px; color: #52525b;">{{ $voucher['profile'] }}</div>
                            @if ($voucher['username'] === $voucher['password'])
                                <div style="margin: 6px 0; padding: 6px; text-align: center; font-size: 20px; font-weight: 700; letter-spacing: 1px; border: 1px solid #111827; border-radius: 4px;">{{ $voucher['username'] }}</div>
                                <div style="font-size: 9px; color: #71717a;">{{ __('Connect to the ":ssid" Wi-Fi, open the portal, and enter this code as both username and password.', ['ssid' => $hotspot_name]) }}</div>
                            @else
                                <div style="margin: 6px 0; font-size: 13px;">
                                    <div style="padding: 5px; text-align: center; font-weight: 700; letter-spacing: .5px; border: 1px solid #111827; border-radius: 4px 4px 0 0;">{{ __('User') }}: {{ $voucher['username'] }}</div>
                                    <div style="padding: 5px; text-align: center; font-weight: 700; letter-spacing: .5px; border: 1px solid #111827; border-top: none; border-radius: 0 0 4px 4px;">{{ __('Pass') }}: {{ $voucher['password'] }}</div>
                                </div>
                                <div style="font-size: 9px; color: #71717a;">{{ __('Connect to the ":ssid" Wi-Fi, open the portal, and enter this username and password.', ['ssid' => $hotspot_name]) }}</div>
                            @endif
                        </div>
                    @endforeach
                </div>
            @else
                <div style="display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 6mm; font-family: Arial, sans-serif; color: #111827;">
                    @foreach ($generatedVouchers as $voucher)
                        <div style="min-height: 40mm; border: 1px dashed #71717a; border-radius: 6px; padding: 4mm; break-inside: avoid; display: flex; flex-direction: column; justify-content: space-between;">
                            <div>
                                <div style="font-size: 12px; font-weight: 700; text-transform: uppercase;">{{ $hotspot_name }}</div>
                                <div style="margin-top: 2px; font-size: 10px; color: #52525b;">{{ $voucher['profile'] }}</div>
                                @if ($voucher['username'] === $voucher['password'])
                                    <div style="margin: 8px 0; padding: 7px; border-radius: 4px; background: #111827; color: #fff; text-align: center; font-size: 17px; font-weight: 700; letter-spacing: .5px;">{{ $voucher['username'] }}</div>
                                @else
                                    <div style="margin-top: 8px; padding: 6px; border-radius: 4px 4px 0 0; background: #111827; color: #fff; text-align: center; font-size: 13px; font-weight: 700; letter-spacing: .3px;">{{ __('User') }}: {{ $voucher['username'] }}</div>
                                    <div style="padding: 6px; border-radius: 0 0 4px 4px; background: #52525b; color: #fff; text-align: center; font-size: 13px; font-weight: 700; letter-spacing: .3px;">{{ __('Pass') }}: {{ $voucher['password'] }}</div>
                                @endif
                            </div>
                            <div style="margin-top: 6px; font-size: 9px; color: #71717a;">{{ $voucher['username'] === $voucher['password'] ? __('Connect to Wi-Fi, open the portal, and enter this code as both username and password.') : __('Connect to Wi-Fi, open the portal, and enter this username and password.') }}</div>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
    @endif
</div>
