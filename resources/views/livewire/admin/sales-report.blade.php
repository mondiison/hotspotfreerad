<div>
    <div class="mb-4 flex items-center justify-between gap-3">
        @if ($filters['preset'] !== 'this_month' || $shop_id || $package_id || $operator)
            <flux:button type="button" variant="ghost" size="sm" icon="arrow-path" wire:click="clearFilters">Reset to this month</flux:button>
        @else
            <span></span>
        @endif

        <flux:dropdown>
            <flux:button variant="outline" icon="arrow-down-tray" icon-trailing="chevron-down">Export</flux:button>
            <flux:menu>
                <flux:menu.item icon="document-text" href="{{ route('admin.reports.sales.export', $exportQuery) }}">CSV</flux:menu.item>
                <flux:menu.item icon="table-cells" href="{{ route('admin.reports.sales.export-excel', $exportQuery) }}">Excel (.xlsx)</flux:menu.item>
                <flux:menu.item icon="printer" href="{{ route('admin.reports.sales.export-pdf', $exportQuery) }}">PDF</flux:menu.item>
            </flux:menu>
        </flux:dropdown>
    </div>

    <section class="mb-4 flex flex-wrap gap-2">
        @foreach ($presets as $key => $presetOption)
            <flux:button
                type="button"
                wire:click="setPreset('{{ $key }}')"
                wire:loading.attr="disabled"
                wire:target="setPreset('{{ $key }}')"
                variant="{{ $filters['preset'] === $key ? 'primary' : 'outline' }}"
                size="sm"
            >
                {{ $presetOption['label'] }}
            </flux:button>
        @endforeach

        <flux:button
            type="button"
            wire:click="useCustomRange"
            variant="{{ $filters['preset'] ? 'outline' : 'primary' }}"
            size="sm"
        >
            Custom
        </flux:button>
    </section>

    <section class="grid min-w-0 gap-4 rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 [grid-template-columns:repeat(auto-fit,minmax(150px,1fr))] [&>*]:min-w-0">
        <flux:field>
            <flux:label>From</flux:label>
            <flux:input type="date" wire:model.live="from" />
            <flux:error name="from" />
        </flux:field>

        <flux:field>
            <flux:label>To</flux:label>
            <flux:input type="date" wire:model.live="to" />
            <flux:error name="to" />
        </flux:field>

        <flux:field>
            <flux:label>Group by</flux:label>
            <flux:select wire:model.live="group">
                <flux:select.option value="day">Day</flux:select.option>
                <flux:select.option value="month">Month</flux:select.option>
                <flux:select.option value="year">Year</flux:select.option>
            </flux:select>
        </flux:field>

        <flux:field>
            <flux:label>
                Shop
                @if ($shop_id)
                    <flux:button type="button" variant="ghost" size="xs" class="ml-1 -my-1" wire:click="$set('shop_id', '')">Clear</flux:button>
                @endif
            </flux:label>
            <flux:select wire:model.live="shop_id">
                <flux:select.option value="">All shops</flux:select.option>
                @foreach ($shops as $shop)
                    <flux:select.option value="{{ $shop->id }}">{{ $shop->name }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:description>Narrows income below. Expenses stay tenant-wide -- they aren't recorded per shop.</flux:description>
        </flux:field>

        <flux:field>
            <flux:label>Plan</flux:label>
            <flux:select wire:model.live="package_id">
                <flux:select.option value="">All plans</flux:select.option>
                @foreach ($packages as $packageOption)
                    <flux:select.option value="{{ $packageOption['id'] }}">{{ $packageOption['name'] }}</flux:select.option>
                @endforeach
            </flux:select>
        </flux:field>

        <flux:field>
            <flux:label>Sold by</flux:label>
            <flux:select wire:model.live="operator">
                <flux:select.option value="">Everyone</flux:select.option>
                @foreach ($operators as $operatorOption)
                    <flux:select.option value="{{ $operatorOption['value'] }}">{{ $operatorOption['label'] }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:description>Only voucher sales record who sold them; online checkouts are self-serve.</flux:description>
        </flux:field>
    </section>

    <div wire:loading.flex wire:target="from,to,group,shop_id,package_id,operator,setPreset,useCustomRange" class="mt-4 hidden rounded-md border border-sky-200 bg-sky-50 px-4 py-3 text-sm text-sky-800">
        Updating sales report...
    </div>

    {{-- 2026-12-14: one shared, auto-fitting rule replaces this page's own
         hand-tuned breakpoints -- see payments-index.blade.php's comment. --}}
    <section class="mt-6 grid gap-4 grid-cols-[repeat(auto-fit,minmax(170px,1fr))]">
        @foreach ([
            ['label' => 'Sales', 'value' => number_format($summary['sales_count']), 'hint' => 'Successful payments in range', 'icon' => 'shopping-cart', 'color' => 'blue', 'href' => route('admin.payments.index', ['status' => 'successful', 'from' => $from, 'to' => $to])],
            ['label' => 'Gross Sales', 'value' => 'NGN '.number_format($summary['revenue'], 2), 'hint' => is_null($summary['revenue_change']) ? 'Total customer payments' : (($summary['revenue_change'] >= 0 ? '+' : '').$summary['revenue_change'].'% vs previous period'), 'icon' => 'banknotes', 'color' => 'emerald', 'href' => route('admin.payments.index', ['status' => 'successful', 'from' => $from, 'to' => $to])],
            ['label' => 'Platform Commission', 'value' => 'NGN '.number_format($summary['platform_fee'], 2), 'hint' => 'Platform share from commission tenants', 'icon' => 'receipt-percent', 'color' => 'violet', 'href' => route('admin.payments.index', ['status' => 'successful', 'from' => $from, 'to' => $to])],
            ['label' => 'Tenant Net', 'value' => 'NGN '.number_format($summary['tenant_net'], 2), 'hint' => 'Amount retained by tenants', 'icon' => 'wallet', 'color' => 'teal', 'href' => route('admin.payments.index', ['status' => 'successful', 'from' => $from, 'to' => $to])],
            ['label' => 'Expenses', 'value' => 'NGN '.number_format($summary['expenses'], 2), 'hint' => 'Operating costs in range'.($shop_id ? ' (tenant-wide)' : ''), 'icon' => 'receipt-refund', 'color' => 'amber', 'href' => route('admin.expenses.index', ['from' => $from, 'to' => $to])],
            ['label' => 'Estimated Profit', 'value' => 'NGN '.number_format($summary['estimated_profit'], 2), 'hint' => 'Tenant net minus expenses', 'icon' => 'arrow-trending-up', 'color' => $summary['estimated_profit'] >= 0 ? 'emerald' : 'red', 'href' => null],
            ['label' => 'Profit Margin', 'value' => is_null($summary['profit_margin']) ? 'No sales' : $summary['profit_margin'].'%', 'hint' => 'Profit divided by tenant net', 'icon' => 'chart-pie', 'color' => 'indigo', 'href' => null],
            ['label' => 'Average Sale', 'value' => 'NGN '.number_format($summary['average_sale'], 2), 'hint' => 'Gross sales divided by sales', 'icon' => 'calculator', 'color' => 'zinc', 'href' => null],
            ['label' => 'Periods', 'value' => number_format($summary['period_count']), 'hint' => 'Grouped rows below', 'icon' => 'calendar-days', 'color' => 'zinc', 'href' => null],
        ] as $stat)
            @php
                $statColors = [
                    'blue' => 'bg-blue-50 text-blue-600 dark:bg-blue-900/30 dark:text-blue-400',
                    'emerald' => 'bg-emerald-50 text-emerald-600 dark:bg-emerald-900/30 dark:text-emerald-400',
                    'violet' => 'bg-violet-50 text-violet-600 dark:bg-violet-900/30 dark:text-violet-400',
                    'teal' => 'bg-teal-50 text-teal-600 dark:bg-teal-900/30 dark:text-teal-400',
                    'amber' => 'bg-amber-50 text-amber-600 dark:bg-amber-900/30 dark:text-amber-400',
                    'indigo' => 'bg-indigo-50 text-indigo-600 dark:bg-indigo-900/30 dark:text-indigo-400',
                    'red' => 'bg-red-50 text-red-600 dark:bg-red-900/30 dark:text-red-400',
                    'zinc' => 'bg-zinc-100 text-zinc-600 dark:bg-zinc-800 dark:text-zinc-400',
                ];
            @endphp
            @if ($stat['href'])
                <a href="{{ $stat['href'] }}" wire:navigate class="block rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 shadow-sm transition hover:border-zinc-400 dark:hover:border-zinc-500">
                    <span class="inline-flex size-9 items-center justify-center rounded-full {{ $statColors[$stat['color']] }}">
                        <flux:icon :icon="$stat['icon']" variant="micro" class="size-5" />
                    </span>
                    <p class="mt-3 text-sm font-medium text-zinc-500 dark:text-zinc-400">{{ $stat['label'] }}</p>
                    <p class="mt-1 text-2xl font-semibold">{{ $stat['value'] }}</p>
                    <p class="mt-2 text-xs leading-5 text-zinc-500 dark:text-zinc-400">{{ $stat['hint'] }}</p>
                </a>
            @else
                <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 shadow-sm">
                    <span class="inline-flex size-9 items-center justify-center rounded-full {{ $statColors[$stat['color']] }}">
                        <flux:icon :icon="$stat['icon']" variant="micro" class="size-5" />
                    </span>
                    <p class="mt-3 text-sm font-medium text-zinc-500 dark:text-zinc-400">{{ $stat['label'] }}</p>
                    <p class="mt-1 text-2xl font-semibold">{{ $stat['value'] }}</p>
                    <p class="mt-2 text-xs leading-5 text-zinc-500 dark:text-zinc-400">{{ $stat['hint'] }}</p>
                </div>
            @endif
        @endforeach
    </section>

    @include('livewire.admin.partials.sales-report-charts')

    <section class="mt-6 grid gap-6 xl:grid-cols-[1.2fr_0.8fr]">
        <div class="overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 shadow-sm">
            <div class="border-b border-zinc-200 dark:border-zinc-700 p-5">
                <h2 class="text-base font-semibold">Sales by {{ ucfirst($filters['group']) }}</h2>
                <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">Only successful payments are counted.</p>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full min-w-[980px] text-left text-sm">
                    <thead class="border-b border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 text-zinc-500 dark:text-zinc-400">
                        <tr>
                            <th class="px-4 py-3 font-medium">Period</th>
                            <th class="px-4 py-3 text-right font-medium">Sales</th>
                            <th class="px-4 py-3 text-right font-medium">Average</th>
                            <th class="px-4 py-3 text-right font-medium">Gross</th>
                            <th class="px-4 py-3 text-right font-medium">Commission</th>
                            <th class="px-4 py-3 text-right font-medium">Tenant Net</th>
                            <th class="px-4 py-3 text-right font-medium">Expenses</th>
                            <th class="px-4 py-3 text-right font-medium">Profit</th>
                            <th class="px-4 py-3 text-right font-medium">Margin</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                        @forelse ($rows as $row)
                            <tr>
                                <td class="px-4 py-3 font-medium">{{ $row['period'] }}</td>
                                <td class="px-4 py-3 text-right">{{ number_format($row['sales_count']) }}</td>
                                <td class="px-4 py-3 text-right">NGN {{ number_format($row['average_sale'], 2) }}</td>
                                <td class="px-4 py-3 text-right font-semibold">NGN {{ number_format($row['revenue'], 2) }}</td>
                                <td class="px-4 py-3 text-right">NGN {{ number_format($row['platform_fee'], 2) }}</td>
                                <td class="px-4 py-3 text-right">NGN {{ number_format($row['tenant_net'], 2) }}</td>
                                <td class="px-4 py-3 text-right">NGN {{ number_format($row['expenses'], 2) }}</td>
                                <td class="px-4 py-3 text-right font-semibold">NGN {{ number_format($row['estimated_profit'], 2) }}</td>
                                <td class="px-4 py-3 text-right">{{ is_null($row['profit_margin']) ? 'No sales' : $row['profit_margin'].'%' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="9" class="px-4 py-8 text-center text-zinc-500 dark:text-zinc-400">No successful sales in this range.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <div class="grid gap-6">
            <div class="overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 shadow-sm">
                <div class="border-b border-zinc-200 dark:border-zinc-700 p-5">
                    <h2 class="text-base font-semibold">Sales by Shop</h2>
                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">Best performing hotspot locations in the selected range.</p>
                </div>

                <div class="overflow-x-auto overflow-y-hidden">
                <table class="min-w-[720px] w-full text-left text-sm">
                    <thead class="border-b border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 text-zinc-500 dark:text-zinc-400">
                        <tr>
                            <th class="px-4 py-3 font-medium">Shop</th>
                            <th class="px-4 py-3 text-right font-medium">Sales</th>
                            <th class="px-4 py-3 text-right font-medium">Gross</th>
                            <th class="px-4 py-3 text-right font-medium">Share</th>
                            <th class="px-4 py-3 text-right font-medium">Commission</th>
                            <th class="px-4 py-3 text-right font-medium">Tenant Net</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                        @forelse ($shopRows as $row)
                            <tr>
                                <td class="px-4 py-3 font-medium">{{ $row['shop'] }}</td>
                                <td class="px-4 py-3 text-right">{{ number_format($row['sales_count']) }}</td>
                                <td class="px-4 py-3 text-right font-semibold">NGN {{ number_format($row['revenue'], 2) }}</td>
                                <td class="px-4 py-3 text-right">
                                    <div class="ml-auto flex w-28 flex-col items-end gap-1">
                                        <span>{{ is_null($row['share']) ? 'No sales' : $row['share'].'%' }}</span>
                                        <span class="block h-1.5 w-full overflow-hidden rounded-full bg-zinc-100 dark:bg-zinc-800">
                                            <span class="block h-full rounded-full bg-zinc-950 dark:bg-zinc-100" style="width: {{ $row['share'] ?? 0 }}%"></span>
                                        </span>
                                    </div>
                                </td>
                                <td class="px-4 py-3 text-right">NGN {{ number_format($row['platform_fee'], 2) }}</td>
                                <td class="px-4 py-3 text-right">NGN {{ number_format($row['tenant_net'], 2) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="px-4 py-8 text-center text-zinc-500 dark:text-zinc-400">No shop sales in this range.</td></tr>
                        @endforelse
                    </tbody>
                </table>
                </div>
            </div>

            <div class="overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 shadow-sm">
                <div class="border-b border-zinc-200 dark:border-zinc-700 p-5">
                    <h2 class="text-base font-semibold">Sales by Package</h2>
                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">Best-selling data plans in the selected range.</p>
                </div>

                <div class="overflow-x-auto">
                    <table class="w-full min-w-[760px] text-left text-sm">
                        <thead class="border-b border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 text-zinc-500 dark:text-zinc-400">
                            <tr>
                                <th class="px-4 py-3 font-medium">Package</th>
                                <th class="px-4 py-3 font-medium">Shop</th>
                                <th class="px-4 py-3 text-right font-medium">Sales</th>
                                <th class="px-4 py-3 text-right font-medium">Average</th>
                                <th class="px-4 py-3 text-right font-medium">Gross</th>
                                <th class="px-4 py-3 text-right font-medium">Share</th>
                                <th class="px-4 py-3 text-right font-medium">Tenant Net</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                            @forelse ($packageRows as $row)
                                <tr>
                                    <td class="px-4 py-3 font-medium">{{ $row['package'] }}</td>
                                    <td class="px-4 py-3 text-zinc-600 dark:text-zinc-400">{{ $row['shop'] }}</td>
                                    <td class="px-4 py-3 text-right">{{ number_format($row['sales_count']) }}</td>
                                    <td class="px-4 py-3 text-right">NGN {{ number_format($row['average_sale'], 2) }}</td>
                                    <td class="px-4 py-3 text-right font-semibold">NGN {{ number_format($row['revenue'], 2) }}</td>
                                    <td class="px-4 py-3 text-right">
                                        <div class="ml-auto flex w-24 flex-col items-end gap-1">
                                            <span>{{ is_null($row['share']) ? 'No sales' : $row['share'].'%' }}</span>
                                            <span class="block h-1.5 w-full overflow-hidden rounded-full bg-zinc-100 dark:bg-zinc-800">
                                                <span class="block h-full rounded-full bg-emerald-600" style="width: {{ $row['share'] ?? 0 }}%"></span>
                                            </span>
                                        </div>
                                    </td>
                                    <td class="px-4 py-3 text-right">NGN {{ number_format($row['tenant_net'], 2) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="7" class="px-4 py-8 text-center text-zinc-500 dark:text-zinc-400">No package sales in this range.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 shadow-sm">
                <div class="border-b border-zinc-200 dark:border-zinc-700 p-5">
                    <h2 class="text-base font-semibold">Expenses by Category</h2>
                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                        Costs recorded in the selected report range.
                        @if ($filters['shop_id'])
                            <span class="text-amber-700 dark:text-amber-400">Tenant-wide -- not specific to the selected shop.</span>
                        @endif
                    </p>
                </div>

                <div class="overflow-x-auto overflow-y-hidden">
                <table class="min-w-[720px] w-full text-left text-sm">
                    <thead class="border-b border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 text-zinc-500 dark:text-zinc-400">
                        <tr>
                            <th class="px-4 py-3 font-medium">Category</th>
                            <th class="px-4 py-3 text-right font-medium">Count</th>
                            <th class="px-4 py-3 text-right font-medium">Amount</th>
                            <th class="px-4 py-3 text-right font-medium">Budget</th>
                            <th class="px-4 py-3 text-right font-medium">Variance</th>
                            <th class="px-4 py-3 text-right font-medium">Usage</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                        @forelse ($expenseRows as $row)
                            <tr>
                                <td class="px-4 py-3 font-medium">{{ $row['category'] }}</td>
                                <td class="px-4 py-3 text-right">{{ number_format($row['count']) }}</td>
                                <td class="px-4 py-3 text-right font-semibold">NGN {{ number_format($row['amount'], 2) }}</td>
                                <td class="px-4 py-3 text-right">
                                    {{ is_null($row['budget']) ? 'No budget' : 'NGN '.number_format($row['budget'], 2) }}
                                </td>
                                <td class="px-4 py-3 text-right {{ ! is_null($row['variance']) && $row['variance'] < 0 ? 'font-semibold text-red-700' : 'text-zinc-700 dark:text-zinc-300' }}">
                                    {{ is_null($row['variance']) ? 'No budget' : 'NGN '.number_format($row['variance'], 2) }}
                                </td>
                                <td class="px-4 py-3 text-right">
                                    @if (is_null($row['usage']))
                                        <span class="text-zinc-500 dark:text-zinc-400">No budget</span>
                                    @else
                                        <span class="{{ $row['usage'] > 100 ? 'font-semibold text-red-700' : 'text-zinc-700 dark:text-zinc-300' }}">{{ $row['usage'] }}%</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="px-4 py-8 text-center text-zinc-500 dark:text-zinc-400">No expenses in this range.</td></tr>
                        @endforelse
                    </tbody>
                </table>
                </div>
            </div>
        </div>
    </section>
</div>
