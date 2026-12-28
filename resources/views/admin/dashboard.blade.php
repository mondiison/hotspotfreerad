<x-layouts.admin
    title="Dashboard"
    heading="Dashboard"
    subheading="Tenant, router, package, and access overview for your hotspot network."
>
    @php
        $formatBytes = function (?int $bytes): string {
            if (! $bytes) {
                return '0 B';
            }

            $units = ['B', 'KB', 'MB', 'GB', 'TB'];
            $index = 0;
            $value = (float) $bytes;

            while ($value >= 1024 && $index < count($units) - 1) {
                $value /= 1024;
                $index++;
            }

            return number_format($value, $index === 0 ? 0 : 1).' '.$units[$index];
        };

        $paymentAttentionCount = (int) ($paymentHealth['attention_count'] ?? 0);
        $billingUsageNeedsAttention = $tenantBillingSummary
            ? collect($tenantBillingSummary['usage'])->contains(fn (array $usage): bool => $usage['is_limited'] && $usage['percent'] >= 90)
            : false;

        // "revenue trend... a 7-day sparkline next to 'Gross Sales'"
        // (2026-12-12) -- a tiny inline SVG polyline, no JS charting
        // library needed for 7 points. Kept inside this file's one
        // existing raw-PHP block deliberately -- a second such block
        // elsewhere in this file risked the exact Blade directive-matching
        // compiler bug already documented and fixed in
        // vouchers-index.blade.php (never spell out the directive's own
        // literal name inside a comment either -- that alone was enough
        // to trip the same bug there).
        $salesSparklinePoints = function (array $trend): string {
            $values = array_column($trend, 'total');
            $max = max(max($values), 1);
            $count = count($values);
            $width = 120;
            $height = 28;
            $step = $count > 1 ? $width / ($count - 1) : 0;

            return collect($values)
                ->map(function (float $value, int $index) use ($max, $height, $step): string {
                    $x = round($index * $step, 1);
                    $y = round($height - (($value / $max) * $height), 1);

                    return "{$x},{$y}";
                })
                ->implode(' ');
        };
    @endphp

    @if ($tenantWorkspaceSummary)
        <section class="mb-6 rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 shadow-sm">
            <div class="flex flex-col justify-between gap-5 lg:flex-row lg:items-center">
                <div class="min-w-0">
                    <p class="text-sm font-medium text-zinc-500 dark:text-zinc-400">Tenant Workspace</p>
                    <div class="mt-2 flex flex-wrap items-center gap-2">
                        <h2 class="truncate text-2xl font-semibold">{{ $tenantWorkspaceSummary['company_name'] }}</h2>
                        <flux:badge :color="$tenantWorkspaceSummary['public_site_enabled'] ? 'green' : 'zinc'">
                            {{ $tenantWorkspaceSummary['public_site_enabled'] ? 'Public site live' : 'Public site disabled' }}
                        </flux:badge>
                        <flux:badge :color="$tenantWorkspaceSummary['security']['color']">
                            {{ $tenantWorkspaceSummary['security']['label'] }}
                        </flux:badge>
                    </div>
                    <p class="mt-2 text-sm text-zinc-500 dark:text-zinc-400">/{{ $tenantWorkspaceSummary['slug'] }} - {{ $tenantWorkspaceSummary['owner_email'] }}</p>
                    <p class="mt-2 max-w-2xl text-sm leading-6 text-zinc-600 dark:text-zinc-400">{{ $tenantWorkspaceSummary['security']['description'] }}</p>
                </div>

                <div class="flex flex-wrap gap-2">
                    <flux:button href="{{ route('admin.brand.edit') }}" wire:navigate variant="outline" icon="swatch">Brand</flux:button>
                    <flux:button href="{{ route('admin.profile.edit') }}" wire:navigate variant="outline" icon="shield-check">{{ $tenantWorkspaceSummary['security']['action'] }}</flux:button>
                    <flux:button href="{{ route('admin.payment-settings.index') }}" wire:navigate variant="outline" icon="credit-card">Payment Setup</flux:button>
                    <flux:button href="{{ $tenantWorkspaceSummary['public_url'] }}" target="_blank" variant="primary" icon="arrow-top-right-on-square">Public Page</flux:button>
                </div>
            </div>
        </section>
    @endif

    @if ($tenantLaunchChecklist)
        <section class="mb-6 rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 shadow-sm">
            <div class="flex flex-col justify-between gap-3 md:flex-row md:items-end">
                <div>
                    <p class="text-sm font-medium text-zinc-500 dark:text-zinc-400">Launch Checklist</p>
                    <h2 class="mt-2 text-xl font-semibold">Tenant setup path</h2>
                </div>
                <flux:badge color="zinc">{{ collect($tenantLaunchChecklist)->where('complete', true)->count() }} / {{ count($tenantLaunchChecklist) }} complete</flux:badge>
            </div>

            <div class="mt-5 grid gap-3 lg:grid-cols-5">
                @foreach ($tenantLaunchChecklist as $item)
                    <article class="flex min-h-44 flex-col rounded-lg border border-zinc-200 dark:border-zinc-700 p-4">
                        <div class="flex items-start justify-between gap-3">
                            <span class="flex h-8 w-8 items-center justify-center rounded-full text-xs font-semibold {{ $item['complete'] ? 'bg-emerald-50 text-emerald-700' : 'bg-zinc-100 dark:bg-zinc-800 text-zinc-500 dark:text-zinc-400' }}">
                                {{ $item['complete'] ? 'OK' : $loop->iteration }}
                            </span>
                            <flux:badge :color="$item['complete'] ? 'green' : 'amber'">{{ $item['complete'] ? 'Done' : 'Next' }}</flux:badge>
                        </div>

                        <h3 class="mt-4 text-sm font-semibold">{{ $item['label'] }}</h3>
                        <p class="mt-2 flex-1 text-xs leading-5 text-zinc-500 dark:text-zinc-400">{{ $item['detail'] }}</p>
                        <p class="mt-3 text-xs leading-5 text-zinc-600 dark:text-zinc-400">{{ $item['status'] }}</p>

                        <flux:button href="{{ route($item['route']) }}" wire:navigate variant="{{ $item['complete'] ? 'outline' : 'primary' }}" size="sm" class="mt-4">
                            {{ $item['action'] }}
                        </flux:button>
                    </article>
                @endforeach
            </div>
        </section>
    @endif

    {{-- Trimmed to the 6 numbers that matter at a glance; the rest live in "More KPIs" below.
         2026-12-14: one shared, auto-fitting rule replaces this section's own
         hand-tuned breakpoints -- the same rule every stat-card grid in this
         codebase now uses, so cards never get cramped/cut off at any width. --}}
    <section class="grid gap-4 grid-cols-[repeat(auto-fit,minmax(170px,1fr))]">
        @foreach ([
            ['label' => 'Routers Online', 'value' => "{$onlineRouterCount}/{$routerCount}", 'hint' => 'Reachable on a 5-minute heartbeat ping, or with an active accounting session', 'href' => route('admin.routers.index', ['status' => 'online'])],
            ['label' => 'Active Plans', 'value' => "{$activePackageCount}/{$packageCount}", 'hint' => 'Published packages customers can select', 'href' => route('admin.packages.index', ['status' => 'active'])],
            ['label' => 'Active Access', 'value' => $activeSubscriptionCount, 'hint' => 'Unexpired app subscriptions', 'href' => route('admin.subscriptions.index', ['status' => 'active'])],
            ['label' => 'Users Online', 'value' => is_null($onlineUserCount) ? 'Not ready' : $onlineUserCount, 'hint' => $radiusAccountingReady ? 'Unique active RADIUS usernames' : 'radacct table has not been created', 'href' => route('admin.dashboard', ['open' => 'users-online']).'#users-online-section'],
            ['label' => 'Gross Sales', 'value' => 'NGN '.number_format($paidRevenue, 2), 'hint' => 'Successful customer payments', 'href' => route('admin.reports.sales')],
            ['label' => 'Estimated Profit', 'value' => 'NGN '.number_format($estimatedProfit, 2), 'hint' => 'Tenant net sales minus expenses', 'href' => route('admin.reports.sales')],
        ] as $stat)
            @if ($stat['href'])
                <a href="{{ $stat['href'] }}" wire:navigate class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 shadow-sm transition hover:border-zinc-400 dark:hover:border-zinc-500">
                    <p class="text-sm font-medium text-zinc-500 dark:text-zinc-400">{{ $stat['label'] }}</p>
                    <p class="mt-3 text-3xl font-semibold">{{ is_numeric($stat['value']) ? number_format($stat['value']) : $stat['value'] }}</p>
                    @if ($stat['label'] === 'Gross Sales' && count($dailySalesTrend) > 1)
                        <svg viewBox="0 0 120 28" preserveAspectRatio="none" class="mt-2 h-7 w-full text-emerald-500">
                            <polyline fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" points="{{ $salesSparklinePoints($dailySalesTrend) }}" />
                        </svg>
                        <p class="mt-1 text-xs leading-5 text-zinc-500 dark:text-zinc-400">{{ $stat['hint'] }} - last 7 days</p>
                    @else
                        <p class="mt-2 text-xs leading-5 text-zinc-500 dark:text-zinc-400">{{ $stat['hint'] }}</p>
                    @endif
                </a>
            @else
                <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 shadow-sm">
                    <p class="text-sm font-medium text-zinc-500 dark:text-zinc-400">{{ $stat['label'] }}</p>
                    <p class="mt-3 text-3xl font-semibold">{{ is_numeric($stat['value']) ? number_format($stat['value']) : $stat['value'] }}</p>
                    <p class="mt-2 text-xs leading-5 text-zinc-500 dark:text-zinc-400">{{ $stat['hint'] }}</p>
                </div>
            @endif
        @endforeach
    </section>

    {{--
        "Needs Your Attention" (2026-12-12 dashboard oversight pass) --
        deliberately always-visible, not inside the collapsed accordion
        below: every number here is a forward-looking/early-warning signal
        (who's about to lapse, what's stuck) rather than a point-in-time
        snapshot, so it's exactly the kind of thing a tenant would
        otherwise only discover from a customer complaint.
    --}}
    <section class="mt-6 rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 shadow-sm">
        <h2 class="text-base font-semibold">Needs Your Attention</h2>
        <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">Expiring access, unredeemed vouchers, and payment issues worth a look before a customer complains.</p>

        <div class="mt-5 grid gap-4 grid-cols-[repeat(auto-fit,minmax(170px,1fr))]">
            @foreach (array_filter([
                ['label' => 'Hotspot Expiring', 'value' => $hotspotDueSoonCount, 'hint' => 'Access expires within 24 hours', 'href' => route('admin.subscriptions.index', ['status' => 'expiring_soon'])],
                auth()->user()->planIncludes('pppoe') ? ['label' => 'PPPoE Due Soon', 'value' => $pppoeSummary['due_soon'], 'hint' => 'Subscriber expires within 7 days', 'href' => route('admin.pppoe-subscribers.index', ['status' => 'expiring_soon'])] : null,
                auth()->user()->planIncludes('pos') ? ['label' => 'POS Due Soon', 'value' => $posSummary['due_soon'], 'hint' => 'Device expires within 7 days', 'href' => route('admin.pos-devices.index', ['status' => 'expiring_soon'])] : null,
                ['label' => 'Vouchers Unclaimed', 'value' => $awaitingRedemptionSummary['count'], 'hint' => 'NGN '.number_format($awaitingRedemptionSummary['total_value'], 2).' paid, not yet redeemed', 'href' => route('admin.vouchers.index', ['status' => 'awaiting_redemption'])],
                ['label' => 'Payment Issues (24h)', 'value' => $paymentHealth24h['attention_count'], 'hint' => $paymentHealth24h['attention_rate'] !== null ? $paymentHealth24h['attention_rate'].'% of last 24h attempts' : 'No payment attempts in the last 24h', 'href' => route('admin.payments.index', ['status' => 'attention', 'preset' => 'today'])],
            ]) as $stat)
                <a href="{{ $stat['href'] }}" wire:navigate class="rounded-lg border p-4 transition {{ $stat['value'] > 0 ? 'border-amber-300 dark:border-amber-700 bg-amber-50 dark:bg-amber-900/20 hover:border-amber-400' : 'border-zinc-200 dark:border-zinc-700 hover:border-zinc-400 dark:hover:border-zinc-500' }}">
                    <p class="text-sm font-medium text-zinc-500 dark:text-zinc-400">{{ $stat['label'] }}</p>
                    <p class="mt-3 text-2xl font-semibold">{{ number_format($stat['value']) }}</p>
                    <p class="mt-2 text-xs leading-5 text-zinc-500 dark:text-zinc-400">{{ $stat['hint'] }}</p>
                </a>
            @endforeach
        </div>
    </section>

    <section class="mt-6 rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 shadow-sm">
        <div class="flex items-center justify-between gap-4">
            <div>
                <div class="flex flex-wrap items-center gap-2">
                    <h2 class="text-base font-semibold">Router Health</h2>
                    @if ($offlineRouterCount > 0)
                        <flux:badge color="amber">{{ $offlineRouterCount }} need{{ $offlineRouterCount === 1 ? 's' : '' }} attention</flux:badge>
                    @endif
                </div>
                <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">Status combines a 5-minute heartbeat ping with recent FreeRADIUS accounting activity. Routers needing attention are sorted first below.</p>
            </div>
            <div class="flex shrink-0 gap-2">
                @if ($offlineRouterCount > 0)
                    <a href="{{ route('admin.routers.index', ['status' => 'offline']) }}" wire:navigate class="rounded-md border border-amber-300 dark:border-amber-700 bg-amber-50 dark:bg-amber-900/20 px-3 py-2 text-sm hover:border-amber-400">View offline</a>
                @endif
                <a href="{{ route('admin.routers.index') }}" wire:navigate class="rounded-md border border-zinc-200 dark:border-zinc-700 px-3 py-2 text-sm hover:bg-zinc-50 dark:hover:bg-zinc-800">View all</a>
            </div>
        </div>

        <div class="mt-5 overflow-x-auto overflow-y-hidden rounded-lg border border-zinc-200 dark:border-zinc-700">
            <table class="min-w-[760px] w-full text-left text-sm">
                <thead class="bg-zinc-50 dark:bg-zinc-800 text-zinc-500 dark:text-zinc-400">
                    <tr>
                        <th class="px-4 py-3 font-medium">Router</th>
                        <th class="px-4 py-3 font-medium">Shop</th>
                        <th class="px-4 py-3 font-medium">Status</th>
                        <th class="px-4 py-3 font-medium">Latency</th>
                        <th class="px-4 py-3 font-medium">Last Seen</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                    @forelse ($routerHealth as $router)
                        <tr>
                            <td class="px-4 py-3 font-medium">{{ $router->name }}</td>
                            <td class="px-4 py-3 text-zinc-600 dark:text-zinc-400">{{ $router->shop->name }}</td>
                            <td class="px-4 py-3">
                                <span class="rounded-full px-2 py-1 text-xs font-medium {{ $router->detected_status === 'Online' ? 'bg-emerald-50 text-emerald-700' : ($router->detected_status === 'Offline' ? 'bg-red-50 text-red-700 dark:bg-red-900/30 dark:text-red-400' : ($router->detected_status === 'Recently seen' ? 'bg-blue-50 text-blue-700' : 'bg-zinc-100 dark:bg-zinc-800 text-zinc-600 dark:text-zinc-400')) }}">
                                    {{ $router->detected_status ?? 'Unknown' }}
                                </span>
                            </td>
                            <td class="px-4 py-3 text-zinc-600 dark:text-zinc-400">{{ $router->heartbeat_latency_ms !== null ? $router->heartbeat_latency_ms.' ms' : '—' }}</td>
                            <td class="px-4 py-3 text-zinc-600 dark:text-zinc-400">{{ $router->last_seen_at?->diffForHumans() ?? 'Never' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="px-4 py-8 text-center text-zinc-500 dark:text-zinc-400">No routers have been registered yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    @if (auth()->user()->isSuperAdmin())
        {{-- Tenant admins get the richer "Launch Checklist" card above instead -- this generic list would just repeat the same steps for them. --}}
        <section class="mt-6 rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 shadow-sm">
            <h2 class="text-base font-semibold">Setup Progress</h2>
            <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">The clean path from platform setup to live customer access.</p>

            <div class="mt-5 space-y-3">
                @foreach ($setupSteps as $step)
                    <div class="flex items-center justify-between gap-4 rounded-lg border border-zinc-200 dark:border-zinc-700 p-4">
                        <div class="flex items-center gap-3">
                            <span class="flex h-8 w-8 items-center justify-center rounded-full text-xs font-medium {{ $step['complete'] ? 'bg-emerald-50 text-emerald-700' : 'bg-zinc-100 dark:bg-zinc-800 text-zinc-500 dark:text-zinc-400' }}">
                                {{ $step['complete'] ? 'OK' : $loop->iteration }}
                            </span>
                            <p class="text-sm font-medium">{{ $step['label'] }}</p>
                        </div>

                        @if (! $step['complete'] && $step['route'])
                            <a href="{{ route($step['route']) }}" wire:navigate class="text-sm font-medium text-zinc-950 dark:text-zinc-100 underline decoration-zinc-300 underline-offset-4">Start</a>
                        @else
                            <span class="text-sm text-zinc-500 dark:text-zinc-400">{{ $step['complete'] ? 'Done' : 'Pending' }}</span>
                        @endif
                    </div>
                @endforeach
            </div>
        </section>
    @endif

    {{--
        Everything below is detail, not daily-glance info -- collapsed by
        default so the page opens short, but nothing is removed: click any
        heading to expand it in place. A section that currently needs
        attention (an overdue expense, a security event, a router license
        near its plan limit, etc.) opens expanded automatically instead of
        hiding behind a click.
    --}}
    <flux:accordion transition class="mt-6 rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 px-5 shadow-sm">
        <flux:accordion.item heading="More KPIs">
            <div class="grid gap-4 grid-cols-[repeat(auto-fit,minmax(170px,1fr))]">
                @foreach ([
                    ['label' => 'Tenants', 'value' => $tenantCount, 'hint' => auth()->user()->isSuperAdmin() ? 'Total platform customers' : 'Your assigned tenant', 'href' => auth()->user()->isSuperAdmin() ? route('admin.tenants.index') : null],
                    ['label' => 'Locations', 'value' => $shopCount, 'hint' => 'Active hotspot shops/sites', 'href' => route('admin.shops.index')],
                    ['label' => 'RADIUS Sessions', 'value' => is_null($activeSessionCount) ? 'Not ready' : $activeSessionCount, 'hint' => $radiusAccountingReady ? 'Live accounting sessions' : 'radacct table has not been created', 'href' => route('admin.dashboard', ['open' => 'users-online']).'#users-online-section'],
                    ['label' => 'Usage Today', 'value' => $formatBytes($todayUsageBytes), 'hint' => 'Upload + download from sessions started today', 'href' => null],
                    ['label' => 'Total Usage', 'value' => $formatBytes($totalUsageBytes), 'hint' => 'All accounting traffic for scoped routers', 'href' => null],
                    ['label' => auth()->user()->isSuperAdmin() ? 'Platform Commission' : 'Platform Fees', 'value' => 'NGN '.number_format($platformCommission, 2), 'hint' => 'Commission deducted from sales', 'href' => route('admin.reports.sales')],
                    ['label' => 'Tenant Net', 'value' => 'NGN '.number_format($tenantNetRevenue, 2), 'hint' => 'Successful sales after commission', 'href' => route('admin.reports.sales')],
                    ['label' => 'Expenses', 'value' => 'NGN '.number_format($totalExpenses, 2), 'hint' => 'Recorded operating costs', 'href' => route('admin.expenses.index')],
                ] as $stat)
                    @if ($stat['href'])
                        <a href="{{ $stat['href'] }}" wire:navigate class="rounded-lg border border-zinc-200 dark:border-zinc-700 p-4 transition hover:border-zinc-400 dark:hover:border-zinc-500">
                            <p class="text-sm font-medium text-zinc-500 dark:text-zinc-400">{{ $stat['label'] }}</p>
                            <p class="mt-3 text-2xl font-semibold">{{ is_numeric($stat['value']) ? number_format($stat['value']) : $stat['value'] }}</p>
                            <p class="mt-2 text-xs leading-5 text-zinc-500 dark:text-zinc-400">{{ $stat['hint'] }}</p>
                        </a>
                    @else
                        <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 p-4">
                            <p class="text-sm font-medium text-zinc-500 dark:text-zinc-400">{{ $stat['label'] }}</p>
                            <p class="mt-3 text-2xl font-semibold">{{ is_numeric($stat['value']) ? number_format($stat['value']) : $stat['value'] }}</p>
                            <p class="mt-2 text-xs leading-5 text-zinc-500 dark:text-zinc-400">{{ $stat['hint'] }}</p>
                        </div>
                    @endif
                @endforeach
            </div>
        </flux:accordion.item>

        {{-- Server cron status: super admin only (2026-12-27); tenants can't act on it. --}}
        @if (auth()->user()->isSuperAdmin())
        <flux:accordion.item heading="Scheduler Health" :expanded="! $schedulerHealth['is_healthy']">
            <div class="flex flex-col justify-between gap-4 md:flex-row md:items-center">
                <div>
                    <div class="flex flex-wrap items-center gap-2">
                        <h3 class="text-lg font-semibold text-zinc-950 dark:text-zinc-100">{{ $schedulerHealth['label'] }}</h3>
                        <flux:badge :color="$schedulerHealth['is_healthy'] ? 'green' : ($schedulerHealth['last_run_at'] ? 'amber' : 'zinc')">
                            {{ $schedulerHealth['is_healthy'] ? 'Cron active' : 'Check cron' }}
                        </flux:badge>
                    </div>
                    <p class="mt-2 text-sm leading-6 text-zinc-600 dark:text-zinc-400">{{ $schedulerHealth['description'] }}</p>
                    <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">
                        {{ $schedulerHealth['last_run_at'] ? 'Last heartbeat '.$schedulerHealth['last_run_at']->diffForHumans().' at '.$schedulerHealth['last_run_at']->format('M j, Y g:i A') : 'Run php artisan schedule:run or wait for cron to check in.' }}
                    </p>
                </div>

                <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4 font-mono text-xs leading-5 text-zinc-700 dark:text-zinc-300">
                    * * * * * cd /var/www/hotspotfreerad && php artisan schedule:run &gt;&gt; /dev/null 2&gt;&amp;1
                </div>
            </div>
        </flux:accordion.item>
        @endif

        @if (auth()->user()->planIncludes('pos'))
        <flux:accordion.item heading="POS Access Desk" :expanded="($posSummary['due_soon'] + $posSummary['expired']) > 0">
            <div class="flex flex-col justify-between gap-3 md:flex-row md:items-center">
                <div>
                    <h3 class="text-lg font-semibold text-zinc-950 dark:text-zinc-100">{{ number_format($posSummary['total']) }} POS terminal{{ $posSummary['total'] === 1 ? '' : 's' }}</h3>
                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">Password Wi-Fi devices managed by MAC address, renewal date, package, and RADIUS sync.</p>
                </div>

                <div class="flex flex-wrap gap-2">
                    <flux:button href="{{ route('admin.packages.index', ['service' => 'hotspot_capable']) }}" wire:navigate variant="outline" size="sm" icon="radio">POS Plans</flux:button>
                    <flux:button href="{{ route('admin.pos-devices.index', ['status' => 'expiring_soon']) }}" wire:navigate variant="outline" size="sm" icon="clock">Due soon</flux:button>
                    <flux:button href="{{ route('admin.pos-devices.index') }}" wire:navigate variant="primary" size="sm" icon="device-phone-mobile">Manage POS</flux:button>
                </div>
            </div>

            <div class="mt-5 grid gap-3 grid-cols-[repeat(auto-fit,minmax(170px,1fr))]">
                @foreach ([
                    ['label' => 'Active', 'value' => $posSummary['active'], 'href' => route('admin.pos-devices.index', ['status' => 'active']), 'hint' => 'Can authenticate now'],
                    ['label' => 'Online', 'value' => is_null($posSummary['online']) ? 'Not ready' : $posSummary['online'], 'href' => route('admin.pos-devices.index', ['status' => 'active']), 'hint' => $posSummary['accounting_ready'] ? 'Open accounting sessions' : 'radacct not ready'],
                    ['label' => 'Due Soon', 'value' => $posSummary['due_soon'], 'href' => route('admin.pos-devices.index', ['status' => 'expiring_soon']), 'hint' => 'Expires within 7 days'],
                    ['label' => 'Expired', 'value' => $posSummary['expired'], 'href' => route('admin.pos-devices.index', ['status' => 'expired']), 'hint' => 'Needs renewal'],
                    ['label' => 'Unsynced', 'value' => $posSummary['unsynced'], 'href' => route('admin.pos-devices.index', ['status' => 'unsynced']), 'hint' => 'Not pushed to RADIUS'],
                    ['label' => 'Disabled', 'value' => $posSummary['disabled'], 'href' => route('admin.pos-devices.index', ['status' => 'disabled']), 'hint' => 'Blocked from access'],
                ] as $stat)
                    <a href="{{ $stat['href'] }}" wire:navigate class="rounded-lg border border-zinc-200 dark:border-zinc-700 p-4 transition hover:border-zinc-400 dark:hover:border-zinc-500">
                        <p class="text-sm font-medium text-zinc-500 dark:text-zinc-400">{{ $stat['label'] }}</p>
                        <p class="mt-3 text-2xl font-semibold">{{ is_numeric($stat['value']) ? number_format($stat['value']) : $stat['value'] }}</p>
                        <p class="mt-2 text-xs leading-5 text-zinc-500 dark:text-zinc-400">{{ $stat['hint'] }}</p>
                    </a>
                @endforeach
            </div>

            <div class="mt-5 overflow-x-auto overflow-y-hidden rounded-lg border border-zinc-200 dark:border-zinc-700">
                <table class="min-w-[760px] w-full text-left text-sm">
                    <thead class="bg-zinc-50 dark:bg-zinc-800 text-zinc-500 dark:text-zinc-400">
                        <tr>
                            <th class="px-4 py-3 font-medium">Renewal Queue</th>
                            <th class="px-4 py-3 font-medium">Package</th>
                            <th class="px-4 py-3 font-medium">Shop</th>
                            <th class="px-4 py-3 font-medium">Expires</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                        @forelse ($posSummary['renewal_queue'] as $device)
                            <tr>
                                <td class="px-4 py-3">
                                    <p class="font-medium">{{ $device->device_name }}</p>
                                    <p class="mt-1 font-mono text-xs text-zinc-500 dark:text-zinc-400">{{ $device->mac_address }}</p>
                                </td>
                                <td class="px-4 py-3">
                                    <p>{{ $device->package?->name ?? 'Deleted package' }}</p>
                                    <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $device->package?->speed_limit_profile ?: 'No speed profile' }}</p>
                                </td>
                                <td class="px-4 py-3">
                                    <p>{{ $device->shop?->name ?? 'Deleted shop' }}</p>
                                    <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $device->shop?->tenant?->company_name }}</p>
                                </td>
                                <td class="px-4 py-3 text-zinc-600 dark:text-zinc-400">{{ $device->expires_at?->format('M j, Y g:i A') }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="px-4 py-8 text-center text-zinc-500 dark:text-zinc-400">No POS renewals due in the next 7 days.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </flux:accordion.item>
        @endif

        @if (auth()->user()->planIncludes('pppoe'))
        <flux:accordion.item heading="PPPoE Service Desk" :expanded="($pppoeSummary['due_soon'] + $pppoeSummary['expired']) > 0">
            <div class="flex flex-col justify-between gap-3 md:flex-row md:items-center">
                <div>
                    <h3 class="text-lg font-semibold text-zinc-950 dark:text-zinc-100">{{ number_format($pppoeSummary['total']) }} fixed subscriber{{ $pppoeSummary['total'] === 1 ? '' : 's' }}</h3>
                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">Renewal, sync, and online-session snapshot for PPPoE customers.</p>
                </div>

                <div class="flex flex-wrap gap-2">
                    <flux:button href="{{ route('admin.packages.index', ['service' => 'pppoe_capable']) }}" wire:navigate variant="outline" size="sm" icon="radio">PPPoE Plans</flux:button>
                    <flux:button href="{{ route('admin.pppoe-subscribers.index', ['status' => 'expiring_soon']) }}" wire:navigate variant="outline" size="sm" icon="clock">Due soon</flux:button>
                    <flux:button href="{{ route('admin.pppoe-subscribers.index') }}" wire:navigate variant="primary" size="sm" icon="wifi">Manage PPPoE</flux:button>
                </div>
            </div>

            <div class="mt-5 grid gap-3 grid-cols-[repeat(auto-fit,minmax(170px,1fr))]">
                @foreach ([
                    ['label' => 'Active', 'value' => $pppoeSummary['active'], 'href' => route('admin.pppoe-subscribers.index', ['status' => 'active']), 'hint' => 'Can authenticate now'],
                    ['label' => 'Online', 'value' => is_null($pppoeSummary['online']) ? 'Not ready' : $pppoeSummary['online'], 'href' => route('admin.pppoe-subscribers.index', ['status' => 'active']), 'hint' => $pppoeSummary['accounting_ready'] ? 'Open accounting sessions' : 'radacct not ready'],
                    ['label' => 'Due Soon', 'value' => $pppoeSummary['due_soon'], 'href' => route('admin.pppoe-subscribers.index', ['status' => 'expiring_soon']), 'hint' => 'Expires within 7 days'],
                    ['label' => 'Expired', 'value' => $pppoeSummary['expired'], 'href' => route('admin.pppoe-subscribers.index', ['status' => 'expired']), 'hint' => 'Needs renewal'],
                    ['label' => 'Unsynced', 'value' => $pppoeSummary['unsynced'], 'href' => route('admin.pppoe-subscribers.index', ['status' => 'unsynced']), 'hint' => 'Not pushed to RADIUS'],
                    ['label' => 'Disabled', 'value' => $pppoeSummary['disabled'], 'href' => route('admin.pppoe-subscribers.index', ['status' => 'disabled']), 'hint' => 'Blocked from access'],
                ] as $stat)
                    <a href="{{ $stat['href'] }}" wire:navigate class="rounded-lg border border-zinc-200 dark:border-zinc-700 p-4 transition hover:border-zinc-400 dark:hover:border-zinc-500">
                        <p class="text-sm font-medium text-zinc-500 dark:text-zinc-400">{{ $stat['label'] }}</p>
                        <p class="mt-3 text-2xl font-semibold">{{ is_numeric($stat['value']) ? number_format($stat['value']) : $stat['value'] }}</p>
                        <p class="mt-2 text-xs leading-5 text-zinc-500 dark:text-zinc-400">{{ $stat['hint'] }}</p>
                    </a>
                @endforeach
            </div>

            <div class="mt-5 overflow-x-auto overflow-y-hidden rounded-lg border border-zinc-200 dark:border-zinc-700">
                <table class="min-w-[760px] w-full text-left text-sm">
                    <thead class="bg-zinc-50 dark:bg-zinc-800 text-zinc-500 dark:text-zinc-400">
                        <tr>
                            <th class="px-4 py-3 font-medium">Renewal Queue</th>
                            <th class="px-4 py-3 font-medium">Package</th>
                            <th class="px-4 py-3 font-medium">Shop</th>
                            <th class="px-4 py-3 font-medium">Expires</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                        @forelse ($pppoeSummary['renewal_queue'] as $subscriber)
                            <tr>
                                <td class="px-4 py-3">
                                    <p class="font-medium">{{ $subscriber->full_name ?: $subscriber->username }}</p>
                                    <p class="mt-1 font-mono text-xs text-zinc-500 dark:text-zinc-400">{{ $subscriber->username }}</p>
                                </td>
                                <td class="px-4 py-3">
                                    <p>{{ $subscriber->package?->name ?? 'Deleted package' }}</p>
                                    <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $subscriber->package?->speed_limit_profile ?: 'No speed profile' }}</p>
                                </td>
                                <td class="px-4 py-3">
                                    <p>{{ $subscriber->shop?->name ?? 'Deleted shop' }}</p>
                                    <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $subscriber->shop?->tenant?->company_name }}</p>
                                </td>
                                <td class="px-4 py-3 text-zinc-600 dark:text-zinc-400">{{ $subscriber->expires_at?->format('M j, Y g:i A') }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="px-4 py-8 text-center text-zinc-500 dark:text-zinc-400">No PPPoE renewals due in the next 7 days.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </flux:accordion.item>
        @endif

        <flux:accordion.item heading="Security Attention" :expanded="$securityAttention['count'] > 0">
            <div class="flex flex-col justify-between gap-3 md:flex-row md:items-center">
                <div>
                    <h3 class="text-lg font-semibold text-zinc-950 dark:text-zinc-100">{{ number_format($securityAttention['count']) }} event{{ $securityAttention['count'] === 1 ? '' : 's' }} in the last 30 days</h3>
                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">Failed 2FA, blocked tenant access, password changes, reset links, and disabled 2FA.</p>
                </div>

                <flux:button href="{{ route('admin.security-activity.index', ['attention' => '1']) }}" wire:navigate variant="outline" size="sm" icon="shield-exclamation">
                    Review activity
                </flux:button>
            </div>

            @if ($securityAttention['reasons']->isNotEmpty())
                <div class="mt-4 flex flex-wrap gap-2">
                    @foreach ($securityAttention['reasons'] as $reason)
                        <a
                            href="{{ route('admin.security-activity.index', ['attention' => '1', 'action' => $reason['action']]) }}"
                            wire:navigate
                            class="inline-flex items-center gap-2 rounded-md border border-rose-200 bg-rose-50 px-3 py-1.5 text-sm font-medium text-rose-700 hover:bg-rose-100"
                        >
                            <span>{{ $reason['label'] }}</span>
                            <span class="rounded bg-white dark:bg-zinc-900 px-1.5 py-0.5 text-xs">{{ number_format($reason['count']) }}</span>
                        </a>
                    @endforeach
                </div>
            @endif

            <div class="mt-5 overflow-x-auto overflow-y-hidden rounded-lg border border-zinc-200 dark:border-zinc-700">
                <table class="min-w-[680px] w-full text-left text-sm">
                    <thead class="bg-zinc-50 dark:bg-zinc-800 text-zinc-500 dark:text-zinc-400">
                        <tr>
                            <th class="px-4 py-3 font-medium">Event</th>
                            <th class="px-4 py-3 font-medium">Admin</th>
                            <th class="px-4 py-3 font-medium">Tenant</th>
                            <th class="px-4 py-3 font-medium">When</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                        @forelse ($securityAttention['events'] as $activity)
                            <tr>
                                <td class="px-4 py-3">
                                    <p class="font-medium text-zinc-950 dark:text-zinc-100">{{ $activity->label }}</p>
                                    <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ str($activity->action)->replace('_', ' ')->title() }}</p>
                                </td>
                                <td class="px-4 py-3">
                                    <p class="font-medium">{{ $activity->user?->name ?? 'Deleted user' }}</p>
                                    <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $activity->user?->email ?? '-' }}</p>
                                </td>
                                <td class="px-4 py-3 text-zinc-600 dark:text-zinc-400">{{ $activity->tenant?->company_name ?? 'Platform' }}</td>
                                <td class="px-4 py-3 text-zinc-600 dark:text-zinc-400">{{ $activity->created_at->diffForHumans() }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="px-4 py-8 text-center text-zinc-500 dark:text-zinc-400">No security attention events in the last 30 days.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </flux:accordion.item>

        <flux:accordion.item heading="This Month Finance">
            <div class="flex flex-col justify-between gap-3 md:flex-row md:items-center">
                <div>
                    <h3 class="text-lg font-semibold text-zinc-950 dark:text-zinc-100">{{ $monthFinanceSummary['period'] }} performance</h3>
                </div>

                <div class="flex flex-wrap gap-2">
                    <flux:button
                        href="{{ route('admin.reports.sales', ['from' => $monthFinanceSummary['from'], 'to' => $monthFinanceSummary['to']]) }}"
                        wire:navigate
                        variant="outline"
                        size="sm"
                        icon="chart-bar"
                    >
                        Sales report
                    </flux:button>
                    <flux:button
                        href="{{ route('admin.expenses.index', ['from' => $monthFinanceSummary['from'], 'to' => $monthFinanceSummary['to']]) }}"
                        wire:navigate
                        variant="outline"
                        size="sm"
                        icon="receipt-percent"
                    >
                        Expenses
                    </flux:button>
                </div>
            </div>

            <div class="mt-5 grid gap-4 grid-cols-[repeat(auto-fit,minmax(170px,1fr))]">
                @foreach ([
                    ['label' => 'Gross Sales', 'value' => 'NGN '.number_format($monthFinanceSummary['gross_sales'], 2), 'hint' => 'Customer payments received this month', 'href' => route('admin.reports.sales', ['from' => $monthFinanceSummary['from'], 'to' => $monthFinanceSummary['to']])],
                    ['label' => auth()->user()->isSuperAdmin() ? 'Commission' : 'Platform Fees', 'value' => 'NGN '.number_format($monthFinanceSummary['platform_commission'], 2), 'hint' => 'Platform commission deducted this month', 'href' => route('admin.reports.sales', ['from' => $monthFinanceSummary['from'], 'to' => $monthFinanceSummary['to']])],
                    ['label' => 'Tenant Net', 'value' => 'NGN '.number_format($monthFinanceSummary['tenant_net'], 2), 'hint' => 'Sales retained by the tenant', 'href' => route('admin.reports.sales', ['from' => $monthFinanceSummary['from'], 'to' => $monthFinanceSummary['to']])],
                    ['label' => 'Expenses', 'value' => 'NGN '.number_format($monthFinanceSummary['expenses'], 2), 'hint' => 'Costs recorded this month', 'href' => route('admin.expenses.index', ['from' => $monthFinanceSummary['from'], 'to' => $monthFinanceSummary['to']])],
                    ['label' => 'Profit', 'value' => 'NGN '.number_format($monthFinanceSummary['profit'], 2), 'hint' => 'Tenant net sales minus expenses', 'href' => route('admin.reports.sales', ['from' => $monthFinanceSummary['from'], 'to' => $monthFinanceSummary['to']])],
                    ['label' => 'Margin', 'value' => is_null($monthFinanceSummary['margin']) ? 'No sales' : $monthFinanceSummary['margin'].'%', 'hint' => 'Profit as a share of tenant net sales', 'href' => route('admin.reports.sales', ['from' => $monthFinanceSummary['from'], 'to' => $monthFinanceSummary['to']])],
                ] as $monthlyStat)
                    <a href="{{ $monthlyStat['href'] }}" wire:navigate class="block rounded-lg border border-zinc-200 dark:border-zinc-700 p-4 transition hover:border-zinc-400 dark:hover:border-zinc-500">
                        <p class="text-sm font-medium text-zinc-500 dark:text-zinc-400">{{ $monthlyStat['label'] }}</p>
                        <p class="mt-3 text-2xl font-semibold">{{ $monthlyStat['value'] }}</p>
                        <p class="mt-2 text-xs leading-5 text-zinc-500 dark:text-zinc-400">{{ $monthlyStat['hint'] }}</p>
                    </a>
                @endforeach
            </div>
        </flux:accordion.item>

        <flux:accordion.item heading="Payment Health" :expanded="$paymentAttentionCount > 0">
            <div class="flex flex-col justify-between gap-3 md:flex-row md:items-center">
                <div>
                    <h3 class="text-lg font-semibold text-zinc-950 dark:text-zinc-100">{{ $paymentHealth['period'] }} checkout flow</h3>
                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">Attempts are counted by checkout creation date, so pending and failed payments do not inflate sales.</p>
                </div>

                <div class="flex flex-wrap gap-2">
                    <flux:button href="{{ route('admin.payments.index', ['status' => 'pending']) }}" wire:navigate variant="outline" size="sm" icon="clock">
                        Pending
                    </flux:button>
                    <flux:button href="{{ route('admin.payments.index', ['status' => 'failed']) }}" wire:navigate variant="outline" size="sm" icon="exclamation-triangle">
                        Failed
                    </flux:button>
                    <flux:button href="{{ route('admin.payments.index', ['status' => 'attention']) }}" wire:navigate variant="outline" size="sm" icon="exclamation-triangle">
                        Needs attention
                    </flux:button>
                    <flux:button href="{{ route('admin.payments.index') }}" wire:navigate variant="outline" size="sm" icon="credit-card">
                        All payments
                    </flux:button>
                </div>
            </div>

            <div class="mt-5 grid gap-4 grid-cols-[repeat(auto-fit,minmax(170px,1fr))]">
                @foreach ([
                    ['label' => 'Attempts', 'value' => number_format($paymentHealth['total_attempts']), 'hint' => 'All checkout attempts this month', 'href' => route('admin.payments.index')],
                    ['label' => 'Success Rate', 'value' => is_null($paymentHealth['success_rate']) ? 'No attempts' : $paymentHealth['success_rate'].'%', 'hint' => 'Successful payments divided by attempts', 'href' => null],
                    ['label' => 'Successful', 'value' => number_format($paymentHealth['successful_count']), 'hint' => 'NGN '.number_format($paymentHealth['successful_value'], 2).' confirmed', 'href' => route('admin.payments.index', ['status' => 'successful'])],
                    ['label' => 'Pending', 'value' => number_format($paymentHealth['pending_count']), 'hint' => 'NGN '.number_format($paymentHealth['pending_value'], 2).' awaiting callback/webhook', 'href' => route('admin.payments.index', ['status' => 'pending'])],
                    ['label' => 'Needs Attention', 'value' => number_format($paymentHealth['attention_count']), 'hint' => 'NGN '.number_format($paymentHealth['attention_value'], 2).' pending or failed', 'href' => route('admin.payments.index', ['status' => 'attention'])],
                ] as $stat)
                    @if ($stat['href'])
                        <a href="{{ $stat['href'] }}" wire:navigate class="block rounded-lg border border-zinc-200 dark:border-zinc-700 p-4 transition hover:border-zinc-400 dark:hover:border-zinc-500">
                            <p class="text-sm font-medium text-zinc-500 dark:text-zinc-400">{{ $stat['label'] }}</p>
                            <p class="mt-3 text-2xl font-semibold">{{ $stat['value'] }}</p>
                            <p class="mt-2 text-xs leading-5 text-zinc-500 dark:text-zinc-400">{{ $stat['hint'] }}</p>
                        </a>
                    @else
                        <article class="rounded-lg border border-zinc-200 dark:border-zinc-700 p-4">
                            <p class="text-sm font-medium text-zinc-500 dark:text-zinc-400">{{ $stat['label'] }}</p>
                            <p class="mt-3 text-2xl font-semibold">{{ $stat['value'] }}</p>
                            <p class="mt-2 text-xs leading-5 text-zinc-500 dark:text-zinc-400">{{ $stat['hint'] }}</p>
                        </article>
                    @endif
                @endforeach
            </div>
        </flux:accordion.item>

        <flux:accordion.item heading="Top Packages">
            <div class="flex flex-col justify-between gap-3 md:flex-row md:items-center">
                <div>
                    <h3 class="text-lg font-semibold text-zinc-950 dark:text-zinc-100">{{ $monthFinanceSummary['period'] }} best sellers</h3>
                </div>
                <flux:button href="{{ route('admin.payments.index', ['status' => 'successful']) }}" wire:navigate variant="outline" size="sm" icon="credit-card">
                    Payment report
                </flux:button>
            </div>

            <div class="mt-5 overflow-x-auto overflow-y-hidden rounded-lg border border-zinc-200 dark:border-zinc-700">
                <table class="min-w-[760px] w-full text-left text-sm">
                    <thead class="bg-zinc-50 dark:bg-zinc-800 text-zinc-500 dark:text-zinc-400">
                        <tr>
                            <th class="px-4 py-3 font-medium">Package</th>
                            <th class="px-4 py-3 font-medium">Shop</th>
                            <th class="px-4 py-3 text-right font-medium">Sales</th>
                            <th class="px-4 py-3 text-right font-medium">Gross</th>
                            <th class="px-4 py-3 text-right font-medium">Tenant Net</th>
                            <th class="px-4 py-3 text-right font-medium">Share</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                        @forelse ($topPackages as $row)
                            <tr>
                                <td class="px-4 py-3 font-medium">{{ $row['package'] }}</td>
                                <td class="px-4 py-3 text-zinc-600 dark:text-zinc-400">{{ $row['shop'] }}</td>
                                <td class="px-4 py-3 text-right">{{ number_format($row['sales_count']) }}</td>
                                <td class="px-4 py-3 text-right font-semibold">NGN {{ number_format($row['gross_sales'], 2) }}</td>
                                <td class="px-4 py-3 text-right">NGN {{ number_format($row['tenant_net'], 2) }}</td>
                                <td class="px-4 py-3 text-right">
                                    <div class="ml-auto flex w-28 flex-col items-end gap-1">
                                        <span>{{ is_null($row['share']) ? 'No sales' : $row['share'].'%' }}</span>
                                        <span class="block h-1.5 w-full overflow-hidden rounded-full bg-zinc-100 dark:bg-zinc-800">
                                            <span class="block h-full rounded-full bg-zinc-950 dark:bg-zinc-100" style="width: {{ $row['share'] ?? 0 }}%"></span>
                                        </span>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="px-4 py-8 text-center text-zinc-500 dark:text-zinc-400">No successful package sales this month.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </flux:accordion.item>

        <flux:accordion.item heading="Top Locations">
            <div class="flex flex-col justify-between gap-3 md:flex-row md:items-center">
                <div>
                    <h3 class="text-lg font-semibold text-zinc-950 dark:text-zinc-100">{{ $monthFinanceSummary['period'] }} shop performance</h3>
                </div>
                <flux:button href="{{ route('admin.shops.index') }}" wire:navigate variant="outline" size="sm" icon="building-storefront">
                    Manage shops
                </flux:button>
            </div>

            <div class="mt-5 overflow-x-auto overflow-y-hidden rounded-lg border border-zinc-200 dark:border-zinc-700">
                <table class="min-w-[820px] w-full text-left text-sm">
                    <thead class="bg-zinc-50 dark:bg-zinc-800 text-zinc-500 dark:text-zinc-400">
                        <tr>
                            <th class="px-4 py-3 font-medium">Shop</th>
                            <th class="px-4 py-3 font-medium">Tenant</th>
                            <th class="px-4 py-3 text-right font-medium">Sales</th>
                            <th class="px-4 py-3 text-right font-medium">Active Access</th>
                            <th class="px-4 py-3 text-right font-medium">Gross</th>
                            <th class="px-4 py-3 text-right font-medium">Tenant Net</th>
                            <th class="px-4 py-3 text-right font-medium">Share</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                        @forelse ($topShops as $row)
                            <tr>
                                <td class="px-4 py-3 font-medium">{{ $row['shop'] }}</td>
                                <td class="px-4 py-3 text-zinc-600 dark:text-zinc-400">{{ $row['tenant'] ?: 'Current tenant' }}</td>
                                <td class="px-4 py-3 text-right">{{ number_format($row['sales_count']) }}</td>
                                <td class="px-4 py-3 text-right">{{ number_format($row['active_access_count']) }}</td>
                                <td class="px-4 py-3 text-right font-semibold">NGN {{ number_format($row['gross_sales'], 2) }}</td>
                                <td class="px-4 py-3 text-right">NGN {{ number_format($row['tenant_net'], 2) }}</td>
                                <td class="px-4 py-3 text-right">
                                    <div class="ml-auto flex w-28 flex-col items-end gap-1">
                                        <span>{{ is_null($row['share']) ? 'No sales' : $row['share'].'%' }}</span>
                                        <span class="block h-1.5 w-full overflow-hidden rounded-full bg-zinc-100 dark:bg-zinc-800">
                                            <span class="block h-full rounded-full bg-zinc-950 dark:bg-zinc-100" style="width: {{ $row['share'] ?? 0 }}%"></span>
                                        </span>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="px-4 py-8 text-center text-zinc-500 dark:text-zinc-400">No successful shop sales this month.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </flux:accordion.item>

        <flux:accordion.item heading="Finance Trend">
            @php
                $financeTrendMax = max(1, (float) collect($financeTrend)
                    ->flatMap(fn (array $row) => [(float) $row['sales'], (float) $row['expenses'], abs((float) $row['profit'])])
                    ->max());
            @endphp

            <div class="flex flex-col justify-between gap-3 md:flex-row md:items-center">
                <div>
                    <h3 class="text-lg font-semibold text-zinc-950 dark:text-zinc-100">Last 6 months</h3>
                </div>
                <flux:button href="{{ route('admin.reports.sales', ['preset' => 'this_year', 'group' => 'month']) }}" wire:navigate variant="outline" size="sm" icon="chart-bar">
                    Full report
                </flux:button>
            </div>

            <div class="mt-5 rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4" aria-label="Finance trend chart">
                <div class="flex items-center gap-4 text-xs text-zinc-500 dark:text-zinc-400">
                    <span class="inline-flex items-center gap-2"><span class="h-2.5 w-2.5 rounded-sm bg-zinc-950 dark:bg-zinc-100"></span>Gross</span>
                    <span class="inline-flex items-center gap-2"><span class="h-2.5 w-2.5 rounded-sm bg-amber-500"></span>Expense</span>
                    <span class="inline-flex items-center gap-2"><span class="h-2.5 w-2.5 rounded-sm bg-emerald-600"></span>Profit</span>
                </div>

                <div class="mt-5 grid min-h-44 grid-cols-6 items-end gap-3">
                    @foreach ($financeTrend as $row)
                        @php
                            $salesHeight = max(4, round(((float) $row['sales'] / $financeTrendMax) * 100));
                            $expenseHeight = max(4, round(((float) $row['expenses'] / $financeTrendMax) * 100));
                            $profitHeight = max(4, round((abs((float) $row['profit']) / $financeTrendMax) * 100));
                        @endphp
                        <div class="flex min-w-0 flex-col items-center gap-2">
                            <div class="flex h-32 w-full items-end justify-center gap-1">
                                <span class="w-3 rounded-t-sm bg-zinc-950 dark:bg-zinc-100" title="Gross sales: NGN {{ number_format($row['sales'], 2) }}" style="height: {{ $salesHeight }}%"></span>
                                <span class="w-3 rounded-t-sm bg-amber-500" title="Expenses: NGN {{ number_format($row['expenses'], 2) }}" style="height: {{ $expenseHeight }}%"></span>
                                <span class="w-3 rounded-t-sm {{ $row['profit'] < 0 ? 'bg-red-600' : 'bg-emerald-600' }}" title="Profit: NGN {{ number_format($row['profit'], 2) }}" style="height: {{ $profitHeight }}%"></span>
                            </div>
                            <span class="truncate text-xs font-medium text-zinc-600 dark:text-zinc-400">{{ str($row['label'])->before(' ') }}</span>
                        </div>
                    @endforeach
                </div>
            </div>

            <div class="mt-5 overflow-x-auto overflow-y-hidden rounded-lg border border-zinc-200 dark:border-zinc-700">
                <table class="min-w-[860px] w-full text-left text-sm">
                    <thead class="bg-zinc-50 dark:bg-zinc-800 text-zinc-500 dark:text-zinc-400">
                        <tr>
                            <th class="px-4 py-3 font-medium">Month</th>
                            <th class="px-4 py-3 text-right font-medium">Gross Sales</th>
                            <th class="px-4 py-3 text-right font-medium">Tenant Net</th>
                            <th class="px-4 py-3 text-right font-medium">Expenses</th>
                            <th class="px-4 py-3 text-right font-medium">Profit</th>
                            <th class="px-4 py-3 text-right font-medium">Margin</th>
                            <th class="px-4 py-3 text-right font-medium">Action</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                        @foreach ($financeTrend as $row)
                            <tr>
                                <td class="px-4 py-3 font-medium">{{ $row['label'] }}</td>
                                <td class="px-4 py-3 text-right font-semibold">NGN {{ number_format($row['sales'], 2) }}</td>
                                <td class="px-4 py-3 text-right">NGN {{ number_format($row['net'], 2) }}</td>
                                <td class="px-4 py-3 text-right">NGN {{ number_format($row['expenses'], 2) }}</td>
                                <td class="px-4 py-3 text-right {{ $row['profit'] < 0 ? 'font-semibold text-red-700' : 'font-semibold text-zinc-950 dark:text-zinc-100' }}">NGN {{ number_format($row['profit'], 2) }}</td>
                                <td class="px-4 py-3 text-right">{{ is_null($row['margin']) ? 'No sales' : $row['margin'].'%' }}</td>
                                <td class="px-4 py-3 text-right">
                                    <flux:button
                                        href="{{ route('admin.reports.sales', ['from' => $row['from'], 'to' => $row['to'], 'group' => 'day']) }}"
                                        wire:navigate
                                        variant="outline"
                                        size="sm"
                                        icon="magnifying-glass"
                                    >
                                        Details
                                    </flux:button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </flux:accordion.item>

        @if ($budgetWatch->isNotEmpty() || $budgetCategoryCount > 0)
            <flux:accordion.item heading="Budget Watch" :expanded="$budgetWatch->isNotEmpty()">
                <div class="flex flex-col justify-between gap-3 sm:flex-row sm:items-center">
                    <div>
                        <p class="text-sm {{ $budgetWatch->isNotEmpty() ? 'text-amber-700' : 'text-emerald-700' }}">
                            @if ($budgetWatch->isNotEmpty())
                                Current-month expense categories at 80% or more of their monthly budget.
                            @else
                                {{ number_format($budgetCategoryCount) }} budgeted categories are currently below the 80% watch threshold.
                            @endif
                        </p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <flux:button
                            href="{{ route('admin.reports.sales', ['from' => $monthFinanceSummary['from'], 'to' => $monthFinanceSummary['to']]) }}"
                            wire:navigate
                            variant="outline"
                            size="sm"
                            icon="chart-bar"
                        >
                            Review report
                        </flux:button>
                        <flux:button
                            href="{{ route('admin.expenses.index', ['from' => $monthFinanceSummary['from'], 'to' => $monthFinanceSummary['to']]) }}"
                            wire:navigate
                            variant="outline"
                            size="sm"
                            icon="receipt-percent"
                        >
                            View expenses
                        </flux:button>
                    </div>
                </div>

                @if ($budgetWatch->isEmpty())
                    <div class="mt-5 rounded-lg border border-emerald-200 bg-emerald-50 p-4">
                        <p class="text-sm font-medium text-emerald-950">All budgeted categories are under watch level.</p>
                        <p class="mt-1 text-sm text-emerald-700">The dashboard will highlight a category here once current-month spending reaches 80% of its monthly budget.</p>
                    </div>
                @else
                <div class="mt-5 overflow-x-auto overflow-y-hidden rounded-lg border border-amber-200 bg-white dark:bg-zinc-900">
                    <table class="min-w-[860px] w-full text-left text-sm">
                        <thead class="bg-amber-50 text-amber-800">
                            <tr>
                                <th class="px-4 py-3 font-medium">Category</th>
                                <th class="px-4 py-3 font-medium">Tenant</th>
                                <th class="px-4 py-3 text-right font-medium">Spent</th>
                                <th class="px-4 py-3 text-right font-medium">Budget</th>
                                <th class="px-4 py-3 text-right font-medium">Variance</th>
                                <th class="px-4 py-3 text-right font-medium">Usage</th>
                                <th class="px-4 py-3 text-right font-medium">Action</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-amber-100">
                            @foreach ($budgetWatch as $row)
                                <tr>
                                    <td class="px-4 py-3">
                                        <p class="font-medium">{{ $row['category'] }}</p>
                                        <p class="mt-1 text-xs {{ $row['usage'] > 100 ? 'text-red-700' : 'text-amber-700' }}">{{ $row['status'] }}</p>
                                    </td>
                                    <td class="px-4 py-3 text-zinc-600 dark:text-zinc-400">{{ $row['tenant'] ?: 'All tenants' }}</td>
                                    <td class="px-4 py-3 text-right font-semibold">NGN {{ number_format($row['spent'], 2) }}</td>
                                    <td class="px-4 py-3 text-right">NGN {{ number_format($row['budget'], 2) }}</td>
                                    <td class="px-4 py-3 text-right {{ $row['variance'] < 0 ? 'font-semibold text-red-700' : 'text-zinc-700 dark:text-zinc-300' }}">
                                        NGN {{ number_format($row['variance'], 2) }}
                                    </td>
                                    <td class="px-4 py-3 text-right">
                                        <div class="ml-auto flex w-28 flex-col items-end gap-1">
                                            <span class="{{ $row['usage'] > 100 ? 'font-semibold text-red-700' : 'text-zinc-700 dark:text-zinc-300' }}">{{ $row['usage'] }}%</span>
                                            <span class="block h-1.5 w-full overflow-hidden rounded-full bg-amber-100">
                                                <span class="block h-full rounded-full {{ $row['usage'] > 100 ? 'bg-red-600' : 'bg-amber-500' }}" style="width: {{ min($row['usage'], 100) }}%"></span>
                                            </span>
                                        </div>
                                    </td>
                                    <td class="px-4 py-3 text-right">
                                        <flux:button
                                            href="{{ route('admin.expenses.index', ['from' => $monthFinanceSummary['from'], 'to' => $monthFinanceSummary['to'], 'category' => $row['category_id']]) }}"
                                            wire:navigate
                                            variant="outline"
                                            size="sm"
                                            icon="magnifying-glass"
                                        >
                                            Details
                                        </flux:button>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @endif
            </flux:accordion.item>
        @endif

        @if ($tenantBillingSummary)
            <flux:accordion.item heading="Platform Plan" :expanded="$billingUsageNeedsAttention">
                <div class="flex flex-col gap-4 md:flex-row md:items-start md:justify-between">
                    <div>
                        <h3 class="text-xl font-semibold text-zinc-950 dark:text-zinc-100">{{ $tenantBillingSummary['plan_name'] }}</h3>
                        <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ $tenantBillingSummary['price'] }}</p>
                    </div>

                    <div class="flex flex-wrap gap-2">
                        <span class="rounded-full bg-zinc-100 dark:bg-zinc-800 px-3 py-1 text-sm font-medium text-zinc-700 dark:text-zinc-300">{{ $tenantBillingSummary['status'] }}</span>
                        <span class="rounded-full bg-blue-50 px-3 py-1 text-sm font-medium text-blue-700">{{ $tenantBillingSummary['period_label'] }}</span>
                        <a href="{{ route('admin.billing.index') }}" wire:navigate class="rounded-md border border-zinc-200 dark:border-zinc-700 px-3 py-1.5 text-sm font-medium hover:bg-zinc-50 dark:hover:bg-zinc-800">Manage billing</a>
                    </div>
                </div>

                <div class="mt-5 grid gap-4 grid-cols-[repeat(auto-fit,minmax(170px,1fr))]">
                    @foreach ($tenantBillingSummary['usage'] as $usage)
                        <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 p-4">
                            <div class="flex items-center justify-between gap-3">
                                <p class="text-sm font-medium">{{ $usage['label'] }}</p>
                                <p class="text-sm text-zinc-500 dark:text-zinc-400">{{ number_format($usage['used']) }} / {{ $usage['limit_label'] }}</p>
                            </div>
                            <div class="mt-3 h-2 overflow-hidden rounded-full bg-zinc-100 dark:bg-zinc-800">
                                <div
                                    class="h-full rounded-full {{ $usage['is_limited'] && $usage['percent'] >= 90 ? 'bg-amber-500' : 'bg-zinc-950 dark:bg-zinc-100' }}"
                                    style="width: {{ $usage['percent'] }}%"
                                ></div>
                            </div>
                            <p class="mt-2 text-xs leading-5 text-zinc-500 dark:text-zinc-400">
                                {{ $usage['is_limited'] ? 'Upgrade before adding beyond this plan limit.' : 'No plan limit is applied to this resource.' }}
                            </p>
                        </div>
                    @endforeach
                </div>
            </flux:accordion.item>
        @endif

        @if ($platformBillingSummary)
            <flux:accordion.item heading="Platform Billing Overview" :expanded="$platformBillingSummary['past_due_subscription_count'] > 0">
                <div class="grid gap-4 grid-cols-[repeat(auto-fit,minmax(170px,1fr))]">
                    @foreach ([
                        ['label' => 'Billing Plans', 'value' => $platformBillingSummary['plan_count'], 'hint' => 'Plans tenant admins can subscribe to'],
                        ['label' => 'Active Tenants', 'value' => $platformBillingSummary['active_subscription_count'], 'hint' => 'Active or trialing platform subscriptions'],
                        ['label' => 'Past Due', 'value' => $platformBillingSummary['past_due_subscription_count'], 'hint' => 'Tenants needing billing attention'],
                        ['label' => 'Platform MRR', 'value' => 'NGN '.number_format($platformBillingSummary['monthly_recurring_revenue'], 2), 'hint' => 'Active subscription amount per month'],
                    ] as $billingStat)
                        <a href="{{ route('admin.billing.index') }}" wire:navigate class="block rounded-lg border border-zinc-200 dark:border-zinc-700 p-4 transition hover:border-zinc-400 dark:hover:border-zinc-500">
                            <p class="text-sm font-medium text-zinc-500 dark:text-zinc-400">{{ $billingStat['label'] }}</p>
                            <p class="mt-3 text-2xl font-semibold">{{ is_numeric($billingStat['value']) ? number_format($billingStat['value']) : $billingStat['value'] }}</p>
                            <p class="mt-2 text-xs leading-5 text-zinc-500 dark:text-zinc-400">{{ $billingStat['hint'] }}</p>
                        </a>
                    @endforeach
                </div>
            </flux:accordion.item>
        @endif

        @if ($overdueRecurringExpenses->isNotEmpty())
            <flux:accordion.item heading="Overdue Recurring Expenses" expanded>
                <div class="flex flex-col justify-between gap-3 sm:flex-row sm:items-center">
                    <div>
                        <p class="text-sm text-rose-700">These recurring costs have due dates before today.</p>
                    </div>
                    <flux:button href="{{ route('admin.expenses.index', ['schedule' => 'overdue']) }}" wire:navigate variant="outline" size="sm" icon="receipt-percent">Review overdue</flux:button>
                </div>

                <div class="mt-5 overflow-x-auto overflow-y-hidden rounded-lg border border-red-200 bg-white dark:bg-zinc-900">
                    <table class="min-w-[720px] w-full text-left text-sm">
                        <thead class="bg-red-50 text-red-700">
                            <tr>
                                <th class="px-4 py-3 font-medium">Expense</th>
                                <th class="px-4 py-3 font-medium">Tenant</th>
                                <th class="px-4 py-3 font-medium">Due</th>
                                <th class="px-4 py-3 text-right font-medium">Amount</th>
                                <th class="px-4 py-3 text-right font-medium">Action</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-red-100">
                            @foreach ($overdueRecurringExpenses as $expense)
                                <tr>
                                    <td class="px-4 py-3">
                                        <p class="font-medium">{{ $expense->title }}</p>
                                        <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $expense->category?->name ?? 'Uncategorized' }}</p>
                                    </td>
                                    <td class="px-4 py-3 text-zinc-600 dark:text-zinc-400">{{ $expense->tenant?->company_name }}</td>
                                    <td class="px-4 py-3 text-red-700">{{ $expense->next_due_on?->toFormattedDateString() }}</td>
                                    <td class="px-4 py-3 text-right font-semibold">{{ $expense->currency }} {{ number_format($expense->amount, 2) }}</td>
                                    <td class="px-4 py-3">
                                        <form method="POST" action="{{ route('admin.expenses.record-recurring', $expense) }}" class="flex justify-end">
                                            @csrf
                                            <flux:button type="submit" variant="primary" size="sm" icon="check">Record</flux:button>
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </flux:accordion.item>
        @endif

        <flux:accordion.item heading="Upcoming Recurring Expenses">
            <div class="flex flex-col justify-between gap-3 sm:flex-row sm:items-center">
                <div>
                    <p class="text-sm text-zinc-500 dark:text-zinc-400">Costs due within the next 30 days.</p>
                </div>
                <flux:button href="{{ route('admin.expenses.index', ['schedule' => 'due_soon']) }}" wire:navigate variant="outline" size="sm" icon="receipt-percent">View due soon</flux:button>
            </div>

            <div class="mt-5 overflow-x-auto overflow-y-hidden rounded-lg border border-zinc-200 dark:border-zinc-700">
                <table class="min-w-[760px] w-full text-left text-sm">
                    <thead class="bg-zinc-50 dark:bg-zinc-800 text-zinc-500 dark:text-zinc-400">
                        <tr>
                            <th class="px-4 py-3 font-medium">Expense</th>
                            <th class="px-4 py-3 font-medium">Tenant</th>
                            <th class="px-4 py-3 font-medium">Frequency</th>
                            <th class="px-4 py-3 font-medium">Due</th>
                            <th class="px-4 py-3 text-right font-medium">Amount</th>
                            <th class="px-4 py-3 text-right font-medium">Action</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                        @forelse ($upcomingRecurringExpenses as $expense)
                            <tr>
                                <td class="px-4 py-3">
                                    <p class="font-medium">{{ $expense->title }}</p>
                                    <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $expense->category?->name ?? 'Uncategorized' }}</p>
                                </td>
                                <td class="px-4 py-3 text-zinc-600 dark:text-zinc-400">{{ $expense->tenant?->company_name }}</td>
                                <td class="px-4 py-3 text-zinc-600 dark:text-zinc-400">{{ $expense->recurring_frequency ? str($expense->recurring_frequency)->title() : 'Not set' }}</td>
                                <td class="px-4 py-3 text-zinc-600 dark:text-zinc-400">{{ $expense->next_due_on?->toFormattedDateString() }}</td>
                                <td class="px-4 py-3 text-right font-semibold">{{ $expense->currency }} {{ number_format($expense->amount, 2) }}</td>
                                <td class="px-4 py-3">
                                    <form method="POST" action="{{ route('admin.expenses.record-recurring', $expense) }}" class="flex justify-end">
                                        @csrf
                                        <flux:button type="submit" variant="outline" size="sm" icon="check">Record</flux:button>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="px-4 py-8 text-center text-zinc-500 dark:text-zinc-400">No recurring expenses are due in the next 30 days.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </flux:accordion.item>

        <flux:accordion.item id="users-online-section" heading="Users Online" :expanded="request()->query('open') === 'users-online'">
            <div class="flex items-center justify-between gap-4">
                <p class="text-sm text-zinc-500 dark:text-zinc-400">Live sessions from FreeRADIUS accounting, grouped by routers this admin can access.</p>
            </div>

            <div class="mt-5 overflow-x-auto overflow-y-hidden rounded-lg border border-zinc-200 dark:border-zinc-700">
                <table class="min-w-[720px] w-full text-left text-sm">
                    <thead class="bg-zinc-50 dark:bg-zinc-800 text-zinc-500 dark:text-zinc-400">
                        <tr>
                            <th class="px-4 py-3 font-medium">User / Device</th>
                            <th class="px-4 py-3 font-medium">Router</th>
                            <th class="px-4 py-3 font-medium">Framed IP</th>
                            <th class="px-4 py-3 font-medium">Online Since</th>
                            <th class="px-4 py-3 font-medium">Usage</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                        @forelse ($onlineSessions as $session)
                            <tr>
                                <td class="px-4 py-3">
                                    <p class="font-medium">{{ $session->username }}</p>
                                    <p class="mt-1 font-mono text-xs text-zinc-500 dark:text-zinc-400">{{ $session->callingstationid ?: 'No MAC reported' }}</p>
                                </td>
                                <td class="px-4 py-3 text-zinc-600 dark:text-zinc-400">
                                    <p>{{ $session->router_name }}</p>
                                    <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $session->shop_name ?: $session->nasipaddress }}</p>
                                </td>
                                <td class="px-4 py-3 font-mono text-xs text-zinc-600 dark:text-zinc-400">{{ $session->framedipaddress ?: 'None' }}</td>
                                <td class="px-4 py-3 text-zinc-600 dark:text-zinc-400">{{ $session->acctstarttime ? \Illuminate\Support\Carbon::parse($session->acctstarttime)->diffForHumans() : 'Unknown' }}</td>
                                <td class="px-4 py-3 font-medium">{{ $formatBytes($session->total_bytes) }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="px-4 py-8 text-center text-zinc-500 dark:text-zinc-400">
                                    {{ $radiusAccountingReady ? 'No users are online right now.' : 'FreeRADIUS accounting is not available yet.' }}
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </flux:accordion.item>

        <flux:accordion.item heading="Recent Access Grants">
            <div class="flex items-center justify-between gap-4">
                <p class="text-sm text-zinc-500 dark:text-zinc-400">Latest subscriptions created from the captive portal or package flow.</p>
                <a href="{{ route('admin.packages.index') }}" wire:navigate class="rounded-md border border-zinc-200 dark:border-zinc-700 px-3 py-2 text-sm hover:bg-zinc-50 dark:hover:bg-zinc-800">Manage plans</a>
            </div>

            <div class="mt-5 overflow-x-auto overflow-y-hidden rounded-lg border border-zinc-200 dark:border-zinc-700">
                <table class="min-w-[640px] w-full text-left text-sm">
                    <thead class="bg-zinc-50 dark:bg-zinc-800 text-zinc-500 dark:text-zinc-400">
                        <tr>
                            <th class="px-4 py-3 font-medium">Device</th>
                            <th class="px-4 py-3 font-medium">Package</th>
                            <th class="px-4 py-3 font-medium">Shop</th>
                            <th class="px-4 py-3 font-medium">Expires</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                        @forelse ($recentSubscriptions as $subscription)
                            <tr>
                                <td class="px-4 py-3 font-medium">{{ $subscription->mac_address }}</td>
                                <td class="px-4 py-3 text-zinc-600 dark:text-zinc-400">{{ $subscription->package->name }}</td>
                                <td class="px-4 py-3 text-zinc-600 dark:text-zinc-400">{{ $subscription->shop->name }}</td>
                                <td class="px-4 py-3 text-zinc-600 dark:text-zinc-400">{{ $subscription->expires_at->diffForHumans() }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="px-4 py-8 text-center text-zinc-500 dark:text-zinc-400">No access grants have been created yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </flux:accordion.item>
    </flux:accordion>
</x-layouts.admin>
