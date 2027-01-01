{{--
    Sales report charts (2026-12-18, Phase 1 reports). Hand-rolled SVG/CSS,
    no chart library: a revenue-over-time bar chart, a sales-by-plan donut
    (top 5 plans + "Other"), and channel/operator bars. Every chart is paired
    with visible labels and values, so nothing is colour- or hover-only.
    Categorical colours are assigned in a fixed order by rank, with "Other"
    always neutral grey.
--}}
@php
    $chartPalette = ['#2563eb', '#f59e0b', '#10b981', '#8b5cf6', '#06b6d4'];
    $otherColor = '#a1a1aa';

    // Revenue over time.
    $trend = collect($rows);
    $trendMax = max(1, (float) $trend->max('revenue'));

    // Sales by plan: combine the same plan sold across shops, top 5 + Other.
    $planTotals = collect($packageRows)
        ->groupBy('package')
        ->map(fn ($group, $name) => ['label' => $name, 'value' => (float) $group->sum('revenue')])
        ->sortByDesc('value')
        ->values();
    $planSlices = $planTotals->take(5)->values()->map(fn ($slice, $i) => $slice + ['color' => $chartPalette[$i]]);
    $planOther = (float) $planTotals->slice(5)->sum('value');
    if ($planOther > 0) {
        $planSlices->push(['label' => __('Other plans'), 'value' => $planOther, 'color' => $otherColor]);
    }
    $planTotal = max(0.0, (float) $planSlices->sum('value'));
    $circumference = 2 * M_PI * 15.9155;
    $offset = 0.0;
    $planSlices = $planSlices->map(function ($slice) use ($planTotal, $circumference, &$offset) {
        $length = $planTotal > 0 ? ($slice['value'] / $planTotal) * $circumference : 0;
        $slice['dash'] = max(0, $length - 0.4);
        $slice['offset'] = -$offset;
        $offset += $length;

        return $slice;
    });

    $channelMax = max(1, (float) collect($channelRows)->max('revenue'));
    $operatorMax = max(1, (float) collect($operatorRows)->max('revenue'));
@endphp

<section class="mt-6 grid gap-6 lg:grid-cols-[1.4fr_1fr]">
    <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 shadow-sm">
        <div class="flex flex-wrap items-baseline justify-between gap-2">
            <div>
                <h2 class="text-base font-semibold">{{ __('Revenue over time') }}</h2>
                <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Gross sales per :period.', ['period' => __($filters['group'])]) }}</p>
            </div>
            <div class="text-right text-sm">
                <p class="font-semibold">NGN {{ number_format($summary['revenue'], 2) }}</p>
                <p class="text-xs text-zinc-500 dark:text-zinc-400">
                    {{ __('Previous period') }} ({{ \Illuminate\Support\Carbon::parse($summary['previous_from'])->format('M j') }}&ndash;{{ \Illuminate\Support\Carbon::parse($summary['previous_to'])->format('M j') }}):
                    NGN {{ number_format($summary['previous_revenue'], 2) }}
                    @unless (is_null($summary['revenue_change']))
                        <span class="{{ $summary['revenue_change'] >= 0 ? 'text-emerald-700 dark:text-emerald-400' : 'text-red-700 dark:text-red-400' }}">
                            ({{ $summary['revenue_change'] >= 0 ? '+' : '' }}{{ $summary['revenue_change'] }}%)
                        </span>
                    @endunless
                </p>
            </div>
        </div>

        @if ($trend->isEmpty())
            <p class="mt-8 py-10 text-center text-sm text-zinc-500 dark:text-zinc-400">{{ __('No sales in this range.') }}</p>
        @else
            <div class="mt-5 flex h-48 items-end gap-1 border-b border-zinc-200 dark:border-zinc-700" role="img" aria-label="Revenue per {{ $filters['group'] }}">
                @foreach ($trend as $point)
                    <div class="group relative flex h-full min-w-0 flex-1 flex-col justify-end" title="{{ $point['period'] }}: NGN {{ number_format($point['revenue'], 2) }} from {{ $point['sales_count'] }} sales">
                        <div class="w-full rounded-t-sm bg-blue-600 transition group-hover:bg-blue-500" style="height: {{ max(2, ($point['revenue'] / $trendMax) * 100) }}%"></div>
                    </div>
                @endforeach
            </div>
            <div class="mt-1 flex justify-between text-[11px] text-zinc-500 dark:text-zinc-400">
                <span>{{ $trend->first()['period'] }}</span>
                @if ($trend->count() > 2)
                    <span>{{ $trend->get(intdiv($trend->count(), 2))['period'] }}</span>
                @endif
                <span>{{ $trend->last()['period'] }}</span>
            </div>
            <p class="mt-2 text-xs text-zinc-500 dark:text-zinc-400">{{ __('Highest: :amount. Hover a bar for its exact value; the full table is below.', ['amount' => (auth()->user()?->tenant?->currencyCode() ?? 'NGN').' '.number_format($trendMax, 2)]) }}</p>
        @endif
    </div>

    <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 shadow-sm">
        <h2 class="text-base font-semibold">{{ __('Sales by plan') }}</h2>
        <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Which plans bring in the most revenue.') }}</p>

        @if ($planTotal <= 0)
            <p class="mt-8 py-10 text-center text-sm text-zinc-500 dark:text-zinc-400">{{ __('No sales in this range.') }}</p>
        @else
            <div class="mt-4 flex flex-wrap items-center gap-6">
                <svg viewBox="0 0 42 42" class="size-36 shrink-0 -rotate-90" role="img" aria-label="{{ __('Sales by plan') }}">
                    <circle cx="21" cy="21" r="15.9155" fill="none" stroke="currentColor" stroke-width="6" class="text-zinc-100 dark:text-zinc-800" />
                    @foreach ($planSlices as $slice)
                        <circle cx="21" cy="21" r="15.9155" fill="none" stroke="{{ $slice['color'] }}" stroke-width="6"
                            stroke-dasharray="{{ $slice['dash'] }} {{ $circumference }}"
                            stroke-dashoffset="{{ $slice['offset'] }}" />
                    @endforeach
                </svg>
                <ul class="min-w-0 flex-1 space-y-2 text-sm">
                    @foreach ($planSlices as $slice)
                        <li class="flex items-center justify-between gap-3">
                            <span class="flex min-w-0 items-center gap-2">
                                <span class="size-2.5 shrink-0 rounded-full" style="background: {{ $slice['color'] }}"></span>
                                <span class="truncate">{{ $slice['label'] }}</span>
                            </span>
                            <span class="shrink-0 text-right tabular-nums">
                                NGN {{ number_format($slice['value'], 0) }}
                                <span class="text-xs text-zinc-500 dark:text-zinc-400">{{ round(($slice['value'] / $planTotal) * 100) }}%</span>
                            </span>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif
    </div>
