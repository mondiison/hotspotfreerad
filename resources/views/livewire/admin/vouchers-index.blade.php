<div>
    <div class="mb-4 flex flex-col justify-between gap-3 sm:flex-row sm:items-center">
        <div class="space-y-2">
            @if ($savedMessage)
                <div class="rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                    {{ $savedMessage }}
                </div>
            @endif
        </div>

        <div class="flex flex-wrap justify-end gap-2">
            @if ($isSuperAdmin)
                <flux:button type="button" variant="outline" icon="cog-6-tooth" wire:click="openArchiveSettings">
                    {{ __('Archive settings') }}
                </flux:button>
            @endif
            <flux:button href="{{ route('admin.vouchers.export', $exportQuery) }}" variant="outline" icon="arrow-down-tray">
                {{ __('Export CSV') }}
            </flux:button>
            <flux:button type="button" variant="primary" icon="plus" wire:click="create" wire:loading.attr="disabled" wire:target="create,save">
                {{ __('Generate Vouchers') }}
            </flux:button>
        </div>
    </div>

    {{-- 2026-12-14: replaced the old per-breakpoint column counts with one
         shared, auto-fitting rule every stat-card grid in this codebase
         now uses -- see payments-index.blade.php's own comment for why.
         NOT an inline directive, so this file's own existing compiler
         landmine (two multi-line PHP blocks co-existing) is unaffected. --}}
    <section class="mb-4 grid gap-3 grid-cols-[repeat(auto-fit,minmax(170px,1fr))]">
        @foreach ([
            ['label' => __('Vouchers'), 'value' => $summary['total'], 'hint' => __('All generated codes'), 'status' => ''],
            ['label' => __('Unused'), 'value' => $summary['unused'], 'hint' => __('Ready to sell or print'), 'status' => 'unused'],
            ['label' => __('Awaiting redemption'), 'value' => $summary['awaiting_redemption'], 'hint' => __('Purchased online, not yet claimed'), 'status' => 'awaiting_redemption'],
            ['label' => __('Sold'), 'value' => $summary['sold'], 'hint' => __('Sold, not yet redeemed'), 'status' => 'sold'],
            ['label' => __('Used'), 'value' => $summary['used'], 'hint' => __('Redeemed by devices'), 'status' => 'used'],
            ['label' => __('Voided'), 'value' => $summary['void'], 'hint' => __('Disabled before use'), 'status' => 'void'],
            ['label' => __('Sold value'), 'value' => 'NGN '.number_format($summary['sold_revenue'], 2), 'hint' => __('All recorded voucher sales'), 'status' => 'sold'],
            ['label' => __('Sales in range'), 'value' => 'NGN '.number_format($summary['sold_revenue_in_filter'], 2), 'hint' => number_format($summary['sold_in_filter']).' sold voucher(s)', 'status' => 'sold'],
            ['label' => __('Used this month'), 'value' => $summary['used_this_month'], 'hint' => __('Monthly voucher activity'), 'status' => 'used', 'action' => 'filterUsedThisMonth'],
            ['label' => __('Archived'), 'value' => $archivedCount, 'hint' => __('Deleted, awaiting permanent removal'), 'status' => 'archived'],
        ] as $stat)
            @php($isActiveStat = $status === $stat['status'] && (($stat['action'] ?? '') !== 'filterUsedThisMonth' || ($used_from === now()->startOfMonth()->toDateString() && $used_to === now()->endOfMonth()->toDateString())))
            <button
                type="button"
                wire:click="{{ $stat['action'] ?? "filterBy('{$stat['status']}')" }}"
                wire:loading.attr="disabled"
                wire:target="filterBy,filterUsedThisMonth"
                class="rounded-lg border px-4 py-3 text-left shadow-sm transition hover:border-zinc-400 dark:hover:border-zinc-500 {{ $isActiveStat ? 'border-zinc-950 bg-zinc-950 text-white dark:border-zinc-700 dark:bg-zinc-800' : 'border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 text-zinc-950 dark:text-zinc-100' }}"
            >
                <span class="block text-xs font-medium uppercase {{ $isActiveStat ? 'text-zinc-300 dark:text-zinc-600' : 'text-zinc-500 dark:text-zinc-400' }}">{{ $stat['label'] }}</span>
                <span class="mt-2 block text-2xl font-semibold">{{ is_numeric($stat['value']) ? number_format($stat['value']) : $stat['value'] }}</span>
                <span class="mt-1 block text-xs {{ $isActiveStat ? 'text-zinc-300 dark:text-zinc-600' : 'text-zinc-500 dark:text-zinc-400' }}">{{ $stat['hint'] }}</span>
            </button>
        @endforeach
    </section>

    {{-- Deliberately raw PHP tags, not Blade's inline-PHP directive: the stat-card
         loop above already has a single-line inline-PHP directive with deeply
         nested parens ($isActiveStat), and pairing it with a real multi-line
         inline-PHP block anywhere later in this same file makes Blade's
         directive matcher swallow everything between the two as unprocessed
         literal text. Raw tags sidestep that directive matching entirely. --}}
    <?php
        $voucherStatusLabels = [
            'active' => 'Active batches',
            'exhausted' => 'Fully used',
            'unused' => 'Has unused codes',
            'awaiting_redemption' => 'Has unclaimed purchases',
            'sold' => 'Sold not redeemed',
            'archived' => 'Archived (deleted)',
            'used' => 'Has used codes',
            'void' => 'Voided batches',
        ];
        $vouchersActiveFilters = [];
        if (filled($search)) {
            $vouchersActiveFilters[] = ['label' => 'Search: "'.$search.'"', 'clear' => "\$set('search', '')"];
        }
        if (filled($shop)) {
            $vouchersActiveFilters[] = ['label' => 'Shop: '.($shops->firstWhere('id', (int) $shop)->name ?? $shop), 'clear' => "\$set('shop', '')"];
        }
        if (filled($status)) {
            $vouchersActiveFilters[] = ['label' => 'Batch: '.($voucherStatusLabels[$status] ?? $status), 'clear' => "\$set('status', '')"];
        }
        if (filled($sold_from)) {
            $vouchersActiveFilters[] = ['label' => 'Sold from: '.$sold_from, 'clear' => "\$set('sold_from', '')"];
        }
        if (filled($sold_to)) {
            $vouchersActiveFilters[] = ['label' => 'Sold to: '.$sold_to, 'clear' => "\$set('sold_to', '')"];
        }
        if (filled($used_from)) {
            $vouchersActiveFilters[] = ['label' => 'Used from: '.$used_from, 'clear' => "\$set('used_from', '')"];
        }
        if (filled($used_to)) {
            $vouchersActiveFilters[] = ['label' => 'Used to: '.$used_to, 'clear' => "\$set('used_to', '')"];
        }
    ?>

    <x-admin.filter-bar modal-name="filters-vouchers" :active="$vouchersActiveFilters">
        <div class="sm:col-span-2">
            <flux:input wire:model.live.debounce.350ms="search" icon="magnifying-glass" placeholder="{{ __('Search batch, shop, package, prefix') }}" />
        </div>

        <flux:select wire:model.live="shop">
            <flux:select.option value="">{{ __('All shops') }}</flux:select.option>
            @foreach ($shops as $shopOption)
                <flux:select.option value="{{ $shopOption->id }}">{{ $shopOption->name }}</flux:select.option>
            @endforeach
        </flux:select>

        <flux:select wire:model.live="status">
            <flux:select.option value="">{{ __('All batches') }}</flux:select.option>
            <flux:select.option value="active">{{ __('Active batches') }}</flux:select.option>
            <flux:select.option value="exhausted">{{ __('Fully used') }}</flux:select.option>
            <flux:select.option value="unused">{{ __('Has unused codes') }}</flux:select.option>
            <flux:select.option value="awaiting_redemption">{{ __('Has unclaimed purchases') }}</flux:select.option>
            <flux:select.option value="sold">{{ __('Sold not redeemed') }}</flux:select.option>
            <flux:select.option value="used">{{ __('Has used codes') }}</flux:select.option>
            <flux:select.option value="void">{{ __('Voided batches') }}</flux:select.option>
            <flux:select.option value="archived">{{ __('Archived (deleted)') }}</flux:select.option>
        </flux:select>

        <flux:field>
            <flux:label>{{ __('Sold from') }}</flux:label>
            <flux:input type="date" wire:model.live="sold_from" />
        </flux:field>

        <flux:field>
            <flux:label>{{ __('Sold to') }}</flux:label>
            <flux:input type="date" wire:model.live="sold_to" />
        </flux:field>

        <flux:field>
            <flux:label>{{ __('Used from') }}</flux:label>
            <flux:input type="date" wire:model.live="used_from" />
        </flux:field>

        <flux:field>
            <flux:label>{{ __('Used to') }}</flux:label>
            <flux:input type="date" wire:model.live="used_to" />
        </flux:field>

        <flux:button type="button" variant="outline" icon="x-mark" class="w-full sm:col-span-2" wire:click="clearFilters" x-on:click="$flux.modal('filters-vouchers').close()" wire:loading.attr="disabled" wire:target="clearFilters,search,status,shop,used_from,used_to,sold_from,sold_to">
            {{ __('Reset') }}
        </flux:button>
    </x-admin.filter-bar>

    <div wire:loading.flex wire:target="search,status,shop,used_from,used_to,sold_from,sold_to,clearFilters,filterBy,save" class="mb-4 hidden rounded-md border border-sky-200 bg-sky-50 px-4 py-3 text-sm text-sky-800">
        {{ __('Updating vouchers...') }}
    </div>

    <div wire:loading.flex wire:target="inspect" class="mb-4 hidden rounded-md border border-sky-200 bg-sky-50 px-4 py-3 text-sm text-sky-800">
        {{ __('Loading voucher batch...') }}
    </div>

    <div class="overflow-x-auto overflow-y-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 shadow-sm">
        <table class="min-w-[1120px] w-full text-left text-sm">
            <thead class="border-b border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 text-zinc-500 dark:text-zinc-400">
                <tr>
                    <x-admin.sortable-th column="name" :sort-by="$sortBy" :sort-direction="$sortDirection">{{ __('Batch') }}</x-admin.sortable-th>
                    <th class="px-4 py-3 font-medium">{{ __('Shop') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('Package') }}</th>
                    <x-admin.sortable-th column="vouchers_count" :sort-by="$sortBy" :sort-direction="$sortDirection" align="right">{{ __('Codes') }}</x-admin.sortable-th>
                    <x-admin.sortable-th column="sold_vouchers_count" :sort-by="$sortBy" :sort-direction="$sortDirection" align="right">{{ __('Sold') }}</x-admin.sortable-th>
                    <x-admin.sortable-th column="used_vouchers_count" :sort-by="$sortBy" :sort-direction="$sortDirection" align="right">{{ __('Used') }}</x-admin.sortable-th>
                    <x-admin.sortable-th column="unused_vouchers_count" :sort-by="$sortBy" :sort-direction="$sortDirection" align="right">{{ __('Unused') }}</x-admin.sortable-th>
                    <x-admin.sortable-th column="void_vouchers_count" :sort-by="$sortBy" :sort-direction="$sortDirection" align="right">{{ __('Voided') }}</x-admin.sortable-th>
                    <th class="px-4 py-3 text-right font-medium">{{ __('Actions') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                @forelse ($batches as $batch)
                    <tr wire:key="voucher-batch-{{ $batch->id }}">
                        <td class="px-4 py-3">
                            <p class="font-medium">{{ $batch->name }}</p>
                            <p class="mt-1 font-mono text-xs text-zinc-500 dark:text-zinc-400">{{ $batch->prefix ? $batch->prefix.'-' : 'No prefix' }}{{ $batch->code_length }} chars</p>
                            @if ($batch->archived_at)
                                <p class="mt-1 text-xs text-amber-600 dark:text-amber-400">
                                    Archived {{ $batch->archived_at->diffForHumans() }} &mdash;
                                    deletes {{ $batch->archived_at->copy()->addDays($archiveRetentionDays ?? 30)->diffForHumans() }}
                                </p>
                            @endif
                        </td>
                        <td class="px-4 py-3">
                            <p>{{ $batch->shop?->name ?? 'Deleted shop' }}</p>
                            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $batch->shop?->tenant?->company_name }}</p>
                        </td>
                        <td class="px-4 py-3">
                            <p>{{ $batch->package?->name ?? 'Deleted package' }}</p>
                            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $batch->package?->speed_limit_profile }} / {{ $batch->package?->limit_uptime_seconds ? round($batch->package->limit_uptime_seconds / 86400, 1).' days' : 'No time' }}</p>
                        </td>
                        <td class="px-4 py-3 text-right">{{ number_format($batch->vouchers_count) }}</td>
                        <td class="px-4 py-3 text-right">{{ number_format($batch->sold_vouchers_count) }}</td>
                        <td class="px-4 py-3 text-right">{{ number_format($batch->used_vouchers_count) }}</td>
                        <td class="px-4 py-3 text-right">{{ number_format($batch->unused_vouchers_count) }}</td>
                        <td class="px-4 py-3 text-right">{{ number_format($batch->void_vouchers_count) }}</td>
                        <td class="px-4 py-3">
                            <div class="flex justify-end gap-2">
                                <flux:button type="button" wire:click="inspect({{ $batch->id }})" wire:loading.attr="disabled" wire:target="inspect({{ $batch->id }})" variant="outline" size="sm" icon="magnifying-glass">
                                    {{ __('Inspect') }}
                                </flux:button>
                                <flux:dropdown>
                                    <flux:button type="button" variant="outline" size="sm" icon="ellipsis-vertical" aria-label="{{ __('More actions') }}" />
                                    <flux:menu>
                                        <flux:menu.item href="{{ route('admin.voucher-batches.print', $batch) }}" target="_blank" icon="printer">{{ __('Print') }}</flux:menu.item>
                                        <flux:menu.item href="{{ route('admin.voucher-batches.print', ['voucherBatch' => $batch, 'layout' => 'compact', 'status' => 'unused']) }}" target="_blank" icon="squares-2x2">{{ __('Compact') }}</flux:menu.item>
                                        @if ($batch->archived_at)
                                            <flux:menu.item wire:click="confirmRestore({{ $batch->id }})" icon="arrow-uturn-left">{{ __('Restore') }}</flux:menu.item>
                                        @elseif ($batch->vouchers_count > 0 && $batch->unused_vouchers_count === 0 && $batch->sold_vouchers_count === 0)
                                            {{-- Mirrors VoucherBatch::isExhausted() exactly, computed from the
                                                 counts this query already eager-loads via withCount() above --
                                                 calling the model method here would re-query per row. --}}
                                            <flux:menu.item wire:click="confirmArchive({{ $batch->id }})" icon="archive-box-x-mark" variant="danger">{{ __('Delete (archive)') }}</flux:menu.item>
                                        @endif
                                    </flux:menu>
                                </flux:dropdown>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="9" class="px-4 py-10 text-center">
                            <p class="font-medium">{{ __('No voucher batches found.') }}</p>
                            <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Generate prepaid voucher codes for walk-in hotspot customers.') }}</p>
                            <flux:button type="button" variant="primary" icon="plus" class="mt-4" wire:click="create">{{ __('Generate Vouchers') }}</flux:button>
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-4">{{ $batches->links() }}</div>

    <section class="mt-6 grid gap-4 xl:grid-cols-3">
        @foreach ([
            ['title' => __('Sales by Shop'), 'rows' => $salesBreakdown['shops']],
            ['title' => __('Sales by Package'), 'rows' => $salesBreakdown['packages']],
            ['title' => __('Sales by Staff'), 'rows' => $salesBreakdown['staff']],
        ] as $panel)
            <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 shadow-sm">
                <div class="border-b border-zinc-100 dark:border-zinc-800 px-4 py-3">
                    <h2 class="text-sm font-semibold">{{ $panel['title'] }}</h2>
                    <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $sold_from || $sold_to ? __('Based on the recorded voucher sale date range.') : __('Based on recorded voucher sale dates.') }}</p>
                </div>
                <div class="overflow-x-auto">
                    <table class="min-w-full text-left text-sm">
                        <thead class="bg-zinc-50 dark:bg-zinc-800 text-xs text-zinc-500 dark:text-zinc-400">
                            <tr>
                                <th class="px-4 py-3 font-medium">{{ __('Name') }}</th>
                                <th class="px-4 py-3 text-right font-medium">{{ __('Sales') }}</th>
                                <th class="px-4 py-3 text-right font-medium">{{ __('Amount') }}</th>
                                <th class="px-4 py-3 text-right font-medium">{{ __('Share') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                            @forelse ($panel['rows'] as $row)
                                <tr>
                                    <td class="px-4 py-3 font-medium">{{ $row['label'] }}</td>
                                    <td class="px-4 py-3 text-right">{{ number_format($row['count']) }}</td>
                                    <td class="px-4 py-3 text-right">NGN {{ number_format($row['amount'], 2) }}</td>
                                    <td class="px-4 py-3 text-right">{{ $row['share'] }}%</td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="4" class="px-4 py-8 text-center text-sm text-zinc-500 dark:text-zinc-400">{{ __('No voucher sales in this range.') }}</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        @endforeach
    </section>

    <flux:modal wire:model.self="showGenerateModal" class="md:w-3xl" :dismissible="true" variant="flyout">
        <form wire:submit="save" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Generate Vouchers') }}</flux:heading>
                <flux:text class="mt-2">{{ __('Create one-time prepaid hotspot codes from an active hotspot package.') }}</flux:text>
            </div>

            <div class="grid gap-5 md:grid-cols-2">
                <flux:field class="md:col-span-2">
                    <flux:label>{{ __('Shop') }}</flux:label>
                    <flux:select wire:model.live="shop_id" required>
                        <option value="">{{ __('Select shop') }}</option>
                        @foreach ($shops as $shop)
                            <option value="{{ $shop->id }}">{{ $shop->name }} / {{ $shop->tenant->company_name }}</option>
                        @endforeach
                    </flux:select>
                    <flux:error name="shop_id" />
                </flux:field>

                <flux:field class="md:col-span-2">
                    <flux:label>{{ __('Hotspot package') }}</flux:label>
                    <flux:select wire:model="package_id" required>
                        <option value="">{{ __('Select package') }}</option>
                        @foreach ($packages as $package)
                            <option value="{{ $package->id }}">{{ $package->name }} / {{ $package->speed_limit_profile }} / {{ $package->currency }} {{ number_format($package->price, 0) }}</option>
                        @endforeach
                    </flux:select>
                    <flux:description>{{ __('Voucher time, bandwidth, and total transfer come from this package.') }}</flux:description>
                    <flux:error name="package_id" />
                </flux:field>

                <flux:field class="md:col-span-2">
                    <flux:label>{{ __('Batch name') }}</flux:label>
                    <flux:input wire:model.blur="name" icon="ticket" placeholder="{{ __('Weekend 1 day vouchers') }}" required />
                    <flux:error name="name" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Quantity') }}</flux:label>
                    <flux:input type="number" min="1" max="500" wire:model.blur="quantity" required />
                    <flux:description>{{ __('Generate up to 500 codes per batch.') }}</flux:description>
                    <flux:error name="quantity" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Code length') }}</flux:label>
                    <flux:input type="number" min="6" max="16" wire:model.blur="code_length" required />
                    <flux:description>{{ __('Longer codes are harder to guess.') }}</flux:description>
                    <flux:error name="code_length" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Prefix') }}</flux:label>
                    <flux:input wire:model.blur="prefix" icon="hashtag" placeholder="{{ __('MMS') }}" />
                    <flux:description>{{ __('Optional. Example: MMS-7K2P9Q.') }}</flux:description>
                    <flux:error name="prefix" />
                </flux:field>

                <details class="rounded-lg border border-zinc-200 px-3 py-2 dark:border-zinc-700 md:col-span-2" {{ $character_set !== \App\Services\VoucherManagementService::DEFAULT_CHARACTER_SET ? 'open' : '' }}>
                    <summary class="cursor-pointer text-sm font-medium">{{ __('Advanced') }}</summary>
                    <div class="mt-3">
                        <flux:field>
                            <flux:label>{{ __('Characters') }}</flux:label>
                            <flux:select wire:model="character_set">
                                @foreach (\App\Services\VoucherManagementService::characterSetOptions() as $key => $label)
                                    <flux:select.option value="{{ $key }}">{{ $label }}</flux:select.option>
                                @endforeach
                            </flux:select>
                            <flux:description>{{ __('Your choice is remembered for the next batch.') }}</flux:description>
                            <flux:error name="character_set" />
                        </flux:field>
                    </div>
                </details>

                <flux:field>
                    <flux:label>{{ __('Notes') }}</flux:label>
                    <flux:textarea wire:model.blur="notes" rows="3" placeholder="{{ __('Sold at front desk, printed 10 per page...') }}" />
                    <flux:error name="notes" />
                </flux:field>
            </div>

            <div class="flex justify-end gap-3">
                <flux:button type="button" variant="ghost" wire:click="$set('showGenerateModal', false)">{{ __('Cancel') }}</flux:button>
                <flux:button type="submit" variant="primary" icon="ticket" wire:loading.attr="disabled" wire:target="save">
                    <span wire:loading.remove wire:target="save">{{ __('Generate') }}</span>
                    <span wire:loading wire:target="save">{{ __('Generating...') }}</span>
                </flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal wire:model.self="showInspectModal" class="md:w-5xl" :dismissible="true" variant="flyout">
        @if ($selectedBatch)
            <div class="space-y-6">
                <div class="flex flex-col justify-between gap-3 md:flex-row md:items-start">
                    <div>
                        <flux:heading level="2" size="lg">{{ __('Voucher Batch') }}</flux:heading>
                        <flux:text class="mt-2 text-sm text-zinc-500 dark:text-zinc-400">
                            {{ $selectedBatch->name }} / {{ $selectedBatch->shop?->name ?? 'Deleted shop' }}
                        </flux:text>
                    </div>

                    <div class="flex flex-wrap gap-2">
                        <flux:button href="{{ route('admin.voucher-batches.export', $selectedBatch) }}" target="_blank" variant="outline" icon="arrow-down-tray">
                            {{ __('Export batch') }}
                        </flux:button>
                        <flux:button href="{{ route('admin.voucher-batches.print', ['voucherBatch' => $selectedBatch, 'status' => 'unused', 'layout' => 'compact']) }}" target="_blank" variant="outline" icon="printer">
                            {{ __('Print unused') }}
                        </flux:button>
                        @if ($selectedBatch->unused_vouchers_count > 0)
                            <flux:button type="button" variant="danger" icon="shield-exclamation" wire:click="confirmVoid({{ $selectedBatch->id }})" wire:loading.attr="disabled" wire:target="confirmVoid({{ $selectedBatch->id }})">
                                {{ __('Void unused') }}
                            </flux:button>
                        @endif
                        <flux:button type="button" variant="ghost" wire:click="closeInspect">{{ __('Close') }}</flux:button>
                    </div>
                </div>

                <section class="grid gap-3 md:grid-cols-4">
                    @foreach ([
                        ['label' => __('Generated'), 'value' => $selectedBatch->vouchers_count],
                        ['label' => __('Unused'), 'value' => $selectedBatch->unused_vouchers_count],
                        ['label' => __('Sold'), 'value' => $selectedBatch->sold_vouchers_count],
                        ['label' => __('Used'), 'value' => $selectedBatch->used_vouchers_count],
                        ['label' => __('Voided'), 'value' => $selectedBatch->void_vouchers_count],
                        ['label' => __('Use rate'), 'value' => $selectedBatch->vouchers_count > 0 ? round(($selectedBatch->used_vouchers_count / $selectedBatch->vouchers_count) * 100, 1).'%' : '0%'],
                    ] as $stat)
                        <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4">
                            <p class="text-xs font-medium uppercase text-zinc-500 dark:text-zinc-400">{{ $stat['label'] }}</p>
                            <p class="mt-2 text-xl font-semibold">{{ is_numeric($stat['value']) ? number_format($stat['value']) : $stat['value'] }}</p>
                        </div>
                    @endforeach
                </section>

                <section class="grid gap-3 rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-4 text-sm md:grid-cols-2">
                    <div>
                        <p class="text-xs font-medium uppercase text-zinc-500 dark:text-zinc-400">{{ __('Package') }}</p>
                        <p class="mt-1 font-medium">{{ $selectedBatch->package?->name ?? 'Deleted package' }}</p>
                        <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $selectedBatch->package?->speed_limit_profile ?: 'No bandwidth profile' }}</p>
                    </div>
                    <div>
                        <p class="text-xs font-medium uppercase text-zinc-500 dark:text-zinc-400">{{ __('Validity') }}</p>
                        <p class="mt-1 font-medium">{{ $selectedBatch->package?->limit_uptime_seconds ? round($selectedBatch->package->limit_uptime_seconds / 3600, 1).' hours' : 'No time limit' }}</p>
                        <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">Transfer {{ $selectedBatch->package?->data_limit_bytes ? number_format($selectedBatch->package->data_limit_bytes).' bytes' : 'Unlimited' }}</p>
                    </div>
                    <div>
                        <p class="text-xs font-medium uppercase text-zinc-500 dark:text-zinc-400">{{ __('Prefix') }}</p>
                        <p class="mt-1 font-mono text-xs">{{ $selectedBatch->prefix ? $selectedBatch->prefix.'-' : 'None' }}{{ $selectedBatch->code_length }} chars</p>
                    </div>
                    <div>
                        <p class="text-xs font-medium uppercase text-zinc-500 dark:text-zinc-400">{{ __('Created') }}</p>
                        <p class="mt-1 font-medium">{{ $selectedBatch->created_at?->displayTz()->format('M j, Y g:i A') }}</p>
                    </div>
                    @if ($selectedBatch->notes)
                        <div class="md:col-span-2">
                            <p class="text-xs font-medium uppercase text-zinc-500 dark:text-zinc-400">{{ __('Notes') }}</p>
                            <p class="mt-1 text-zinc-700 dark:text-zinc-300">{{ $selectedBatch->notes }}</p>
                        </div>
                    @endif
                </section>

                <div class="overflow-x-auto overflow-y-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900">
                    <table class="min-w-[1180px] w-full text-left text-sm">
                        <thead class="border-b border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 text-zinc-500 dark:text-zinc-400">
                            <tr>
                                <th class="px-4 py-3 font-medium">{{ __('Code') }}</th>
                                <th class="px-4 py-3 font-medium">{{ __('Status') }}</th>
                                <th class="px-4 py-3 font-medium">{{ __('Sale') }}</th>
                                <th class="px-4 py-3 font-medium">{{ __('Used by device') }}</th>
                                <th class="px-4 py-3 font-medium">{{ __('Used at') }}</th>
                                <th class="px-4 py-3 text-right font-medium">{{ __('Access expires') }}</th>
                                <th class="px-4 py-3 text-right font-medium">{{ __('Action') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                            @forelse ($selectedBatch->vouchers as $voucher)
                                <tr wire:key="voucher-detail-{{ $voucher->id }}">
                                    <td class="px-4 py-3">
                                        <p class="font-mono text-xs font-semibold">{{ $voucher->code }}</p>
                                    </td>
                                    <td class="px-4 py-3">
                                        <flux:badge :color="$voucher->status === 'unused' ? 'green' : ($voucher->status === 'sold' ? 'amber' : ($voucher->status === 'void' ? 'red' : 'zinc'))">
                                            {{ ucfirst($voucher->status) }}
                                        </flux:badge>
                                    </td>
                                    <td class="px-4 py-3">
                                        @if ($voucher->sold_at)
                                            <p class="font-medium">{{ $voucher->package?->currency ?? 'NGN' }} {{ number_format((float) $voucher->sale_amount, 2) }}</p>
                                            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $voucher->sold_at->displayTz()->format('M j, Y g:i A') }}</p>
                                            @if ($voucher->sale_reference)
                                                <p class="mt-1 font-mono text-xs text-zinc-500 dark:text-zinc-400">{{ $voucher->sale_reference }}</p>
                                            @endif
                                        @else
                                            <span class="text-zinc-400 dark:text-zinc-500">{{ __('Not sold') }}</span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3">
                                        <p class="font-mono text-xs">{{ $voucher->used_mac_address ?: '-' }}</p>
                                    </td>
                                    <td class="px-4 py-3">
                                        {{ $voucher->used_at?->displayTz()->format('M j, Y g:i A') ?? '-' }}
                                    </td>
                                    <td class="px-4 py-3 text-right">
                                        {{ $voucher->subscription?->expires_at?->displayTz()->format('M j, Y g:i A') ?? '-' }}
                                    </td>
                                    <td class="px-4 py-3 text-right">
                                        @if ($voucher->status === 'unused')
                                            <flux:button type="button" size="sm" variant="outline" icon="banknotes" wire:click="confirmSale({{ $voucher->id }})" wire:loading.attr="disabled" wire:target="confirmSale({{ $voucher->id }})">
                                                {{ __('Mark sold') }}
                                            </flux:button>
                                        @elseif ($voucher->status === 'sold')
                                            <flux:button type="button" size="sm" variant="outline" icon="arrow-uturn-left" wire:click="confirmReverseSale({{ $voucher->id }})" wire:loading.attr="disabled" wire:target="confirmReverseSale({{ $voucher->id }})">
                                                {{ __('Reverse sale') }}
                                            </flux:button>
                                        @else
                                            <span class="text-xs text-zinc-400 dark:text-zinc-500">-</span>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="7" class="px-4 py-8 text-center text-zinc-500 dark:text-zinc-400">{{ __('No voucher codes found in this batch.') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        @endif
    </flux:modal>

    <flux:modal wire:model.self="showSaleModal" class="md:w-xl" :dismissible="true">
        <form wire:submit="markSold" class="space-y-5">
            <div>
                <flux:heading size="lg">{{ __('Mark Voucher Sold') }}</flux:heading>
                <flux:text class="mt-2 text-sm text-zinc-500 dark:text-zinc-400">
                    {{ __('Record a front-desk or cash sale before the customer redeems the voucher.') }}
                </flux:text>
            </div>

            <flux:error name="sale_voucher_id" />

            <div class="grid gap-4">
                <flux:field>
                    <flux:label>{{ __('Sale amount') }}</flux:label>
                    <flux:input type="number" min="0" step="0.01" wire:model.blur="sale_amount" icon="banknotes" required />
                    <flux:error name="sale_amount" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Reference') }}</flux:label>
                    <flux:input wire:model.blur="sale_reference" icon="hashtag" placeholder="{{ __('Receipt number, POS ref, cashier note') }}" />
                    <flux:error name="sale_reference" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Notes') }}</flux:label>
                    <flux:textarea wire:model.blur="sale_notes" rows="3" placeholder="{{ __('Optional sale note') }}" />
                    <flux:error name="sale_notes" />
                </flux:field>
            </div>

            <div class="flex justify-end gap-3">
                <flux:button type="button" variant="ghost" wire:click="$set('showSaleModal', false)">{{ __('Cancel') }}</flux:button>
                <flux:button type="submit" variant="primary" icon="banknotes" wire:loading.attr="disabled" wire:target="markSold">
                    <span wire:loading.remove wire:target="markSold">{{ __('Mark sold') }}</span>
                    <span wire:loading wire:target="markSold">{{ __('Saving...') }}</span>
                </flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal wire:model.self="showReverseSaleModal" class="md:w-lg" :dismissible="false">
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">{{ __('Reverse Voucher Sale?') }}</flux:heading>
                <flux:text class="mt-2 text-sm text-zinc-500 dark:text-zinc-400">
                    {{ __('This clears the recorded sale amount, reference, notes, and cashier from the voucher, then returns it to unused stock.') }}
                </flux:text>
            </div>

            <flux:error name="reverse_sale_voucher_id" />

            <div class="rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
                {{ __('Use this only for a mistaken sale entry or a customer refund before the voucher is redeemed.') }}
            </div>

            <div class="flex justify-end gap-3">
                <flux:button type="button" variant="ghost" wire:click="$set('showReverseSaleModal', false)">{{ __('Cancel') }}</flux:button>
                <flux:button type="button" variant="danger" icon="arrow-uturn-left" wire:click="reverseSale" wire:loading.attr="disabled" wire:target="reverseSale">
                    <span wire:loading.remove wire:target="reverseSale">{{ __('Reverse sale') }}</span>
                    <span wire:loading wire:target="reverseSale">{{ __('Reversing...') }}</span>
                </flux:button>
            </div>
        </div>
    </flux:modal>

    <flux:modal wire:model.self="showVoidModal" class="md:w-lg" :dismissible="false">
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">{{ __('Void Unused Vouchers?') }}</flux:heading>
                <flux:text class="mt-2 text-sm text-zinc-500 dark:text-zinc-400">
                    {{ __('This disables every unused code in the selected batch. Already used vouchers and active customer access will not be changed.') }}
                </flux:text>
            </div>

            <div class="rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
                {{ __('Use this when printed vouchers are lost, stolen, duplicated, or no longer valid for sale.') }}
            </div>

            <div class="flex justify-end gap-3">
                <flux:button type="button" variant="ghost" wire:click="$set('showVoidModal', false)">{{ __('Cancel') }}</flux:button>
                <flux:button type="button" variant="danger" icon="shield-exclamation" wire:click="voidUnused" wire:loading.attr="disabled" wire:target="voidUnused">
                    <span wire:loading.remove wire:target="voidUnused">{{ __('Void unused vouchers') }}</span>
                    <span wire:loading wire:target="voidUnused">{{ __('Voiding...') }}</span>
                </flux:button>
            </div>
        </div>
    </flux:modal>

    {{-- 2026-12-11: the voucher batch archive lifecycle's own modals. --}}
    <flux:modal wire:model.self="showArchiveModal" class="md:w-lg" :dismissible="false">
        <div class="space-y-5">
            <div class="min-w-0">
                <flux:heading size="lg" class="break-words">Delete "{{ $archiveBatchName }}"?</flux:heading>
                <flux:text class="mt-2 text-sm text-zinc-500 dark:text-zinc-400">
                    {{ trans_choice('This batch is fully exhausted (every code used or void) -- deleting it archives it instead of removing it immediately. It will be permanently deleted after :count day unless restored first.|This batch is fully exhausted (every code used or void) -- deleting it archives it instead of removing it immediately. It will be permanently deleted after :count days unless restored first.', (int) $archiveRetentionDays) }}
                </flux:text>
            </div>

            {{--
                2026-12-14, direct follow-up: re-typing the batch's own
                (potentially long) name overflowed this box -- replaced
                with a short, fixed-length random code instead, the same
                "type what you see" pattern as a CAPTCHA. This was never a
                real security boundary (TenantAccess already gates whether
                this admin can archive this batch at all), just a speed
                bump against a misclick, so a short code serves that
                purpose just as well while never risking overflow.
            --}}
            <div class="rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-900">
                {{ __('Type the code below to confirm:') }}
                <span class="font-mono text-lg font-semibold tracking-widest">{{ $archiveChallengeCode }}</span>
            </div>

            <flux:input wire:model="archiveConfirmationCode" placeholder="{{ __('Type the code above') }}" maxlength="6" />
            <flux:error name="confirmation" />
            <flux:error name="archive" />

            <div class="flex justify-end gap-3">
                <flux:button type="button" variant="ghost" wire:click="$set('showArchiveModal', false)">{{ __('Cancel') }}</flux:button>
                <flux:button
                    type="button"
                    variant="danger"
                    icon="archive-box-x-mark"
                    wire:click="archiveBatch"
                    wire:loading.attr="disabled"
                    wire:target="archiveBatch"
                    :disabled="strtoupper($archiveConfirmationCode) !== $archiveChallengeCode"
                >
                    <span wire:loading.remove wire:target="archiveBatch">{{ __('Delete (archive)') }}</span>
                    <span wire:loading wire:target="archiveBatch">{{ __('Deleting...') }}</span>
                </flux:button>
            </div>
        </div>
    </flux:modal>

    <flux:modal wire:model.self="showRestoreModal" class="md:w-lg" :dismissible="false">
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">Restore "{{ $restoreBatchName }}"?</flux:heading>
                <flux:text class="mt-2 text-sm text-zinc-500 dark:text-zinc-400">
                    {{ __('This brings the batch back into the normal voucher list and cancels its scheduled permanent deletion.') }}
                </flux:text>
            </div>

            <div class="flex justify-end gap-3">
                <flux:button type="button" variant="ghost" wire:click="$set('showRestoreModal', false)">{{ __('Cancel') }}</flux:button>
                <flux:button type="button" variant="primary" icon="arrow-uturn-left" wire:click="restoreBatch" wire:loading.attr="disabled" wire:target="restoreBatch">
                    <span wire:loading.remove wire:target="restoreBatch">{{ __('Restore') }}</span>
                    <span wire:loading wire:target="restoreBatch">{{ __('Restoring...') }}</span>
                </flux:button>
            </div>
        </div>
    </flux:modal>

    @if ($isSuperAdmin)
        <flux:modal wire:model.self="showArchiveSettingsModal" class="md:w-md" :dismissible="true">
            <div class="space-y-5">
                <div>
                    <flux:heading size="lg">{{ __('Archive retention period') }}</flux:heading>
                    <flux:text class="mt-2 text-sm text-zinc-500 dark:text-zinc-400">
                        {{ __('How long a deleted (archived) voucher batch is kept before it\'s permanently removed, platform-wide.') }}
                    </flux:text>
                </div>

                <flux:input
                    type="number"
                    min="1"
                    max="365"
                    label="{{ __('Retention period (days)') }}"
                    wire:model="archive_retention_days"
                />
                <flux:error name="archive_retention_days" />

                <div class="flex justify-end gap-3">
                    <flux:button type="button" variant="ghost" wire:click="$set('showArchiveSettingsModal', false)">{{ __('Cancel') }}</flux:button>
                    <flux:button type="button" variant="primary" wire:click="saveArchiveSettings" wire:loading.attr="disabled" wire:target="saveArchiveSettings">
                        <span wire:loading.remove wire:target="saveArchiveSettings">{{ __('Save') }}</span>
                        <span wire:loading wire:target="saveArchiveSettings">{{ __('Saving...') }}</span>
                    </flux:button>
                </div>
            </div>
        </flux:modal>
    @endif
</div>
