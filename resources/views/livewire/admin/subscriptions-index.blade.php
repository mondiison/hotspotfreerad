<div>
    @php
        $formatBytes = function (?int $bytes): string {
            $bytes = (int) $bytes;

            if ($bytes <= 0) {
                return '0 B';
            }

            $units = ['B', 'KB', 'MB', 'GB', 'TB'];
            $power = min((int) floor(log($bytes, 1024)), count($units) - 1);
            $value = $bytes / (1024 ** $power);

            return number_format($value, $power === 0 ? 0 : 1).' '.$units[$power];
        };
    @endphp

    <div class="mb-4 flex justify-end">
        <flux:button href="{{ route('admin.subscriptions.export', $exportQuery) }}" variant="outline" icon="arrow-down-tray">{{ __('Export CSV') }}</flux:button>
    </div>

    {{-- 2026-12-14: one shared, auto-fitting rule replaces this page's own
         hand-tuned breakpoints -- see payments-index.blade.php's comment. --}}
    <section class="grid gap-4 grid-cols-[repeat(auto-fit,minmax(170px,1fr))]">
        @foreach ([
            ['label' => __('Access records'), 'value' => number_format($summary['count']), 'hint' => __('Matching current filters'), 'status' => '', 'source' => '', 'throttled' => ''],
            ['label' => __('Active now'), 'value' => number_format($summary['active_count']), 'hint' => __('Expiry time is still in the future'), 'status' => 'active', 'source' => '', 'throttled' => ''],
            ['label' => __('Expiring soon'), 'value' => number_format($summary['expiring_soon_count']), 'hint' => __('Expires within 24 hours'), 'status' => 'expiring_soon', 'source' => '', 'throttled' => ''],
            ['label' => __('Expired'), 'value' => number_format($summary['expired_count']), 'hint' => __('No longer valid by time limit'), 'status' => 'expired', 'source' => '', 'throttled' => ''],
            ['label' => __('Paid access'), 'value' => number_format($summary['paid_count']), 'hint' => __('Created from confirmed payment'), 'status' => '', 'source' => 'paid', 'throttled' => ''],
            ['label' => __('Test access'), 'value' => number_format($summary['test_count']), 'hint' => __('Manual or trial provisioning'), 'status' => '', 'source' => 'test', 'throttled' => ''],
            ['label' => __('Throttled'), 'value' => number_format($summary['throttled_count']), 'hint' => __('FUP speed limit is active'), 'status' => '', 'source' => '', 'throttled' => '1'],
        ] as $stat)
            <button
                type="button"
                wire:click="filterBySummary('{{ $stat['status'] }}', '{{ $stat['source'] }}', '{{ $stat['throttled'] }}')"
                wire:loading.attr="disabled"
                wire:target="filterBySummary"
                class="rounded-lg border p-5 text-left shadow-sm transition hover:border-zinc-400 dark:hover:border-zinc-500 {{ $status === $stat['status'] && $source === $stat['source'] && $throttled === $stat['throttled'] ? 'border-zinc-950 bg-zinc-950 text-white dark:border-zinc-700 dark:bg-zinc-800' : 'border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 text-zinc-950 dark:text-zinc-100' }}"
            >
                <p class="text-sm font-medium {{ $status === $stat['status'] && $source === $stat['source'] && $throttled === $stat['throttled'] ? 'text-zinc-300 dark:text-zinc-600' : 'text-zinc-500 dark:text-zinc-400' }}">{{ $stat['label'] }}</p>
                <p class="mt-3 text-2xl font-semibold">{{ $stat['value'] }}</p>
                <p class="mt-2 text-xs leading-5 {{ $status === $stat['status'] && $source === $stat['source'] && $throttled === $stat['throttled'] ? 'text-zinc-300 dark:text-zinc-600' : 'text-zinc-500 dark:text-zinc-400' }}">{{ $stat['hint'] }}</p>
            </button>
        @endforeach
    </section>

    <section class="mt-6 flex flex-wrap gap-2">
        @foreach ($presets as $key => $label)
            <flux:button
                type="button"
                wire:click="setPreset('{{ $key }}')"
                wire:loading.attr="disabled"
                wire:target="setPreset('{{ $key }}')"
                variant="{{ $filters['preset'] === $key ? 'primary' : 'outline' }}"
                size="sm"
            >
                {{ $label }}
            </flux:button>
        @endforeach

        <flux:button
            type="button"
            wire:click="showAllDates"
            variant="{{ $filters['preset'] || $filters['from'] ? 'outline' : 'primary' }}"
            size="sm"
        >
            {{ __('All dates') }}
        </flux:button>
    </section>

    @php
        $subscriptionsActiveFilters = [];
        if (filled($search)) {
            $subscriptionsActiveFilters[] = ['label' => 'Search: "'.$search.'"', 'clear' => "\$set('search', '')"];
        }
        if (filled($status)) {
            $statusLabel = match ($status) {
                'active' => 'Active now',
                'expiring_soon' => 'Expiring soon',
                default => 'Expired',
            };
            $subscriptionsActiveFilters[] = ['label' => 'Status: '.$statusLabel, 'clear' => "\$set('status', '')"];
        }
        if (filled($source)) {
            $subscriptionsActiveFilters[] = ['label' => 'Source: '.($source === 'paid' ? 'Paid access' : 'Test access'), 'clear' => "\$set('source', '')"];
        }
        if (filled($throttled)) {
            $subscriptionsActiveFilters[] = ['label' => __('Throttled only'), 'clear' => "\$set('throttled', '')"];
        }
    @endphp

    <x-admin.filter-bar modal-name="filters-subscriptions" :active="$subscriptionsActiveFilters" class="mt-4">
        <flux:field>
            <flux:label>{{ __('From') }}</flux:label>
            <flux:input type="date" wire:model.live="from" />
        </flux:field>
        <flux:field>
            <flux:label>{{ __('To') }}</flux:label>
            <flux:input type="date" wire:model.live="to" />
        </flux:field>
        <div class="sm:col-span-2">
            <flux:input wire:model.live.debounce.350ms="search" icon="magnifying-glass" placeholder="{{ __('Search MAC, shop, package, payment ref') }}" />
        </div>
        <flux:select wire:model.live="status">
            <flux:select.option value="">{{ __('All statuses') }}</flux:select.option>
            <flux:select.option value="active">{{ __('Active now') }}</flux:select.option>
            <flux:select.option value="expiring_soon">{{ __('Expiring within 24 hours') }}</flux:select.option>
            <flux:select.option value="expired">{{ __('Expired') }}</flux:select.option>
        </flux:select>
        <flux:select wire:model.live="source">
            <flux:select.option value="">{{ __('All sources') }}</flux:select.option>
            <flux:select.option value="paid">{{ __('Paid access') }}</flux:select.option>
            <flux:select.option value="test">{{ __('Test access') }}</flux:select.option>
        </flux:select>
        <flux:select wire:model.live="throttled">
            <flux:select.option value="">{{ __('Any speed state') }}</flux:select.option>
            <flux:select.option value="1">{{ __('Throttled only') }}</flux:select.option>
        </flux:select>
        <flux:button type="button" variant="outline" icon="x-mark" class="w-full sm:col-span-2" wire:click="clearFilters" x-on:click="$flux.modal('filters-subscriptions').close()" wire:loading.attr="disabled" wire:target="clearFilters,from,to,search,status,source,throttled">
            {{ __('Reset') }}
        </flux:button>
    </x-admin.filter-bar>

    <div wire:loading.flex wire:target="from,to,search,status,source,throttled,setPreset,showAllDates,clearFilters" class="mt-4 hidden rounded-md border border-sky-200 bg-sky-50 px-4 py-3 text-sm text-sky-800">
        {{ __('Updating access report...') }}
    </div>

    <div wire:loading.flex wire:target="inspect" class="mt-4 hidden rounded-md border border-sky-200 bg-sky-50 px-4 py-3 text-sm text-sky-800">
        {{ __('Loading access activity...') }}
    </div>

    <div class="mt-6 overflow-x-auto overflow-y-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900">
        <table class="min-w-[1040px] w-full text-left text-sm">
            <thead class="border-b border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 text-zinc-500 dark:text-zinc-400">
                <tr>
                    <x-admin.sortable-th column="created_at" :sort-by="$sortBy" :sort-direction="$sortDirection">{{ __('Device') }}</x-admin.sortable-th>
                    <th class="px-4 py-3 font-medium">{{ __('Package') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('Shop') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('Source') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('Status') }}</th>
                    <th class="px-4 py-3 text-right font-medium">{{ __('Transfer') }}</th>
                    <x-admin.sortable-th column="expires_at" :sort-by="$sortBy" :sort-direction="$sortDirection" align="right">{{ __('Access window') }}</x-admin.sortable-th>
                    <th class="px-4 py-3 text-right font-medium">{{ __('Inspect') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                @forelse ($subscriptions as $subscription)
                    @php
                        $isActive = $subscription->expires_at->isFuture();
                        $usage = $subscription->radius_usage;
                    @endphp
                    <tr wire:key="subscription-{{ $subscription->id }}">
                        <td class="px-4 py-3">
                            <p class="font-mono text-xs font-medium">{{ $subscription->mac_address }}</p>
                            @if ($subscription->device_hostname)
                                <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $subscription->device_hostname }}</p>
                            @endif
                            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">Created {{ $subscription->created_at->diffForHumans() }} ({{ $subscription->created_at->displayTz()->format('M j, Y g:i A') }})</p>
                        </td>
                        <td class="px-4 py-3">
                            <p class="font-medium">{{ $subscription->package?->name ?? 'Deleted package' }}</p>
                            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $subscription->package?->speed_limit_profile ?: 'No bandwidth profile' }}</p>
                        </td>
                        <td class="px-4 py-3">
                            <p>{{ $subscription->shop?->name ?? 'Deleted shop' }}</p>
                            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $subscription->shop?->tenant?->company_name }}</p>
                        </td>
                        <td class="px-4 py-3">
                            @if ($subscription->payment)
                                <flux:badge color="green">{{ __('Paid') }}</flux:badge>
                                <p class="mt-2 font-mono text-xs text-zinc-500 dark:text-zinc-400">{{ $subscription->payment->tx_ref }}</p>
                            @else
                                <flux:badge color="sky">{{ __('Test') }}</flux:badge>
                                <p class="mt-2 text-xs text-zinc-500 dark:text-zinc-400">{{ __('No payment attached') }}</p>
                            @endif
                        </td>
                        <td class="px-4 py-3">
                            <flux:badge :color="$isActive ? 'green' : 'zinc'">
                                {{ $isActive ? 'Active' : 'Expired' }}
                            </flux:badge>
                            @if ($subscription->is_throttled)
                                <p class="mt-2 text-xs font-medium text-amber-700">{{ __('FUP throttled') }}</p>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-right">
                            @if ($usage['available'])
                                <p class="font-medium">{{ $formatBytes($usage['total_bytes']) }}</p>
                                <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">Down {{ $formatBytes($usage['download_bytes']) }}</p>
                                <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">Up {{ $formatBytes($usage['upload_bytes']) }}</p>
                                <p class="mt-1 text-xs text-zinc-400 dark:text-zinc-500">{{ number_format($usage['session_count']) }} RADIUS {{ \Illuminate\Support\Str::plural('session', $usage['session_count']) }}</p>
                            @else
                                <p class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('Accounting unavailable') }}</p>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-right">
                            <p class="font-medium">{{ $subscription->expires_at->displayTz()->format('M j, Y g:i A') }}</p>
                            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">Started {{ $subscription->starts_at->displayTz()->format('M j, Y g:i A') }}</p>
                        </td>
                        <td class="px-4 py-3 text-right">
                            <flux:button type="button" wire:click="inspect({{ $subscription->id }})" wire:loading.attr="disabled" wire:target="inspect({{ $subscription->id }})" variant="outline" size="sm" icon="magnifying-glass">
                                {{ __('Deep inspect') }}
                            </flux:button>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="px-4 py-8 text-center text-zinc-500 dark:text-zinc-400">{{ __('No access records found.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-4">{{ $subscriptions->links() }}</div>

    <flux:modal wire:model.self="showInspectModal" class="md:w-5xl" :dismissible="true" variant="flyout">
        @if ($selectedSubscription)
            @php
                $usage = $selectedSubscription->radius_usage;
                $sessions = $selectedSubscription->radius_sessions;
            @endphp

            <div class="space-y-6">
                <div class="flex flex-col justify-between gap-3 md:flex-row md:items-start">
                    <div class="min-w-0">
                        <flux:heading level="2" size="lg">{{ __('Access Activity') }}</flux:heading>

                        @if (! $editingMacAddress)
                            <flux:text class="mt-2 text-sm text-zinc-500 dark:text-zinc-400">
                                {{ $selectedSubscription->mac_address }} on {{ $selectedSubscription->shop?->name ?? 'Deleted shop' }}
                                <button type="button" class="ml-2 text-xs font-medium underline decoration-zinc-300 underline-offset-4 text-blue-600 dark:text-blue-400" wire:click="startEditingMacAddress">
                                    {{ __('Change device') }}
                                </button>
                            </flux:text>

                            {{--
                                2026-10-17: captured in the background right after
                                grant (CaptureSubscriptionDeviceHostname) from the
                                device's own DHCP lease host-name -- a much more
                                durable way for staff to recognize "whose phone this
                                is" than the MAC above, which privacy-randomization
                                can change on its own. Blank until that job has had
                                a chance to run, or if the lease never carried one.
                            --}}
                            @if ($selectedSubscription->device_hostname)
                                <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">
                                    {{ __('Device name:') }} <span class="font-medium text-zinc-700 dark:text-zinc-300">{{ $selectedSubscription->device_hostname }}</span>
                                </p>
                            @endif

                            {{--
                                2026-10-09: audit trail for the automated MAC-change
                                recovery (shops.auto_recover_mac_changes) -- so staff
                                investigating a customer's access can see this moved
                                on its own, and from what MAC, without needing to read
                                the server's log file.
                            --}}
                            @if ($selectedSubscription->mac_auto_recovered_at)
                                <p class="mt-1 text-xs text-amber-700 dark:text-amber-500">
                                    {{ __('Auto-recovered from :mac :time', ['mac' => $selectedSubscription->mac_recovered_from, 'time' => $selectedSubscription->mac_auto_recovered_at->diffForHumans()]) }} ({{ $selectedSubscription->mac_auto_recovered_at->displayTz()->format('M j, Y g:i A') }})
                                </p>
                            @endif
                        @else
                            {{--
                                2026-10-09, direct request: a phone's privacy-randomized
                                MAC can change on reconnect, leaving an already-paid
                                customer stuck on the payment page again under their
                                device's new MAC. This retargets the same paid
                                subscription at the new MAC instead of a second charge.
                            --}}
                            <div class="mt-2">
                                <div class="flex flex-wrap items-center gap-2">
                                    <flux:input wire:model="newMacAddress" placeholder="{{ __('AA:BB:CC:DD:EE:FF') }}" size="sm" class="w-48" />
                                    <flux:button type="button" size="sm" variant="primary" wire:click="changeMacAddress" wire:loading.attr="disabled" wire:target="changeMacAddress">
                                        {{ __('Save') }}
                                    </flux:button>
                                    <flux:button type="button" size="sm" variant="ghost" wire:click="$set('editingMacAddress', false)">
                                        {{ __('Cancel') }}
                                    </flux:button>
                                </div>
                                <flux:error name="newMacAddress" />
                                <p class="mt-1 text-xs text-zinc-400 dark:text-zinc-500">
                                    {{ __('Use this if the customer\'s phone presented a new (randomized) MAC and they\'re being asked to pay again for access they already own.') }}
                                </p>
                            </div>
                        @endif
                    </div>

                    <flux:badge :color="$selectedSubscription->expires_at->isFuture() ? 'green' : 'zinc'">
                        {{ $selectedSubscription->expires_at->isFuture() ? 'Active' : 'Expired' }}
                    </flux:badge>
                </div>

                <section class="grid gap-3 md:grid-cols-4">
                    @foreach ([
                        ['label' => __('Total transfer'), 'value' => $formatBytes($usage['total_bytes'])],
                        ['label' => __('Download'), 'value' => $formatBytes($usage['download_bytes'])],
                        ['label' => __('Upload'), 'value' => $formatBytes($usage['upload_bytes'])],
                        ['label' => __('RADIUS sessions'), 'value' => number_format($usage['session_count'])],
                    ] as $stat)
                        <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4">
                            <p class="text-xs font-medium uppercase text-zinc-500 dark:text-zinc-400">{{ $stat['label'] }}</p>
                            <p class="mt-2 text-xl font-semibold">{{ $stat['value'] }}</p>
                        </div>
                    @endforeach
                </section>

                <section class="grid gap-3 rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-4 text-sm md:grid-cols-2">
                    <div>
                        <p class="text-xs font-medium uppercase text-zinc-500 dark:text-zinc-400">{{ __('Package') }}</p>
                        <p class="mt-1 font-medium">{{ $selectedSubscription->package?->name ?? 'Deleted package' }}</p>
                        <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $selectedSubscription->package?->speed_limit_profile ?: 'No bandwidth profile' }}</p>
                    </div>
                    <div>
                        <p class="text-xs font-medium uppercase text-zinc-500 dark:text-zinc-400">{{ __('Access window') }}</p>
                        <p class="mt-1 font-medium">{{ $selectedSubscription->starts_at->displayTz()->format('M j, Y g:i A') }} - {{ $selectedSubscription->expires_at->displayTz()->format('M j, Y g:i A') }}</p>
                    </div>
                    <div>
                        <p class="text-xs font-medium uppercase text-zinc-500 dark:text-zinc-400">{{ __('Source') }}</p>
                        <p class="mt-1 font-medium">{{ $selectedSubscription->payment ? 'Paid' : 'Test' }}</p>
                        @if ($selectedSubscription->payment)
                            <p class="mt-1 font-mono text-xs text-zinc-500 dark:text-zinc-400">{{ $selectedSubscription->payment->tx_ref }}</p>
                        @endif
                    </div>
                    <div>
                        <p class="text-xs font-medium uppercase text-zinc-500 dark:text-zinc-400">{{ __('Tenant') }}</p>
                        <p class="mt-1 font-medium">{{ $selectedSubscription->shop?->tenant?->company_name ?? 'Unknown tenant' }}</p>
                    </div>
                </section>

                <section class="overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900">
                    <div class="border-b border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 px-4 py-3">
                        <h3 class="font-semibold">{{ __('RADIUS accounting sessions') }}</h3>
                        <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ __('Only sessions whose start time falls inside this access window are included.') }}</p>
                    </div>

                    <div class="overflow-x-auto overflow-y-hidden">
                        <table class="min-w-[760px] w-full text-left text-sm">
                            <thead class="border-b border-zinc-200 dark:border-zinc-700 text-zinc-500 dark:text-zinc-400">
                                <tr>
                                    <th class="px-4 py-3 font-medium">{{ __('Session') }}</th>
                                    <th class="px-4 py-3 font-medium">{{ __('Router / IP') }}</th>
                                    <th class="px-4 py-3 font-medium">{{ __('Started') }}</th>
                                    <th class="px-4 py-3 font-medium">{{ __('Updated / Stopped') }}</th>
                                    <th class="px-4 py-3 text-right font-medium">{{ __('Transfer') }}</th>
                                    <th class="px-4 py-3 font-medium">{{ __('End reason') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                                @forelse ($sessions as $session)
                                    <tr>
                                        <td class="px-4 py-3">
                                            <p class="font-mono text-xs font-medium">{{ $session->acctsessionid }}</p>
                                            <p class="mt-1 font-mono text-xs text-zinc-500 dark:text-zinc-400">{{ $session->acctuniqueid }}</p>
                                        </td>
                                        <td class="px-4 py-3">
                                            <p class="font-mono text-xs">{{ $session->nasipaddress ?: 'Unknown NAS' }}</p>
                                            <p class="mt-1 font-mono text-xs text-zinc-500 dark:text-zinc-400">{{ $session->framedipaddress ?: 'No framed IP' }}</p>
                                        </td>
                                        <td class="px-4 py-3 text-zinc-600 dark:text-zinc-400">
                                            {{ $session->acctstarttime ? \Illuminate\Support\Carbon::parse($session->acctstarttime)->displayTz()->format('M j, Y g:i A') : 'Unknown' }}
                                        </td>
                                        <td class="px-4 py-3 text-zinc-600 dark:text-zinc-400">
                                            <p>{{ $session->acctupdatetime ? \Illuminate\Support\Carbon::parse($session->acctupdatetime)->displayTz()->format('M j, Y g:i A') : 'No update' }}</p>
                                            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $session->acctstoptime ? 'Stopped '.\Illuminate\Support\Carbon::parse($session->acctstoptime)->displayTz()->format('M j, Y g:i A') : 'Still open / no stop' }}</p>
                                        </td>
                                        <td class="px-4 py-3 text-right">
                                            <p class="font-medium">{{ $formatBytes($session->total_bytes) }}</p>
                                            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">Down {{ $formatBytes($session->download_bytes) }}</p>
                                            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">Up {{ $formatBytes($session->upload_bytes) }}</p>
                                        </td>
                                        <td class="px-4 py-3 text-zinc-600 dark:text-zinc-400">
                                            {{ $session->acctterminatecause ?: 'Not stopped' }}
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="6" class="px-4 py-8 text-center text-zinc-500 dark:text-zinc-400">
                                            {{ __('No RADIUS accounting sessions were found for this access window.') }}
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </section>

                <div class="flex justify-end">
                    <flux:button type="button" variant="outline" wire:click="closeInspect">{{ __('Close') }}</flux:button>
                </div>
            </div>
        @endif
    </flux:modal>
</div>
