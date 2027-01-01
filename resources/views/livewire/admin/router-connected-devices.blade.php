<div>
    <div class="flex flex-col gap-3 md:flex-row md:items-end md:justify-between">
        <div class="flex flex-wrap items-end gap-3">
            <div>
                <label class="text-sm text-zinc-500 dark:text-zinc-400">{{ __('Network') }}</label>
                <flux:select wire:model.live="network" size="sm" class="w-40">
                    <flux:select.option value="mgmt">{{ __('Management') }}</flux:select.option>
                    <flux:select.option value="staff">{{ __('Staff') }}</flux:select.option>
                    <flux:select.option value="pos">{{ __('POS') }}</flux:select.option>
                    <flux:select.option value="hotspot">{{ __('Hotspot') }}</flux:select.option>
                </flux:select>
            </div>
        </div>
        <flux:button type="button" wire:click="refresh" variant="primary" size="sm" icon="arrow-path" wire:loading.attr="disabled" wire:target="refresh">
            <span wire:loading.remove wire:target="refresh">{{ __('Refresh') }}</span>
            <span wire:loading wire:target="refresh">{{ __('Refreshing...') }}</span>
        </flux:button>
    </div>

    <p class="mt-3 text-xs text-zinc-500 dark:text-zinc-400">{{ __('Live DHCP leases for this network -- works regardless of which access point (built-in Wi-Fi or an external AP) the client associated to, since the router hands out the lease either way.') }}</p>

    @if ($statusMessage)
        <div class="mt-4 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
            {{ $statusMessage }}
        </div>
    @endif

    @if ($error)
        <div class="mt-4 rounded-md border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
            {{ __('Could not read DHCP leases: :error', ['error' => $error]) }}
        </div>
    @elseif ($hasLoaded && empty($leases))
        <p class="mt-4 py-6 text-center text-sm text-zinc-500 dark:text-zinc-400">{{ __('No active leases on this network.') }}</p>
    @elseif (! empty($leases))
        <div class="mt-4 overflow-x-auto rounded-lg border border-zinc-200 dark:border-zinc-700">
            <table class="min-w-[640px] w-full text-left text-sm">
                <thead class="border-b border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 text-zinc-500 dark:text-zinc-400">
                    <tr>
                        <th class="px-4 py-2 font-medium">{{ __('MAC Address') }}</th>
                        <th class="px-4 py-2 font-medium">{{ __('IP Address') }}</th>
                        <th class="px-4 py-2 font-medium">{{ __('Hostname') }}</th>
                        <th class="px-4 py-2 font-medium">{{ __('Status') }}</th>
                        <th class="px-4 py-2 font-medium">{{ __('Last seen') }}</th>
                        @if (in_array($network, ['mgmt', 'staff', 'pos'], true))
                            <th class="px-4 py-2 font-medium"></th>
                        @endif
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                    @foreach ($leases as $lease)
                        <tr>
                            <td class="px-4 py-2 font-mono text-xs">{{ $lease['mac_address'] }}</td>
                            <td class="px-4 py-2 font-mono text-xs">{{ $lease['ip_address'] ?? '—' }}</td>
                            <td class="px-4 py-2">{{ $lease['hostname'] ?? '—' }}</td>
                            <td class="px-4 py-2">{{ $lease['status'] ?? '—' }}</td>
                            <td class="px-4 py-2 font-mono text-xs">{{ $lease['last_seen'] ?? '—' }}</td>
                            @if (in_array($network, ['mgmt', 'staff', 'pos'], true))
                                <td class="px-4 py-2 text-right">
                                    @if (! in_array(strtoupper($lease['mac_address']), $unregisteredMacs, true))
                                        <flux:badge size="sm" color="green">{{ __('Registered') }}</flux:badge>
                                    @elseif ($network === 'pos')
                                        <flux:button
                                            type="button"
                                            wire:click="openPosRegister(@js($lease['mac_address']), @js($lease['hostname'] ?? ''))"
                                            variant="outline"
                                            size="sm"
                                        >
                                            {{ __('Register as POS device') }}
                                        </flux:button>
                                    @else
                                        <flux:button
                                            type="button"
                                            wire:click="registerAsTrusted(@js($lease['mac_address']), @js($lease['hostname'] ?? ''))"
                                            variant="outline"
                                            size="sm"
                                        >
                                            {{ __('Register as trusted') }}
                                        </flux:button>
                                    @endif
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
    <flux:modal wire:model="showPosModal" class="md:w-[28rem]">
        <form wire:submit="registerAsPos" class="space-y-5">
            <div>
                <flux:heading size="lg">{{ __('Register POS device') }}</flux:heading>
                <flux:text class="mt-1">{{ __('MAC') }} <span class="font-mono">{{ $posMac }}</span></flux:text>
            </div>
            <flux:input wire:model="posName" label="{{ __('Device name') }}" placeholder="{{ __('Till 1') }}" />
            @if ($posPackages->isEmpty())
                <flux:text class="text-red-600">{{ __('This shop has no active hotspot plan to put the POS device on. Create one under Plans first.') }}</flux:text>
            @else
                <flux:select wire:model="posPackageId" label="{{ __('Plan') }}">
                    @foreach ($posPackages as $package)
                        <flux:select.option value="{{ $package->id }}">{{ $package->name }} ({{ $package->currency }} {{ number_format((float) $package->price) }})</flux:select.option>
                    @endforeach
                </flux:select>
            @endif
            <flux:error name="mac_address" />
            <flux:error name="package_id" />
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">{{ __('Cancel') }}</flux:button></flux:modal.close>
                <flux:button type="submit" variant="primary" :disabled="$posPackages->isEmpty()">{{ __('Register') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
