<div>
    <div>
        <dt class="text-zinc-500 dark:text-zinc-400">{{ __('WireGuard public key') }}</dt>
        @if ($router->wireguard_public_key)
            <dd class="break-all font-mono text-xs">{{ $router->wireguard_public_key }}</dd>
            <dd class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ __('Baked into the script below and registered as a Pi peer automatically by the scheduled WireGuard sync — no manual copying required.') }}</dd>
        @else
            <dd class="text-xs text-amber-600">{{ __('Not generated yet. This router predates app-managed WireGuard keys.') }}</dd>
        @endif
        <dd class="mt-2">
            <button type="button" wire:click="confirmRegenerateWireguardKey" class="text-xs font-medium text-blue-600 hover:underline">
                {{ $router->wireguard_public_key ? 'Regenerate WireGuard key' : 'Generate WireGuard key' }}
            </button>
        </dd>
    </div>

    <flux:modal wire:model.self="showRegenerateWireguardKeyModal" class="md:w-lg" :dismissible="false">
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">{{ $router->wireguard_public_key ? 'Regenerate' : 'Generate' }} WireGuard key</flux:heading>
                <flux:text class="mt-2">{{ __('This replaces the WireGuard key MMS Radius manages for this router. You will need to re-run the WireGuard section of the script on the physical router afterward.') }}</flux:text>
            </div>
            <div class="flex justify-end gap-3">
                <flux:button type="button" variant="ghost" wire:click="$set('showRegenerateWireguardKeyModal', false)">{{ __('Cancel') }}</flux:button>
                <flux:button type="button" variant="primary" wire:click="regenerateWireguardKey" wire:loading.attr="disabled" wire:target="regenerateWireguardKey">
                    <span wire:loading.remove wire:target="regenerateWireguardKey">{{ $router->wireguard_public_key ? 'Regenerate key' : 'Generate key' }}</span>
                    <span wire:loading wire:target="regenerateWireguardKey">{{ __('Generating...') }}</span>
                </flux:button>
            </div>
        </div>
    </flux:modal>

    <div>
        <dt class="text-zinc-500 dark:text-zinc-400">{{ __('RouterOS API (monitoring)') }}</dt>
        @if ($router->api_username)
            <dd class="font-mono text-xs">{{ $router->api_username }}@{{ $router->wireguard_internal_ip }}:{{ $router->api_port }}</dd>
            <dd class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ __('Read-only user baked into the script below. Powers live bandwidth, Wi-Fi scan, and topology.') }}</dd>
        @else
            <dd class="text-xs text-amber-600">{{ __('Not generated yet. Save this router again to generate API credentials.') }}</dd>
        @endif
        <dd class="mt-2 flex flex-wrap gap-3">
            <button
                type="button"
                wire:click="testConnection"
                wire:loading.attr="disabled"
                wire:target="testConnection"
                class="text-xs font-medium text-blue-600 hover:underline disabled:cursor-wait disabled:opacity-60"
            >
                <span wire:loading.remove wire:target="testConnection">{{ __('Test connection') }}</span>
                <span wire:loading wire:target="testConnection">{{ __('Testing...') }}</span>
            </button>
            <button type="button" wire:click="confirmRegenerateApiCredentials" class="text-xs font-medium text-blue-600 hover:underline">
                {{ $router->api_username ? 'Regenerate credentials' : 'Generate credentials' }}
            </button>
        </dd>
    </div>

    <flux:modal wire:model.self="showRegenerateApiCredentialsModal" class="md:w-lg" :dismissible="false">
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">{{ $router->api_username ? 'Regenerate' : 'Generate' }} RouterOS API credentials</flux:heading>
                <flux:text class="mt-2">{{ __('This replaces the RouterOS API credentials MMS Radius manages for this router. You will need to re-run the script on the physical router afterward.') }}</flux:text>
            </div>
            <div class="flex justify-end gap-3">
                <flux:button type="button" variant="ghost" wire:click="$set('showRegenerateApiCredentialsModal', false)">{{ __('Cancel') }}</flux:button>
                <flux:button type="button" variant="primary" wire:click="regenerateApiCredentials" wire:loading.attr="disabled" wire:target="regenerateApiCredentials">
                    <span wire:loading.remove wire:target="regenerateApiCredentials">{{ $router->api_username ? 'Regenerate credentials' : 'Generate credentials' }}</span>
                    <span wire:loading wire:target="regenerateApiCredentials">{{ __('Generating...') }}</span>
                </flux:button>
            </div>
        </div>
    </flux:modal>

    <div class="mt-4" x-data="{ copied: false }">
        <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Management Wi-Fi password (fallback access)') }}</dt>
        @if ($mgmtWifiEnabled && filled($mgmtWifiPassword))
            <dd class="mt-1 flex flex-wrap items-center gap-2">
                <span class="font-mono text-xs">{{ $mgmtWifiPassword }}</span>
                <button
                    type="button"
                    @click="copied = await window.copyText(@js($mgmtWifiPassword)); setTimeout(() => copied = false, 1800)"
                    class="text-xs font-medium text-blue-600 hover:underline"
                >
                    <span x-show="! copied">{{ __('Copy') }}</span>
                    <span x-show="copied" x-cloak>{{ __('Copied!') }}</span>
                </button>
            </dd>
            <dd class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">
                {{ __('Connects to the "MMS Mgmt" SSID when built-in Wi-Fi is enabled — an independent wireless fallback onto the management VLAN, in case the wired management port\'s own connectivity is ever in question on a given board.') }}
            </dd>
        @else
            <dd class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ __('Not generated yet — gives you a wireless fallback path to this router\'s management VLAN, independent of the wired management port.') }}</dd>
        @endif
        <dd class="mt-2">
            <button
                type="button"
                wire:click="regenerateMgmtWifiPassword"
                wire:loading.attr="disabled"
                wire:target="regenerateMgmtWifiPassword"
                class="text-xs font-medium text-blue-600 hover:underline disabled:cursor-wait disabled:opacity-60"
            >
                <span wire:loading.remove wire:target="regenerateMgmtWifiPassword">{{ $mgmtWifiEnabled ? 'Regenerate password' : 'Generate password' }}</span>
                <span wire:loading wire:target="regenerateMgmtWifiPassword">{{ __('Generating...') }}</span>
            </button>
        </dd>
    </div>

    @if (in_array($router->tunnel_mode, ['wireguard_zerotier', 'zerotier'], true))
        <div class="mt-4">
            <dt class="text-zinc-500 dark:text-zinc-400">{{ __('ZeroTier node ID') }}</dt>
            <dd class="mt-1 flex flex-wrap items-center gap-2">
                <input
                    type="text"
                    wire:model="zerotierNodeId"
                    placeholder="{{ __('e.g. a943bf5013') }}"
                    maxlength="16"
                    class="w-36 rounded-md border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-800 px-2 py-1 font-mono text-xs"
                />
                <button
                    type="button"
                    wire:click="saveZeroTierNodeId"
                    wire:loading.attr="disabled"
                    wire:target="saveZeroTierNodeId"
                    class="text-xs font-medium text-blue-600 hover:underline disabled:cursor-wait disabled:opacity-60"
                >
                    <span wire:loading.remove wire:target="saveZeroTierNodeId">{{ __('Save') }}</span>
                    <span wire:loading wire:target="saveZeroTierNodeId">{{ __('Saving...') }}</span>
                </button>
            </dd>
            @error('zerotier_node_id')
                <dd class="mt-1 text-xs text-red-600">{{ $message }}</dd>
            @enderror
            <dd class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">
                IP: {{ $router->zerotier_ip ?: 'no IP saved' }} &mdash;
                @if ($router->zerotier_authorized_at)
                    authorized {{ $router->zerotier_authorized_at->diffForHumans() }}.
                @else
                    {{ __('not authorized yet.') }}
                @endif
            </dd>
            @if ($router->zerotier_node_id)
                <dd class="mt-2">
                    <button
                        type="button"
                        wire:click="authorizeZeroTier"
                        wire:loading.attr="disabled"
                        wire:target="authorizeZeroTier"
                        class="text-xs font-medium text-blue-600 hover:underline disabled:cursor-wait disabled:opacity-60"
                    >
                        <span wire:loading.remove wire:target="authorizeZeroTier">{{ __('Authorize & connect now') }}</span>
                        <span wire:loading wire:target="authorizeZeroTier">{{ __('Authorizing...') }}</span>
                    </button>
                </dd>
            @else
                <dd class="mt-1 text-xs text-amber-600">{{ __('No node ID saved yet — enable ZeroTier on the physical router, copy the ID from "/zerotier print detail", paste it above, and click Save.') }}</dd>
            @endif
            <dd class="mt-3">
                <details class="group rounded-md border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800">
                    <summary class="cursor-pointer select-none px-3 py-2 text-xs font-medium text-zinc-600 dark:text-zinc-400 hover:text-zinc-900 dark:hover:text-zinc-100">
                        {{ __('Troubleshooting: "Authorize & connect now" fails / controller unreachable on the Pi') }}
                    </summary>
                    <div class="border-t border-zinc-200 dark:border-zinc-700 px-3 py-3 text-xs leading-5 text-zinc-600 dark:text-zinc-400">
                        <p>
                            {{ __('A past outage traced to a Debian/Raspberry Pi OS update resetting') }} <code>{{ __('authtoken.secret') }}</code>{{ __('\'s permissions back to root-only, which the app (running as') }} <code>{{ __('www-data') }}</code>{{ __(') can\'t read — this breaks every ZeroTier controller-API call this button makes, including this one, without taking the tunnel itself down (routers already joined keep working; only authorizing new ones fails). Run this once on the Pi to install a permanent fix that survives future updates — it reapplies the correct permissions after every ZeroTier service restart, and is written to always exit cleanly even if the file is briefly missing, so it can never itself take the tunnel daemon down the way the original fix (removed) once did:') }}
                        </p>
                        <x-script-block label="{{ __('Copy') }}">sudo tee /usr/local/sbin/hotspotfreerad-fix-zerotier-authtoken > /dev/null &lt;&lt;'EOF'
{{ __('#!/bin/sh') }}
{{ __('# Reapplies group/permissions on authtoken.secret so www-data can read it') }}
{{ __('# for the app\'s ZeroTier controller-API calls. Always exits 0 -- this is a') }}
{{ __('# convenience fix, never something that should be able to take the core') }}
{{ __('# tunnel daemon itself down.') }}
{{ __('FILE=/var/lib/zerotier-one/authtoken.secret') }}
if [ -f "$FILE" ]; then
    chgrp www-data "$FILE"
    chmod 640 "$FILE"
{{ __('fi') }}
{{ __('exit 0') }}
{{ __('EOF') }}
{{ __('sudo chmod 755 /usr/local/sbin/hotspotfreerad-fix-zerotier-authtoken') }}

