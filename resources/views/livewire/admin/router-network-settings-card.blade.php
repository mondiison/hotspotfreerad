<div class="mb-4">
    <flux:button type="button" wire:click="openEditModal" variant="outline" size="sm" icon="pencil-square">
        Edit {{ $this->label() }} settings
    </flux:button>

    <flux:modal wire:model.self="showEditModal" class="md:w-xl" :dismissible="true">
        <form wire:submit="save" class="space-y-5">
            <div>
                <flux:heading size="lg">{{ $this->label() }} settings</flux:heading>
                <flux:text class="mt-2">
                    {{ __('Saves to this router\'s settings. These fields are read by the Fresh Infrastructure Script (not this tab\'s own script) — see that tab for the updated script, and push it via API or paste it when ready. Nothing here is pushed live automatically.') }}
                </flux:text>
            </div>

            @if ($this->supportsSsid() && ! $builtinWifiEnabled)
                <div class="rounded-md border border-amber-200 bg-amber-50 dark:border-amber-900 dark:bg-amber-950 px-4 py-3 text-sm text-amber-800 dark:text-amber-300">
                    {{ __('This router doesn\'t use its own built-in Wi-Fi radio, so this setting doesn\'t affect the generated script — the SSID is actually configured directly on the external access point instead (see the AP / SSID Guide tab). Still worth setting it to match the external AP\'s real SSID below, since this is also what the router\'s self-service connect flyer shows customers to connect to. VLAN, addressing, and ports below apply either way.') }}
                </div>
            @endif

            <div class="grid gap-4 sm:grid-cols-2">
                @if ($this->supportsSsid())
                    <flux:field>
                        <flux:label>{{ __('SSID') }}</flux:label>
                        <flux:input wire:model="ssid" maxlength="32" />
                        <flux:error name="ssid" />
                    </flux:field>
                @endif

                @if ($this->supportsWifiPassword())
                    <flux:field>
                        <flux:label>{{ __('Wi-Fi password') }}</flux:label>
                        <flux:input type="password" wire:model="wifiPassword" placeholder="{{ __('Leave blank to keep the saved password') }}" />
                        <flux:error name="wifiPassword" />
                    </flux:field>
                @endif

                @if ($this->supportsBandwidthLimit())
                    <flux:field>
                        <flux:label>{{ __('Per-device download limit') }}</flux:label>
                        <flux:input wire:model="downloadLimit" placeholder="10M" />
                        <flux:description>{{ __('Each connected device gets up to this much, independently.') }}</flux:description>
                        <flux:error name="downloadLimit" />
                    </flux:field>

                    <flux:field>
                        <flux:label>{{ __('Per-device upload limit') }}</flux:label>
                        <flux:input wire:model="uploadLimit" placeholder="10M" />
                        <flux:description>{{ __('Each connected device gets up to this much, independently.') }}</flux:description>
                        <flux:error name="uploadLimit" />
                    </flux:field>
                @endif

                <flux:field>
                    <flux:label>{{ __('VLAN') }}</flux:label>
                    <flux:input type="number" wire:model="vlan" min="1" max="4094" />
                    <flux:error name="vlan" />
                </flux:field>

                @if ($this->supportsExtraPorts())
                    <flux:field>
                        <flux:label>{{ __('Extra untagged ports') }}</flux:label>
                        <flux:input wire:model="extraPorts" placeholder="{{ $portsAdvancedMode ? 'e.g. ether5,ether6' : 'e.g. 5,6' }}" :disabled="! $extraPortsEditable" />
                        @if ($extraPortsEditable)
                            <flux:description>{{ $portsAdvancedMode ? 'Advanced mode: raw interface names.' : 'Port numbers, comma-separated.' }}</flux:description>
                        @else
                            <flux:description>{{ $this->label() }} is currently disabled on this router (wizard's Features step) &mdash; extra ports can only be set while it's enabled.</flux:description>
                        @endif
                        <flux:error name="extraPorts" />
                    </flux:field>
                @endif

                <flux:field>
                    <flux:label>{{ __('Gateway') }}</flux:label>
                    <flux:input wire:model="gateway" placeholder="e.g. 10.5.50.1/23" />
                    <flux:error name="gateway" />
                </flux:field>

                @if ($this->supportsAddressPool())
                    <flux:field>
                        <flux:label>{{ __('Network (CIDR)') }}</flux:label>
                        <flux:input wire:model="networkCidr" placeholder="e.g. 10.5.50.0/23" />
                        <flux:error name="networkCidr" />
                    </flux:field>

                    <flux:field class="sm:col-span-2">
                        <flux:label>{{ __('DHCP pool') }}</flux:label>
                        <flux:input wire:model="pool" placeholder="e.g. 10.5.50.10-10.5.51.250" />
                        <flux:error name="pool" />
                    </flux:field>
                @endif
            </div>

            <div class="flex justify-end gap-3">
                <flux:button type="button" variant="ghost" wire:click="$set('showEditModal', false)">{{ __('Cancel') }}</flux:button>
                <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="save">
                    <span wire:loading.remove wire:target="save">{{ __('Save settings') }}</span>
                    <span wire:loading wire:target="save">{{ __('Saving...') }}</span>
                </flux:button>
            </div>
        </form>
    </flux:modal>
</div>
