<x-layouts.admin title="{{ __('Home') }}" heading="{{ __('Home') }}">
    @php
        // Web redesign (2026-12-26), the new look's Home: the mobile app's
        // Home layout (greeting, stat tiles, needs attention, sales, quick
        // actions, routers) built from DashboardController's existing data.
        // Kept to this one PHP block on purpose -- see CLAUDE.md on Blade's
        // directive matcher and inline one-liners.
        $user = auth()->user();
        $can = fn (string $route): bool => $user->canAccessRoute($route);
        // The tenant's own currency (international step 2a), not a fixed naira sign.
        $currencyCode = $dashboardCurrency ?? $user->tenant?->currencyCode() ?? 'NGN';
        $money = fn ($value): string => \App\Support\PricingRegions::format(round((float) $value), $currencyCode);
        $hour = (int) now()->displayTz()->format('G');
        $greeting = $hour < 12 ? __('Good morning') : ($hour < 17 ? __('Good afternoon') : __('Good evening'));
        $firstName = \Illuminate\Support\Str::before($user->name, ' ');

        // 2026-12-27: the tenant admin's own platform subscription.
        $platformSub = $user->isTenantAdmin() ? $user->tenant?->currentBillingSubscription : null;
        $subCard = $user->isTenantAdmin()
            ? \App\Support\SubscriptionTimeline::summary($platformSub, $platformSub?->billingPlan?->name, route('admin.billing.index'))
            : null;
        // 2026-12-28: pay-by-transfer details, only once payment is due.
        $offlinePayment = ($subCard && in_array($subCard['state'], ['lapsed', 'ending_soon', 'none'], true))
            ? app(\App\Services\OfflineBillingPaymentService::class)->detailsFor($user->tenant, $platformSub?->billingPlan)
            : null;
        $subTone = match ($subCard['state'] ?? null) {
            'lapsed' => 'border-red-200 bg-red-50 text-red-900 dark:border-red-900 dark:bg-red-950/40 dark:text-red-200',
            'ending_soon' => 'border-amber-200 bg-amber-50 text-amber-900 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-200',
            default => 'border-zinc-200 bg-white text-zinc-900 dark:border-zinc-800 dark:bg-zinc-900 dark:text-zinc-100',
        };
        $subEnds = !empty($subCard['ends_at']) ? \Illuminate\Support\Carbon::parse($subCard['ends_at'])->displayTz()->format('j M Y') : null;
        $subDays = $subCard['days_left'] ?? null;
        $subLine = match ($subCard['state'] ?? 'none') {
            'none' => __('No active subscription. Choose a plan to keep selling.'),
            'lapsed' => ($subCard['is_trial']
                ? ($subEnds ? __('Your free trial ended on :date. Some features are paused until you renew.', ['date' => $subEnds]) : __('Your free trial ended. Some features are paused until you renew.'))
                : ($subEnds ? __('Your subscription ended on :date. Some features are paused until you renew.', ['date' => $subEnds]) : __('Your subscription ended. Some features are paused until you renew.'))),
            default => (function () use ($subCard, $subDays, $subEnds): string {
                $when = $subDays === 0 ? __('today') : ($subDays === 1 ? __('tomorrow') : trans_choice('in :count day|in :count days', (int) $subDays));
                $line = $subCard['is_trial'] ? __('Free trial ends :when', ['when' => $when]) : __('Renews :when', ['when' => $when]);

                return $line.($subEnds ? ' ('.$subEnds.')' : '').'.';
            })(),
        };

        $tiles = array_values(array_filter([
            ['label' => __('Sales this month'), 'value' => $money($monthFinanceSummary['gross_sales']), 'icon' => 'banknotes', 'route' => $can('admin.reports.sales') ? route('admin.reports.sales') : null],
            ['label' => __('Users online'), 'value' => number_format($onlineUserCount), 'icon' => 'users', 'route' => $can('admin.subscriptions.index') ? route('admin.subscriptions.index', ['status' => 'active']) : null],
            $can('admin.routers.index') ? ['label' => __('Routers online'), 'value' => $onlineRouterCount.' / '.$routerCount, 'icon' => 'signal', 'route' => route('admin.routers.index')] : null,
            $can('admin.packages.index') ? ['label' => __('Active plans'), 'value' => number_format($activePackageCount), 'icon' => 'rectangle-stack', 'route' => route('admin.packages.index')] : null,
        ]));

        $attentionRows = array_values(array_filter([
            ($attention['offline_router_count'] ?? 0) > 0 && $can('admin.routers.index')
                ? ['label' => $attention['offline_router_count'].' router(s) offline', 'hint' => __('Customers on them can\'t connect'), 'icon' => 'signal-slash', 'tone' => 'red', 'route' => route('admin.routers.index', ['status' => 'offline'])] : null,
            ($attention['payment_attention_count'] ?? 0) > 0 && $can('admin.payments.index')
                ? ['label' => $attention['payment_attention_count'].' payment(s) need attention', 'hint' => __('Last 24 hours'), 'icon' => 'exclamation-triangle', 'tone' => 'red', 'route' => route('admin.payments.index', ['status' => 'pending'])] : null,
            ($attention['vouchers_awaiting_redemption'] ?? 0) > 0 && $can('admin.vouchers.index')
                ? ['label' => $attention['vouchers_awaiting_redemption'].' paid voucher(s) not used yet', 'hint' => $money($attention['vouchers_awaiting_redemption_value'] ?? 0).' paid', 'icon' => 'ticket', 'tone' => 'amber', 'route' => route('admin.vouchers.index', ['status' => 'awaiting_redemption'])] : null,
            ($attention['hotspot_due_soon'] ?? 0) > 0 && $can('admin.subscriptions.index')
                ? ['label' => $attention['hotspot_due_soon'].' hotspot plan(s) ending today', 'hint' => __('Within 24 hours'), 'icon' => 'clock', 'tone' => 'amber', 'route' => route('admin.subscriptions.index', ['status' => 'expiring_soon'])] : null,
            ($attention['pppoe_due_soon'] ?? 0) > 0 && $can('admin.pppoe-subscribers.index')
                ? ['label' => $attention['pppoe_due_soon'].' PPPoE subscriber(s) due', 'hint' => __('Within 7 days'), 'icon' => 'clock', 'tone' => 'amber', 'route' => route('admin.pppoe-subscribers.index', ['status' => 'expiring_soon'])] : null,
            ($attention['pos_due_soon'] ?? 0) > 0 && $can('admin.pos-devices.index')
                ? ['label' => $attention['pos_due_soon'].' POS device(s) due', 'hint' => __('Within 7 days'), 'icon' => 'clock', 'tone' => 'amber', 'route' => route('admin.pos-devices.index', ['status' => 'expiring_soon'])] : null,
        ]));

        $actions = array_values(array_filter([
            $can('admin.vouchers.index') ? ['label' => __('New voucher batch'), 'icon' => 'ticket', 'route' => route('admin.vouchers.index', ['open' => 'create'])] : null,
            $can('admin.packages.index') ? ['label' => __('New plan'), 'icon' => 'rectangle-stack', 'route' => route('admin.packages.index', ['open' => 'create'])] : null,
            ($user->isTenantAdmin() || $user->isSuperAdmin()) && $can('admin.routers.index') ? ['label' => __('Add router'), 'icon' => 'signal', 'route' => route('admin.routers.index', ['open' => 'create'])] : null,
        ]));

        $trend = collect($dailySalesTrend);
        $trendMax = max(1, (float) $trend->max('total'));
        $launchSteps = collect($tenantLaunchChecklist ?? []);
        $launchDone = $launchSteps->where('complete', true)->count();
        $statusTone = fn (?string $status): string => match ($status) {
            'Online' => 'bg-emerald-500',
            'Offline' => 'bg-red-500',
            'Recently seen' => 'bg-sky-500',
            default => 'bg-zinc-400',
        };
    @endphp

    <div class="space-y-6">
        @include('admin.partials.dashboard-filter')

        <section class="rounded-3xl p-5 text-white sm:p-6" style="background: linear-gradient(135deg, var(--brand), color-mix(in oklab, var(--brand) 65%, #000));">
            <p class="text-sm opacity-80">{{ now()->displayTz()->format('l, j F') }}</p>
            <h2 class="mt-1 text-2xl font-bold tracking-tight sm:text-3xl">{{ $greeting }}, {{ $firstName }}</h2>
            <p class="mt-1 text-sm opacity-80">{{ $user->tenant?->company_name ?? config('app.name') }}</p>
            @if ($launchSteps->isNotEmpty() && $launchDone < $launchSteps->count())
                <div class="mt-4 rounded-2xl bg-white/15 p-3 text-sm">
                    <div class="flex items-center justify-between gap-3">
                        <span class="font-medium">{{ __('Getting set up: :done of :total done', ['done' => $launchDone, 'total' => $launchSteps->count()]) }}</span>
                        <span>{{ (int) round($launchDone / max(1, $launchSteps->count()) * 100) }}%</span>
                    </div>
                    <div class="mt-2 h-1.5 overflow-hidden rounded-full bg-white/25">
                        <div class="h-full rounded-full bg-white" style="width: {{ (int) round($launchDone / max(1, $launchSteps->count()) * 100) }}%"></div>
                    </div>
                    @foreach ($launchSteps->where('complete', false)->take(1) as $step)
                        <a href="{{ route($step['route']) }}" wire:navigate class="mt-3 inline-flex items-center gap-1 font-semibold underline-offset-2 hover:underline">
                            Next: {{ $step['label'] }} <flux:icon.chevron-right variant="micro" />
                        </a>
                    @endforeach
                </div>
            @endif
        </section>

        @if ($subCard)
            <section class="flex flex-col gap-3 rounded-2xl border p-4 sm:flex-row sm:items-center sm:justify-between {{ $subTone }}">
                <div class="flex items-start gap-3">
                    <flux:icon name="credit-card" class="mt-0.5 size-5 shrink-0" />
                    <div>
                        <p class="text-sm font-semibold">{{ $subCard['plan'] ?? 'Subscription' }}{{ $subCard['is_trial'] ? ' · Free trial' : '' }}</p>
                        <p class="text-sm opacity-80">{{ $subLine }}</p>
                    </div>
                </div>
                <flux:button size="sm" :variant="in_array($subCard['state'], ['lapsed', 'ending_soon', 'none'], true) ? 'primary' : 'ghost'" href="{{ $subCard['renew_url'] }}" wire:navigate>
                    {{ in_array($subCard['state'], ['lapsed', 'none'], true) ? __('Renew now') : __('Manage') }}
                </flux:button>
            </section>
            @include('admin.partials.offline-billing-payment', ['offlinePayment' => $offlinePayment])
        @endif

        {{-- Stat tiles --}}
        <section class="grid grid-cols-2 gap-3 lg:grid-cols-4">
            @foreach ($tiles as $tile)
                <a @if ($tile['route']) href="{{ $tile['route'] }}" wire:navigate @endif
                    class="block rounded-2xl bg-white p-4 ring-1 ring-zinc-200/70 transition dark:bg-zinc-900 dark:ring-zinc-800 {{ $tile['route'] ? 'hover:ring-zinc-300 dark:hover:ring-zinc-700' : '' }}">
                    <span class="grid size-9 place-items-center rounded-full" style="background: color-mix(in oklab, var(--brand) 14%, transparent); color: var(--brand-ink);">
                        <x-dynamic-component :component="'flux::icon.'.$tile['icon']" variant="mini" />
                    </span>
                    <p class="mt-3 truncate text-xl font-extrabold tracking-tight sm:text-2xl">{{ $tile['value'] }}</p>
                    <p class="truncate text-sm text-zinc-500 dark:text-zinc-400">{{ $tile['label'] }}</p>
                </a>
            @endforeach
        </section>

        <div class="grid gap-6 lg:grid-cols-5">
            <div class="space-y-6 lg:col-span-3">
                {{-- Needs attention --}}
                <section class="rounded-2xl bg-white ring-1 ring-zinc-200/70 dark:bg-zinc-900 dark:ring-zinc-800">
                    <h2 class="px-5 pt-4 text-base font-semibold">{{ __('Needs your attention') }}</h2>
                    @if ($attentionRows === [])
                        <p class="flex items-center gap-2 px-5 pb-5 pt-2 text-sm text-zinc-500">
                            <flux:icon.check-circle variant="mini" class="text-emerald-500" /> {{ __('All good. Nothing needs you right now.') }}
                        </p>
                    @else
                        <ul class="mt-2 divide-y divide-zinc-100 dark:divide-zinc-800">
                            @foreach ($attentionRows as $row)
                                <li>
                                    <a href="{{ $row['route'] }}" wire:navigate class="flex items-center gap-3 px-5 py-3 hover:bg-zinc-50 dark:hover:bg-zinc-800/50">
                                        <span class="grid size-9 shrink-0 place-items-center rounded-full {{ $row['tone'] === 'red' ? 'bg-red-50 text-red-600 dark:bg-red-950/50 dark:text-red-300' : 'bg-amber-50 text-amber-600 dark:bg-amber-950/50 dark:text-amber-300' }}">
                                            <x-dynamic-component :component="'flux::icon.'.$row['icon']" variant="mini" />
                                        </span>
                                        <span class="min-w-0 flex-1">
                                            <span class="block truncate font-medium">{{ $row['label'] }}</span>
                                            <span class="block truncate text-sm text-zinc-500">{{ $row['hint'] }}</span>
                                        </span>
                                        <flux:icon.chevron-right variant="mini" class="text-zinc-400" />
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </section>

                {{-- Sales --}}
                <section class="rounded-2xl bg-white p-5 ring-1 ring-zinc-200/70 dark:bg-zinc-900 dark:ring-zinc-800">
                    <div class="flex items-baseline justify-between gap-3">
                        <h2 class="text-base font-semibold">Sales, {{ $monthFinanceSummary['period'] }}</h2>
                        @if ($can('admin.reports.sales'))
                            <a href="{{ route('admin.reports.sales') }}" wire:navigate class="text-sm font-medium" style="color: var(--brand-ink)">{{ __('Report') }}</a>
                        @endif
                    </div>
                    <dl class="mt-4 grid grid-cols-2 gap-4 sm:grid-cols-4">
                        <div><dt class="text-xs text-zinc-500">{{ __('Gross') }}</dt><dd class="text-lg font-bold">{{ $money($monthFinanceSummary['gross_sales']) }}</dd></div>
                        <div><dt class="text-xs text-zinc-500">{{ __('After fees') }}</dt><dd class="text-lg font-bold">{{ $money($monthFinanceSummary['tenant_net']) }}</dd></div>
                        <div><dt class="text-xs text-zinc-500">{{ __('Expenses') }}</dt><dd class="text-lg font-bold">{{ $money($monthFinanceSummary['expenses']) }}</dd></div>
                        <div><dt class="text-xs text-zinc-500">{{ __('Profit') }}</dt><dd class="text-lg font-bold {{ $monthFinanceSummary['profit'] < 0 ? 'text-red-600' : '' }}">{{ $money($monthFinanceSummary['profit']) }}</dd></div>
                    </dl>
                    <div class="mt-5">
                        <p class="text-xs text-zinc-500">{{ __('Last 7 days') }}</p>
                        <div class="mt-2 flex h-24 items-end gap-2">
                            @foreach ($trend as $day)
                                <div class="flex flex-1 flex-col items-center gap-1" title="{{ \Illuminate\Support\Carbon::parse($day['date'])->format('D j M') }}: {{ $money($day['total']) }}">
                                    <div class="w-full rounded-t-lg" style="height: {{ max(4, (int) round($day['total'] / $trendMax * 80)) }}px; background: var(--brand); opacity: {{ $loop->last ? '1' : '0.45' }};"></div>
                                    <span class="text-[10px] text-zinc-500">{{ \Illuminate\Support\Carbon::parse($day['date'])->format('D') }}</span>
                                </div>
                            @endforeach
                        </div>
                    </div>
                </section>
            </div>

            <div class="space-y-6 lg:col-span-2">
                {{-- Quick actions --}}
                @if ($actions !== [])
                    <section class="rounded-2xl bg-white p-5 ring-1 ring-zinc-200/70 dark:bg-zinc-900 dark:ring-zinc-800">
                        <h2 class="text-base font-semibold">{{ __('Quick actions') }}</h2>
                        <div class="mt-3 grid gap-2">
                            @foreach ($actions as $action)
                                <a href="{{ $action['route'] }}" wire:navigate class="flex items-center gap-3 rounded-xl px-3 py-2.5 font-medium transition hover:opacity-90" style="background: color-mix(in oklab, var(--brand) 10%, transparent); color: var(--brand-ink);">
                                    <x-dynamic-component :component="'flux::icon.'.$action['icon']" variant="mini" />
                                    {{ $action['label'] }}
                                </a>
                            @endforeach
                        </div>
                    </section>
                @endif

                {{-- Routers --}}
                @if ($can('admin.routers.index'))
                    <section class="rounded-2xl bg-white ring-1 ring-zinc-200/70 dark:bg-zinc-900 dark:ring-zinc-800">
                        <div class="flex items-baseline justify-between gap-3 px-5 pt-4">
                            <h2 class="text-base font-semibold">{{ __('Routers') }}</h2>
                            <a href="{{ route('admin.routers.index') }}" wire:navigate class="text-sm font-medium" style="color: var(--brand-ink)">{{ __('See all') }}</a>
                        </div>
                        @if ($routerHealth->isEmpty())
                            <p class="px-5 pb-5 pt-2 text-sm text-zinc-500">{{ __('No routers yet.') }}</p>
                        @else
                            <ul class="mt-2 divide-y divide-zinc-100 dark:divide-zinc-800">
                                @foreach ($routerHealth as $router)
                                    <li class="flex items-center gap-3 px-5 py-3">
                                        <span class="size-2.5 shrink-0 rounded-full {{ $statusTone($router->detected_status) }}" aria-hidden="true"></span>
                                        <span class="min-w-0 flex-1">
                                            <span class="block truncate font-medium">{{ $router->name }}</span>
                                            <span class="block truncate text-xs text-zinc-500">{{ $router->detected_status ?? 'Unknown' }} · {{ $router->last_seen_at?->diffForHumans() ?? 'never seen' }}</span>
                                        </span>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </section>
                @endif

                {{-- Recent access --}}
                @if ($recentSubscriptions->isNotEmpty())
                    <section class="rounded-2xl bg-white ring-1 ring-zinc-200/70 dark:bg-zinc-900 dark:ring-zinc-800">
                        <h2 class="px-5 pt-4 text-base font-semibold">{{ __('Recent customers') }}</h2>
                        <ul class="mt-2 divide-y divide-zinc-100 dark:divide-zinc-800">
                            @foreach ($recentSubscriptions as $subscription)
                                <li class="flex items-center justify-between gap-3 px-5 py-3 text-sm">
                                    <span class="min-w-0">
                                        <span class="block truncate font-medium">{{ $subscription->package?->name ?? 'Plan' }}</span>
                                        <span class="block truncate text-xs text-zinc-500">{{ $subscription->shop?->name }}</span>
                                    </span>
                                    <span class="shrink-0 text-xs text-zinc-500">{{ $subscription->created_at?->diffForHumans() }}</span>
                                </li>
                            @endforeach
                        </ul>
                    </section>
                @endif

            </div>
        </div>
        <p class="text-center">
            <a href="{{ route('admin.dashboard', array_filter(['view' => 'full', 'tenant_id' => $dashboardFilter['tenant_id'] ?? null, 'shop_id' => $dashboardFilter['shop_id'] ?? null])) }}" wire:navigate class="text-sm font-medium" style="color: var(--brand-ink)">{{ __('See the full dashboard') }}</a>
        </p>
    </div>
</x-layouts.admin>