{{ __('sudo mkdir -p /etc/systemd/system/zerotier-one.service.d') }}
sudo tee /etc/systemd/system/zerotier-one.service.d/override.conf > /dev/null &lt;&lt;'EOF'
[Service]
{{ __('ExecStartPost=+/bin/sh -c \'sleep 3; /usr/local/sbin/hotspotfreerad-fix-zerotier-authtoken\'') }}
{{ __('EOF') }}
{{ __('sudo systemctl daemon-reload') }}
{{ __('sudo systemctl restart zerotier-one') }}</x-script-block>
                        <p class="mt-3 text-amber-600 dark:text-amber-500">{{ __('Confirmed live 2026-10-15: the') }} <code>{{ __('sleep 3') }}</code> {{ __('matters — ZeroTier\'s own startup re-asserts ownership on this file moments after the service forks, racing (and beating) an undelayed fix. If a router you already ran this script on still fails, re-run it — an older copy may be missing the delay.') }}</p>
                        <p class="mt-3">{{ __('Quick one-off check instead (doesn\'t survive the next update that regenerates the file, use the script above for a lasting fix):') }}</p>
                        <x-script-block label="{{ __('Copy') }}">{{ __('sudo chgrp www-data /var/lib/zerotier-one/authtoken.secret') }}
{{ __('sudo chmod 640 /var/lib/zerotier-one/authtoken.secret') }}</x-script-block>
                        <p class="mt-3">{{ __('Confirm it worked:') }} <code>{{ __('sudo -u www-data cat /var/lib/zerotier-one/authtoken.secret') }}</code> {{ __('should print the token, not a permission error. Full write-up:') }} <code>{{ __('docs/zerotier-fallback-setup.md') }}</code>{{ __(', "If something goes wrong."') }}</p>
                    </div>
                </details>
            </dd>
        </div>
    @endif
</div>
