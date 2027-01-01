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

    <div class="mb-4 flex flex-col justify-between gap-3 sm:flex-row sm:items-center">
        <div>
            <p class="text-sm text-zinc-500 dark:text-zinc-400">{{ __('Create fixed subscriber credentials for PPPoE CPE, ONT, or customer routers.') }}</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <flux:button href="{{ route('admin.packages.index', ['service' => 'pppoe_capable']) }}" wire:navigate variant="outline" icon="radio">
                {{ __('PPPoE Plans') }}
            </flux:button>
            <flux:button href="{{ route('admin.pppoe-subscribers.export', array_filter(['search' => $search, 'status' => $status])) }}" variant="outline" icon="arrow-down-tray">
                {{ __('Export CSV') }}
            </flux:button>
            <flux:button type="button" wire:click="syncUnsynced" variant="outline" icon="arrow-path" wire:loading.attr="disabled" wire:target="syncUnsynced">
                <span wire:loading.remove wire:target="syncUnsynced">{{ __('Sync Unsynced') }}</span>
                <span wire:loading wire:target="syncUnsynced">{{ __('Syncing...') }}</span>
            </flux:button>
            <flux:button type="button" wire:click="create" variant="primary" icon="plus" wire:loading.attr="disabled" wire:target="create">
                {{ __('Add PPPoE Customer') }}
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
            ['key' => '', 'label' => __('Customers'), 'value' => $summary['total'], 'hint' => __('All matching PPPoE records')],
            ['key' => 'active', 'label' => __('Active'), 'value' => $summary['active'], 'hint' => __('Can authenticate now')],
            ['key' => 'expiring_soon', 'label' => __('Due soon'), 'value' => $summary['expiring_soon'], 'hint' => __('Expires within 7 days')],
            ['key' => 'expired', 'label' => __('Expired'), 'value' => $summary['expired'], 'hint' => __('Needs renewal')],
            ['key' => 'disabled', 'label' => __('Disabled'), 'value' => $summary['disabled'], 'hint' => __('Blocked from RADIUS')],
            ['key' => 'unsynced', 'label' => __('Unsynced'), 'value' => $summary['unsynced'], 'hint' => __('Not yet pushed to RADIUS')],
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
        $pppoeStatusLabels = [
            'active' => 'Active',
            'expiring_soon' => 'Expiring within 7 days',
            'expired' => 'Expired',
            'disabled' => 'Disabled',
            'unsynced' => 'Unsynced to RADIUS',
        ];
        $pppoeActiveFilters = [];
        if (filled($search)) {
            $pppoeActiveFilters[] = ['label' => 'Search: "'.$search.'"', 'clear' => "\$set('search', '')"];
        }
        if (filled($status)) {
            $pppoeActiveFilters[] = ['label' => 'Status: '.($pppoeStatusLabels[$status] ?? $status), 'clear' => "\$set('status', '')"];
        }
    @endphp

    <x-admin.filter-bar modal-name="filters-pppoe-subscribers" :active="$pppoeActiveFilters">
        <div class="sm:col-span-2">
            <flux:input wire:model.live.debounce.350ms="search" icon="magnifying-glass" placeholder="{{ __('Search username, name, phone, email, shop') }}" />
        </div>
        <flux:select wire:model.live="status">
            <flux:select.option value="">{{ __('All statuses') }}</flux:select.option>
            <flux:select.option value="active">{{ __('Active') }}</flux:select.option>
            <flux:select.option value="expiring_soon">{{ __('Expiring within 7 days') }}</flux:select.option>
            <flux:select.option value="expired">{{ __('Expired') }}</flux:select.option>
            <flux:select.option value="disabled">{{ __('Disabled') }}</flux:select.option>
            <flux:select.option value="unsynced">{{ __('Unsynced to RADIUS') }}</flux:select.option>
        </flux:select>
        <flux:button type="button" variant="outline" icon="x-mark" class="w-full sm:col-span-2" wire:click="clearFilters" x-on:click="$flux.modal('filters-pppoe-subscribers').close()" wire:loading.attr="disabled" wire:target="clearFilters,search,status">
            {{ __('Reset') }}
        </flux:button>
    </x-admin.filter-bar>

    <div wire:loading.flex wire:target="search,status,clearFilters,save,delete,renew,sync,syncUnsynced" class="mt-4 hidden rounded-md border border-sky-200 bg-sky-50 px-4 py-3 text-sm text-sky-800">
        {{ __('Updating PPPoE customers...') }}
    </div>

    <div wire:loading.flex wire:target="inspect" class="mt-4 hidden rounded-md border border-sky-200 bg-sky-50 px-4 py-3 text-sm text-sky-800">
        {{ __('Loading PPPoE activity...') }}
    </div>

    <div class="mt-6 overflow-x-auto overflow-y-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900">
        <table class="min-w-[1120px] w-full text-left text-sm">
            <thead class="border-b border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 text-zinc-500 dark:text-zinc-400">
                <tr>
                    <x-admin.sortable-th column="created_at" :sort-by="$sortBy" :sort-direction="$sortDirection">{{ __('Customer') }}</x-admin.sortable-th>
                    <th class="px-4 py-3 font-medium">{{ __('Credentials') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('Package') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('Shop') }}</th>
                    <x-admin.sortable-th column="expires_at" :sort-by="$sortBy" :sort-direction="$sortDirection">{{ __('Status') }}</x-admin.sortable-th>
                    <th class="px-4 py-3 text-right font-medium">{{ __('Usage') }}</th>
                    <th class="px-4 py-3 text-right font-medium">{{ __('Actions') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                @forelse ($subscribers as $subscriber)
                    @php
                        $isActive = $subscriber->isCurrentlyActive();
                        $usage = $subscriber->radius_usage;
                    @endphp
                    <tr wire:key="pppoe-subscriber-{{ $subscriber->id }}">
                        <td class="px-4 py-3">
                            <p class="font-medium">{{ $subscriber->full_name ?: 'Unnamed customer' }}</p>
                            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $subscriber->phone ?: 'No phone' }}{{ $subscriber->email ? ' - '.$subscriber->email : '' }}</p>
                        </td>
                        <td class="px-4 py-3">
                            <p class="font-mono text-xs font-medium">{{ $subscriber->username }}</p>
                            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ __('Password hidden. Edit to reset.') }}</p>
                        </td>
                        <td class="px-4 py-3">
                            <p class="font-medium">{{ $subscriber->package?->name ?? 'Deleted package' }}</p>
                            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $subscriber->package?->speed_limit_profile ?: 'No speed profile' }}</p>
                        </td>
                        <td class="px-4 py-3">
                            <p>{{ $subscriber->shop?->name ?? 'Deleted shop' }}</p>
                            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $subscriber->shop?->tenant?->company_name }}</p>
                        </td>
                        <td class="px-4 py-3">
                            <flux:badge :color="$isActive ? 'green' : ($subscriber->is_active ? 'amber' : 'zinc')">
                                {{ $isActive ? 'Active' : ($subscriber->is_active ? 'Expired' : 'Disabled') }}
                            </flux:badge>
                            @if ($subscriber->is_active && $subscriber->expires_at && $subscriber->expires_at->isFuture() && $subscriber->expires_at->lessThanOrEqualTo(now()->addDays(7)))
                                <flux:badge color="amber" class="ml-1">{{ __('Due soon') }}</flux:badge>
                            @endif
                            @if (! $subscriber->last_provisioned_at)
                                <flux:badge color="zinc" class="ml-1">{{ __('Unsynced') }}</flux:badge>
                            @endif
                            <p class="mt-2 text-xs text-zinc-500 dark:text-zinc-400">
                                {{ $subscriber->expires_at ? 'Expires '.$subscriber->expires_at->displayTz()->format('M j, Y g:i A') : 'No expiry set' }}
                            </p>
                            <p class="mt-1 text-xs text-zinc-400 dark:text-zinc-500">
                                {{ $subscriber->last_provisioned_at ? 'Synced '.$subscriber->last_provisioned_at->diffForHumans() : 'Not synced yet' }}
                            </p>
                        </td>
                        <td class="px-4 py-3 text-right">
                            @if ($usage['available'])
                                <p class="font-medium">{{ $formatBytes($usage['total_bytes']) }}</p>
                                <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">Down {{ $formatBytes($usage['download_bytes']) }}</p>
                                <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">Up {{ $formatBytes($usage['upload_bytes']) }}</p>
                                <p class="mt-1 text-xs text-zinc-400 dark:text-zinc-500">
                                    {{ number_format($usage['open_session_count']) }} online /
                                    {{ number_format($usage['session_count']) }} total
                                </p>
                            @else
                                <p class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('Accounting unavailable') }}</p>
                            @endif
                        </td>
                        <td class="px-4 py-3">
                            <div class="flex justify-end gap-2">
                                <flux:button type="button" wire:click="edit({{ $subscriber->id }})" wire:loading.attr="disabled" wire:target="edit({{ $subscriber->id }})" variant="outline" size="sm" icon="pencil-square">{{ __('Edit') }}</flux:button>
                                <flux:button type="button" wire:click="inspect({{ $subscriber->id }})" wire:loading.attr="disabled" wire:target="inspect({{ $subscriber->id }})" variant="outline" size="sm" icon="magnifying-glass">
                                    {{ __('Inspect') }}
                                </flux:button>
                                <flux:dropdown>
                                    <flux:button type="button" variant="outline" size="sm" icon="ellipsis-vertical" aria-label="{{ __('More actions') }}" />
                                    <flux:menu>
                                        <flux:menu.item wire:click="renew({{ $subscriber->id }})" icon="arrow-path">{{ __('Renew') }}</flux:menu.item>
                                        <flux:menu.item wire:click="sync({{ $subscriber->id }})" icon="cloud-arrow-up">{{ __('Sync') }}</flux:menu.item>
                                        <flux:menu.item wire:click="setupNote({{ $subscriber->id }})" icon="clipboard-document-list">{{ __('Setup note') }}</flux:menu.item>
                                        <flux:menu.separator />
                                        <flux:menu.item wire:click="confirmDelete({{ $subscriber->id }})" icon="trash" variant="danger">{{ __('Delete') }}</flux:menu.item>
                                    </flux:menu>
                                </flux:dropdown>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="px-4 py-8 text-center text-zinc-500 dark:text-zinc-400">{{ __('No PPPoE customers found.') }}</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-4">{{ $subscribers->links() }}</div>

    <flux:modal wire:model.self="showFormModal" class="md:w-3xl" :dismissible="true" variant="flyout">
        <form wire:submit="save" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ $editingSubscriberId ? 'Edit PPPoE Customer' : 'Add PPPoE Customer' }}</flux:heading>
                <flux:text class="mt-2">{{ __('The login works while the customer is active and not expired.') }}</flux:text>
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
                    <flux:label>{{ __('PPPoE package') }}</flux:label>
                    <flux:select wire:model="package_id" required>
                        <option value="">{{ __('Select PPPoE package') }}</option>
                        @foreach ($packages as $package)
                            <option value="{{ $package->id }}">{{ $package->name }} / {{ $package->speed_limit_profile }}</option>
                        @endforeach
                    </flux:select>
                    <flux:description>{{ __('Only active packages marked PPPoE or Both appear here.') }}</flux:description>
                    <flux:error name="package_id" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Username') }}</flux:label>
                    <flux:input wire:model.blur="username" icon="user" placeholder="{{ __('customer001') }}" required />
                    <flux:error name="username" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ $editingSubscriberId ? 'New password' : 'Password' }}</flux:label>
                    <flux:input wire:model.blur="password" icon="key" placeholder="{{ $editingSubscriberId ? 'Leave blank to keep current password' : 'Generated password' }}" viewable />
                    <flux:description>{{ __('Enter this on the customer CPE/router PPPoE WAN settings.') }}</flux:description>
                    <flux:error name="password" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Customer name') }}</flux:label>
                    <flux:input wire:model.blur="full_name" icon="identification" placeholder="{{ __('Customer full name') }}" />
                    <flux:error name="full_name" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Phone') }}</flux:label>
                    <flux:input wire:model.blur="phone" icon="phone" placeholder="080..." />
                    <flux:error name="phone" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Email') }}</flux:label>
                    <flux:input type="email" wire:model.blur="email" icon="envelope" placeholder="customer@example.com" />
                    <flux:error name="email" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Starts at') }}</flux:label>
                    <flux:input type="datetime-local" wire:model.blur="starts_at" />
                    <flux:error name="starts_at" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Expires at') }}</flux:label>
                    <flux:input type="datetime-local" wire:model.blur="expires_at" />
                    <flux:description>{{ __('Leave blank to use the selected package duration.') }}</flux:description>
                    <flux:error name="expires_at" />
                </flux:field>
            </div>

            <flux:checkbox wire:model.live="is_active" label="{{ __('Active (can connect)') }}" />

            <div class="flex justify-end gap-3">
                <flux:button type="button" variant="ghost" wire:click="$set('showFormModal', false)">{{ __('Cancel') }}</flux:button>
                <flux:button type="submit" variant="primary" icon="check" wire:loading.attr="disabled" wire:target="save">
                    <span wire:loading.remove wire:target="save">{{ __('Save Customer') }}</span>
                    <span wire:loading wire:target="save">{{ __('Saving...') }}</span>
                </flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal wire:model.self="showInspectModal" class="md:w-5xl" :dismissible="true" variant="flyout">
        @if ($selectedSubscriber)
            @php
                $usage = $selectedSubscriber->radius_usage;
                $sessions = $selectedSubscriber->radius_sessions;
                $isActive = $selectedSubscriber->isCurrentlyActive();
            @endphp

            <div class="space-y-6">
                <div class="flex flex-col justify-between gap-3 md:flex-row md:items-start">
                    <div>
                        <flux:heading level="2" size="lg">{{ __('PPPoE Activity') }}</flux:heading>
                        <flux:text class="mt-2 text-sm text-zinc-500 dark:text-zinc-400">
                            {{ $selectedSubscriber->username }} on {{ $selectedSubscriber->shop?->name ?? 'Deleted shop' }}
                        </flux:text>
                    </div>

                    <flux:badge :color="$isActive ? 'green' : ($selectedSubscriber->is_active ? 'amber' : 'zinc')">
                        {{ $isActive ? 'Active' : ($selectedSubscriber->is_active ? 'Expired' : 'Disabled') }}
                    </flux:badge>
                </div>

                <section class="grid gap-3 md:grid-cols-5">
                    @foreach ([
                        ['label' => __('Total transfer'), 'value' => $formatBytes($usage['total_bytes'])],
                        ['label' => __('Download'), 'value' => $formatBytes($usage['download_bytes'])],
                        ['label' => __('Upload'), 'value' => $formatBytes($usage['upload_bytes'])],
                        ['label' => __('Online sessions'), 'value' => number_format($usage['open_session_count'])],
                        ['label' => __('Total sessions'), 'value' => number_format($usage['session_count'])],
                    ] as $stat)
                        <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4">
                            <p class="text-xs font-medium uppercase text-zinc-500 dark:text-zinc-400">{{ $stat['label'] }}</p>
                            <p class="mt-2 text-xl font-semibold">{{ $stat['value'] }}</p>
                        </div>
                    @endforeach
                </section>

                <section class="grid gap-3 rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-4 text-sm md:grid-cols-2">
                    <div>
                        <p class="text-xs font-medium uppercase text-zinc-500 dark:text-zinc-400">{{ __('Customer') }}</p>
                        <p class="mt-1 font-medium">{{ $selectedSubscriber->full_name ?: 'Unnamed customer' }}</p>
                        <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $selectedSubscriber->phone ?: 'No phone' }}{{ $selectedSubscriber->email ? ' - '.$selectedSubscriber->email : '' }}</p>
                    </div>
                    <div>
                        <p class="text-xs font-medium uppercase text-zinc-500 dark:text-zinc-400">{{ __('Credentials') }}</p>
                        <p class="mt-1 font-mono text-xs font-medium">{{ $selectedSubscriber->username }}</p>
                        <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ __('Password is hidden. Edit this customer to reset it.') }}</p>
                    </div>
                    <div>
                        <p class="text-xs font-medium uppercase text-zinc-500 dark:text-zinc-400">{{ __('Package') }}</p>
                        <p class="mt-1 font-medium">{{ $selectedSubscriber->package?->name ?? 'Deleted package' }}</p>
                        <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $selectedSubscriber->package?->speed_limit_profile ?: 'No bandwidth profile' }}</p>
                    </div>
                    <div>
                        <p class="text-xs font-medium uppercase text-zinc-500 dark:text-zinc-400">{{ __('Access window') }}</p>
                        <p class="mt-1 font-medium">
                            {{ $selectedSubscriber->starts_at ? $selectedSubscriber->starts_at->displayTz()->format('M j, Y g:i A') : 'No start' }}
                            -
                            {{ $selectedSubscriber->expires_at ? $selectedSubscriber->expires_at->displayTz()->format('M j, Y g:i A') : 'No expiry' }}
                        </p>
                    </div>
                    <div>
                        <p class="text-xs font-medium uppercase text-zinc-500 dark:text-zinc-400">{{ __('Last seen') }}</p>
                        <p class="mt-1 font-medium">{{ $usage['last_seen_at'] ? $usage['last_seen_at']->displayTz()->format('M j, Y g:i A') : 'No accounting yet' }}</p>
                    </div>
                    <div>
                        <p class="text-xs font-medium uppercase text-zinc-500 dark:text-zinc-400">{{ __('Tenant') }}</p>
                        <p class="mt-1 font-medium">{{ $selectedSubscriber->shop?->tenant?->company_name ?? 'Unknown tenant' }}</p>
                    </div>
                </section>

                <section class="overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900">
                    <div class="border-b border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 px-4 py-3">
                        <h3 class="font-semibold">{{ __('RADIUS accounting sessions') }}</h3>
                        <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ __('These are the latest connections for this PPPoE username.') }}</p>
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
                                            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $session->acctstoptime ? 'Stopped '.\Illuminate\Support\Carbon::parse($session->acctstoptime)->displayTz()->format('M j, Y g:i A') : 'Still online / no stop' }}</p>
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
                                            {{ __('No RADIUS accounting sessions were found for this PPPoE username.') }}
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </section>

                {{--
                    2026-11-10, direct request ("find a way to track pppoe
                    transaction"): every subscriber creation and renewal now
                    writes a real Payment row (PppoeSubscriberManagementService::
                    recordPayment(), offline/manual provider "pppoe_manual" --
                    the tenant collects this outside the app, the same POS
                    convention) -- shown here so a transaction history is
                    visible right where staff are already looking, on top of
                    these rows also appearing in the normal Sales/Payment
                    reports with no changes needed there.
                --}}
                <section class="overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900">
                    <div class="border-b border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 px-4 py-3">
                        <h3 class="font-semibold">{{ __('Payment history') }}</h3>
                        <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ __('Every creation/renewal is recorded here as its own transaction, offline/manual -- it also shows up in the normal Payments and Sales Report pages.') }}</p>
                    </div>

                    <div class="overflow-x-auto overflow-y-hidden">
                        <table class="min-w-[560px] w-full text-left text-sm">
                            <thead class="border-b border-zinc-200 dark:border-zinc-700 text-zinc-500 dark:text-zinc-400">
                                <tr>
                                    <th class="px-4 py-3 font-medium">{{ __('Reference') }}</th>
                                    <th class="px-4 py-3 font-medium">{{ __('Paid') }}</th>
                                    <th class="px-4 py-3 text-right font-medium">{{ __('Amount') }}</th>
                                    <th class="px-4 py-3 font-medium">{{ __('Status') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                                @forelse ($selectedSubscriber->payments as $payment)
                                    <tr>
                                        <td class="px-4 py-3 font-mono text-xs">{{ $payment->tx_ref }}</td>
                                        <td class="px-4 py-3 text-zinc-600 dark:text-zinc-400">{{ $payment->paid_at?->displayTz()->format('M j, Y g:i A') ?? 'Not paid yet' }}</td>
                                        <td class="px-4 py-3 text-right font-medium">{{ $payment->currency }} {{ number_format($payment->gross_amount ?: $payment->amount, 2) }}</td>
                                        <td class="px-4 py-3">
                                            <flux:badge :color="$payment->status === 'successful' ? 'green' : 'amber'" size="sm">{{ str_replace('_', ' ', $payment->status) }}</flux:badge>
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="4" class="px-4 py-8 text-center text-zinc-500 dark:text-zinc-400">
                                            {{ __('No payments have been recorded for this subscriber yet.') }}
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </section>

                <div class="flex justify-end gap-3">
                    <flux:button type="button" variant="outline" wire:click="renew({{ $selectedSubscriber->id }})" wire:loading.attr="disabled" wire:target="renew({{ $selectedSubscriber->id }})" icon="arrow-path">
                        <span wire:loading.remove wire:target="renew({{ $selectedSubscriber->id }})">{{ __('Renew Customer') }}</span>
                        <span wire:loading wire:target="renew({{ $selectedSubscriber->id }})">{{ __('Renewing...') }}</span>
                    </flux:button>
                    <flux:button type="button" variant="ghost" wire:click="closeInspect">{{ __('Close') }}</flux:button>
                </div>
            </div>
        @endif
    </flux:modal>

    <flux:modal wire:model.self="showSetupNoteModal" class="md:w-3xl" :dismissible="true" variant="flyout">
        @if ($setupNoteSubscriber)
            @php
                $setupLines = [
                    'PPPoE customer setup',
                    'Customer: '.($setupNoteSubscriber->full_name ?: 'Unnamed customer'),
                    'Shop: '.($setupNoteSubscriber->shop?->name ?? 'Deleted shop'),
                    'Package: '.($setupNoteSubscriber->package?->name ?? 'Deleted package'),
                    'Speed profile: '.($setupNoteSubscriber->package?->speed_limit_profile ?: 'Not set'),
                    'WAN connection type: PPPoE',
                    'Username: '.$setupNoteSubscriber->username,
                    'Password: '.$setupNoteSubscriber->password,
                    'Service name: leave blank unless the installer configured a specific service name',
                    'DNS/IP: automatic from the provider router',
                    'Expires: '.($setupNoteSubscriber->expires_at ? $setupNoteSubscriber->expires_at->displayTz()->format('M j, Y g:i A') : 'No expiry set'),
                    'After saving the CPE/ONT, confirm it appears online in MMS Radius accounting.',
                ];
                $setupText = implode("\n", $setupLines);
                $whatsAppUrl = \App\Support\PhoneNumbers::whatsappUrl($setupNoteSubscriber->phone, $setupNoteSubscriber->shop?->tenant?->country, $setupText);
            @endphp

            <div class="space-y-6">
                <div class="flex flex-col justify-between gap-3 md:flex-row md:items-start">
                    <div>
                        <flux:heading level="2" size="lg">{{ __('Customer Setup Note') }}</flux:heading>
                        <flux:text class="mt-2 text-sm text-zinc-500 dark:text-zinc-400">
                            {{ __('Share these PPPoE settings with the installer or enter them on the customer CPE/ONT.') }}
                        </flux:text>
                    </div>
                    <flux:badge :color="$setupNoteSubscriber->isCurrentlyActive() ? 'green' : 'amber'">
                        {{ $setupNoteSubscriber->isCurrentlyActive() ? 'Ready to connect' : 'Not currently active' }}
                    </flux:badge>
                </div>

                <section class="grid gap-3 rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4 text-sm md:grid-cols-2">
                    <div>
                        <p class="text-xs font-medium uppercase text-zinc-500 dark:text-zinc-400">{{ __('WAN type') }}</p>
                        <p class="mt-1 font-semibold">{{ __('PPPoE') }}</p>
                    </div>
                    <div>
                        <p class="text-xs font-medium uppercase text-zinc-500 dark:text-zinc-400">{{ __('Service name') }}</p>
                        <p class="mt-1 font-semibold">{{ __('Leave blank unless required') }}</p>
                    </div>
                    <div>
                        <p class="text-xs font-medium uppercase text-zinc-500 dark:text-zinc-400">{{ __('Username') }}</p>
                        <p class="mt-1 font-mono text-sm font-semibold">{{ $setupNoteSubscriber->username }}</p>
                    </div>
                    <div>
                        <p class="text-xs font-medium uppercase text-zinc-500 dark:text-zinc-400">{{ __('Password') }}</p>
                        <p class="mt-1 font-mono text-sm font-semibold">{{ $setupNoteSubscriber->password }}</p>
                    </div>
                    <div>
                        <p class="text-xs font-medium uppercase text-zinc-500 dark:text-zinc-400">{{ __('IP/DNS mode') }}</p>
                        <p class="mt-1 font-semibold">{{ __('Automatic') }}</p>
                    </div>
                    <div>
                        <p class="text-xs font-medium uppercase text-zinc-500 dark:text-zinc-400">{{ __('Package') }}</p>
                        <p class="mt-1 font-semibold">{{ $setupNoteSubscriber->package?->name ?? 'Deleted package' }}</p>
                    </div>
                </section>

                <flux:field>
                    <flux:label>{{ __('Copyable installer note') }}</flux:label>
                    <textarea
                        readonly
                        rows="12"
                        class="w-full rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 px-3 py-3 font-mono text-xs leading-5 text-zinc-800 dark:text-zinc-200 shadow-sm focus:border-zinc-400 dark:focus:border-zinc-500 focus:outline-none focus:ring-2 focus:ring-zinc-200 dark:focus:ring-zinc-700"
                    >{{ $setupText }}</textarea>
                    <flux:description>{{ __('Use this for MikroTik CPE, TP-Link, Huawei ONT, FiberHome, Ubiquiti, or any router with PPPoE client mode.') }}</flux:description>
                </flux:field>

                <div class="rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm leading-6 text-amber-900">
                    {{ __('Keep this password between the customer and installer. If it is exposed, use Edit to reset the PPPoE password.') }}
                </div>

                <div class="flex flex-col justify-end gap-3 sm:flex-row">
                    @if ($whatsAppUrl)
                        <flux:button href="{{ $whatsAppUrl }}" target="_blank" variant="outline" icon="chat-bubble-left-right">
                            {{ __('Send WhatsApp') }}
                        </flux:button>
                    @endif
                    <flux:button type="button" variant="ghost" wire:click="closeSetupNote">{{ __('Close') }}</flux:button>
                </div>
            </div>
        @endif
    </flux:modal>

    <flux:modal wire:model.self="showDeleteModal" class="md:w-lg" :dismissible="true">
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">{{ __('Delete PPPoE Customer') }}</flux:heading>
                <flux:text class="mt-2">{{ __('This removes the subscriber and stops their login.') }}</flux:text>
            </div>

            @if ($deletingSubscriber)
                <div class="rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-800">
                    <p class="font-medium">{{ $deletingSubscriber->username }}</p>
                    <p class="mt-1">{{ $deletingSubscriber->full_name ?: 'Unnamed customer' }}</p>
                </div>
            @endif

            <div class="flex justify-end gap-3">
                <flux:button type="button" variant="ghost" wire:click="$set('showDeleteModal', false)">{{ __('Cancel') }}</flux:button>
                <flux:button type="button" variant="danger" icon="trash" wire:click="delete" wire:loading.attr="disabled" wire:target="delete">
                    <span wire:loading.remove wire:target="delete">{{ __('Delete Customer') }}</span>
                    <span wire:loading wire:target="delete">{{ __('Deleting...') }}</span>
                </flux:button>
            </div>
        </div>
    </flux:modal>
</div>