</section>

<section class="mt-6 grid gap-6 lg:grid-cols-2">
    <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 shadow-sm">
        <h2 class="text-base font-semibold">{{ __('Sales by channel') }}</h2>
        <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Online checkout versus vouchers, cash and manual entries.') }}</p>
        <div class="mt-4 space-y-3">
            @forelse ($channelRows as $row)
                <div>
                    <div class="flex justify-between gap-3 text-sm">
                        <span>{{ $row['label'] }}</span>
                        <span class="tabular-nums">NGN {{ number_format($row['revenue'], 2) }} <span class="text-xs text-zinc-500 dark:text-zinc-400">&middot; {{ number_format($row['sales_count']) }} sales</span></span>
                    </div>
                    <div class="mt-1 h-2 overflow-hidden rounded-full bg-zinc-100 dark:bg-zinc-800">
                        <div class="h-full rounded-full {{ $row['channel'] === 'online' ? 'bg-blue-600' : 'bg-amber-500' }}" style="width: {{ ($row['revenue'] / $channelMax) * 100 }}%"></div>
                    </div>
                </div>
            @empty
                <p class="py-6 text-center text-sm text-zinc-500 dark:text-zinc-400">{{ __('No sales in this range.') }}</p>
            @endforelse
        </div>
    </div>

    <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 shadow-sm">
        <h2 class="text-base font-semibold">{{ __('Sales by operator') }}</h2>
        <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Who sold vouchers. Online checkouts are self-serve.') }}</p>
        <div class="mt-4 space-y-3">
            @forelse ($operatorRows as $row)
                <div>
                    <div class="flex justify-between gap-3 text-sm">
                        <span class="truncate">{{ $row['operator'] }}</span>
                        <span class="shrink-0 tabular-nums">NGN {{ number_format($row['revenue'], 2) }} <span class="text-xs text-zinc-500 dark:text-zinc-400">&middot; {{ number_format($row['sales_count']) }} sales</span></span>
                    </div>
                    <div class="mt-1 h-2 overflow-hidden rounded-full bg-zinc-100 dark:bg-zinc-800">
                        <div class="h-full rounded-full {{ in_array($row['key'], ['online', 'unattributed'], true) ? 'bg-zinc-400' : 'bg-emerald-600' }}" style="width: {{ ($row['revenue'] / $operatorMax) * 100 }}%"></div>
                    </div>
                </div>
            @empty
                <p class="py-6 text-center text-sm text-zinc-500 dark:text-zinc-400">{{ __('No sales in this range.') }}</p>
            @endforelse
        </div>
    </div>
</section>
