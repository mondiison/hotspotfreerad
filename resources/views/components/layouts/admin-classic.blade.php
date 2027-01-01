<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title ?? config('app.name') }}</title>
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=inter:400,500,600,700,800&display=swap" rel="stylesheet">
    @include('partials.brand-head')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @fluxAppearance
    <style>[x-cloak] { display: none !important; }</style>
</head>
<body
    class="min-h-screen overflow-x-hidden bg-zinc-100 text-zinc-950 antialiased dark:bg-zinc-950 dark:text-zinc-100"
    x-data="{
        mobileSidebarOpen: false,
        sidebarCollapsed: localStorage.getItem('adminSidebarCollapsed') === '1',
        setSidebarCollapsed(value) {
            this.sidebarCollapsed = value;
            localStorage.setItem('adminSidebarCollapsed', value ? '1' : '0');
        },
        headerAccountMenuOpen: false,
    }"
>
    <div class="min-h-screen max-w-full overflow-x-hidden lg:flex">
        <div
            x-cloak
            x-show="mobileSidebarOpen"
            x-transition.opacity
            @click="mobileSidebarOpen = false"
            class="fixed inset-0 z-30 bg-zinc-950/40 lg:hidden"
        ></div>

        <aside
            class="fixed inset-y-0 left-0 z-40 flex w-72 flex-col border-r border-zinc-200 bg-white px-5 py-6 transition-all duration-200 lg:static lg:translate-x-0 dark:border-zinc-800 dark:bg-zinc-900"
            :class="{
                '-translate-x-full': ! mobileSidebarOpen,
                'translate-x-0': mobileSidebarOpen,
                'lg:w-20 lg:px-3': sidebarCollapsed,
                'lg:w-64 lg:px-5': ! sidebarCollapsed,
            }"
        >
            <div class="flex items-start justify-between gap-4">
                <a href="{{ route('admin.dashboard') }}" wire:navigate class="flex min-w-0 items-center gap-3" title="{{ config('app.name') }}">
                    <x-brand.symbol class="h-10 w-10 shrink-0" />
                    <span class="min-w-0" :class="{ 'lg:hidden': sidebarCollapsed }">
                        <span class="block truncate text-lg font-semibold">{{ config('app.name') }}</span>
                        <span class="mt-1 block truncate text-sm text-zinc-500 dark:text-zinc-400">{{ __('Wi-Fi billing') }}</span>
                    </span>
                </a>

                <button type="button" @click="mobileSidebarOpen = false" class="rounded-md border border-zinc-200 p-2 text-zinc-600 hover:bg-zinc-100 lg:hidden dark:border-zinc-700 dark:text-zinc-400 dark:hover:bg-zinc-800" aria-label="{{ __('Close navigation') }}">
                    <span aria-hidden="true">{{ __('×') }}</span>
                </button>

                <button
                    type="button"
                    @click="setSidebarCollapsed(! sidebarCollapsed)"
                    class="hidden rounded-md border border-zinc-200 p-2 text-zinc-600 hover:bg-zinc-100 lg:block dark:border-zinc-700 dark:text-zinc-400 dark:hover:bg-zinc-800"
                    :class="{ 'lg:mx-auto': sidebarCollapsed }"
                    aria-label="{{ __('Collapse navigation') }}"
                >
                    <flux:icon.chevron-left x-show="! sidebarCollapsed" class="size-4" />
                    <flux:icon.chevron-right x-show="sidebarCollapsed" class="size-4" />
                </button>
            </div>

            <nav class="mt-8 space-y-1 text-sm">
                @php
                    // Settings-area route patterns -- the single source of truth for both
                    // (a) which sidebar mode renders (primary 6-item list vs. the settings
                    // sub-nav below) and (b) the Settings landing page's own card visibility
                    // (see NavGroups::visibleSettingsGroups(), the actual link groups live
                    // there so this file and the landing page can't drift out of sync).
                    $settingsRoutePatterns = [
                        'admin.setup.*',
                        'admin.shops.*',
                        'admin.routers.*',
                        'admin.topology.*',
                        'admin.packages.*',
                        'admin.billing.*',
                        'admin.payment-settings.*',
                        'admin.wallet-withdrawals.*',
                        'admin.expenses.*',
                        'admin.expense-categories.*',
                        'admin.users.*',
                        'admin.brand.*',
                        'admin.tenants.*',
                        'admin.security.*',
                        'admin.security-activity.*',
                        'admin.tools.*',
                        'admin.docs.*',
                        'admin.router-catalog.*',
                        'admin.testimonials.*',
                        'admin.email-settings.*',
                        'admin.hotspot-template.*',
                        'admin.content-filter.*',
                    ];

                    $isSettingsArea = request()->routeIs($settingsRoutePatterns);

                    $primaryLinks = [
                        ['label' => __('Dashboard'), 'route' => 'admin.dashboard', 'icon' => 'squares-2x2'],
                        ['label' => __('Transactions'), 'route' => \App\Support\NavGroups::firstReachableRouteFor(auth()->user(), 'transactions') ?? 'admin.payments.index', 'icon' => 'banknotes', 'active_pattern' => ['admin.payments.*', 'admin.reports.*']],
                        ['label' => __('Vouchers'), 'route' => 'admin.vouchers.index', 'icon' => 'ticket'],
                        ['label' => __('Access'), 'route' => \App\Support\NavGroups::firstReachableRouteFor(auth()->user(), 'access') ?? 'admin.subscriptions.index', 'icon' => 'key', 'active_pattern' => ['admin.subscriptions.*', 'admin.pppoe-subscribers.*', 'admin.pos-devices.*', 'admin.trusted-wifi-devices.*']],
                        ['label' => __('Wallet'), 'route' => 'admin.wallet.index', 'icon' => 'wallet', 'tenant_admin' => true],
                        ['label' => __('Settings'), 'route' => 'admin.settings.index', 'icon' => 'cog-6-tooth', 'active_pattern' => $settingsRoutePatterns],
                    ];

                    $visibleFor = fn (array $link): bool => \App\Support\NavGroups::linkVisibleFor(auth()->user(), $link);

                    $sectionPatternFor = fn (string $route): string => $route === 'admin.dashboard'
                        ? $route
                        : \Illuminate\Support\Str::beforeLast($route, '.').'.*';
                @endphp

                @if ($isSettingsArea)
                    <a
                        href="{{ route('admin.settings.index') }}"
                        wire:navigate
                        class="mb-2 flex items-center gap-2 rounded-md px-3 py-2 text-zinc-500 hover:bg-zinc-100 hover:text-zinc-800 dark:text-zinc-400 dark:hover:bg-zinc-800 dark:hover:text-zinc-100"
                        :class="{ 'lg:justify-center': sidebarCollapsed }"
                    >
                        <flux:icon.arrow-left class="size-4 shrink-0" />
                        <span :class="{ 'lg:hidden': sidebarCollapsed }">{{ __('Back to Settings') }}</span>
                    </a>

                    @foreach (\App\Support\NavGroups::visibleSettingsGroups(auth()->user()) as $group)
                        @php($visibleLinks = collect($group['links']))
                        @php($groupActive = $visibleLinks->contains(fn ($link) => request()->routeIs($sectionPatternFor($link['route']))))

                        <div class="pt-3" x-data="{ groupOpen: {{ $groupActive ? 'true' : 'false' }} }">
                            <button
                                type="button"
                                @click="groupOpen = ! groupOpen"
                                class="flex w-full items-center justify-between rounded-md px-3 py-1.5 text-xs font-semibold tracking-wide text-zinc-400 uppercase hover:text-zinc-600 dark:text-zinc-500 dark:hover:text-zinc-300"
                                :class="{ 'lg:justify-center lg:px-0': sidebarCollapsed }"
                            >
                                <span :class="{ 'lg:hidden': sidebarCollapsed }">{{ __($group['label']) }}</span>
                                <span class="hidden text-zinc-300 dark:text-zinc-600" :class="{ 'lg:block': sidebarCollapsed }">{{ __('···') }}</span>
                                <flux:icon.chevron-down class="size-3.5 shrink-0 transition-transform" x-bind:class="{ '-rotate-90': ! groupOpen, 'lg:hidden': sidebarCollapsed }" />
                            </button>

                            <div x-show="groupOpen || sidebarCollapsed" x-transition.opacity.duration.150ms class="mt-1 space-y-1">
                                @foreach ($visibleLinks as $link)
                                    @php($active = request()->routeIs($sectionPatternFor($link['route'])))
                                    <a
                                        href="{{ route($link['route']) }}"
                                        wire:navigate
                                        title="{{ __($link['label']) }}"
                                        class="flex items-center gap-3 rounded-md px-3 py-2 {{ $active ? 'bg-zinc-950 text-white dark:bg-zinc-800' : 'text-zinc-700 hover:bg-zinc-100 dark:text-zinc-300 dark:hover:bg-zinc-800' }}"
                                        :class="{ 'lg:justify-center': sidebarCollapsed }"
                                    >
                                        <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-md {{ $active ? 'bg-white/10' : 'bg-zinc-100 dark:bg-zinc-800' }}">
                                            <x-dynamic-component :component="'flux::icon.'.$link['icon']" class="size-4" />
                                        </span>
                                        <span :class="{ 'lg:hidden': sidebarCollapsed }">{{ __($link['label']) }}</span>
                                    </a>
                                @endforeach
                            </div>
                        </div>
                    @endforeach
                @else
                    @foreach ($primaryLinks as $link)
                        @continue(! $visibleFor($link))
                        @php($active = request()->routeIs($link['active_pattern'] ?? $sectionPatternFor($link['route'])))
                        <a
                            href="{{ route($link['route']) }}"
                            wire:navigate
                            title="{{ __($link['label']) }}"
                            class="flex items-center gap-3 rounded-md px-3 py-2 {{ $active ? 'bg-zinc-950 text-white dark:bg-zinc-800' : 'text-zinc-700 hover:bg-zinc-100 dark:text-zinc-300 dark:hover:bg-zinc-800' }}"
                            :class="{ 'lg:justify-center': sidebarCollapsed }"
                        >
                            <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-md {{ $active ? 'bg-white/10' : 'bg-zinc-100 dark:bg-zinc-800' }}">
                                <x-dynamic-component :component="'flux::icon.'.$link['icon']" class="size-4" />
                            </span>
                            <span :class="{ 'lg:hidden': sidebarCollapsed }">{{ __($link['label']) }}</span>
                        </a>
                    @endforeach
                @endif
            </nav>
        </aside>

        <main class="min-w-0 max-w-full flex-1 overflow-x-hidden">
            <header class="border-b border-zinc-200 bg-white px-5 py-5 lg:px-8 dark:border-zinc-800 dark:bg-zinc-900">
                <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-3">
                    <div class="flex min-w-0 items-center gap-3">
                        <button type="button" @click="mobileSidebarOpen = true" class="rounded-md border border-zinc-200 p-2 text-zinc-600 hover:bg-zinc-100 lg:hidden dark:border-zinc-700 dark:text-zinc-400 dark:hover:bg-zinc-800" aria-label="{{ __('Open navigation') }}">
                            <span aria-hidden="true">&#9776;</span>
                        </button>

                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-2">
                                <h1 class="truncate text-xl font-semibold">{{ $heading ?? $title ?? 'Dashboard' }}</h1>
                                @auth
                                    <span class="hidden sm:inline-flex">
                                        <flux:badge :color="auth()->user()->isSuperAdmin() ? 'blue' : (auth()->user()->isTenantStaff() ? 'amber' : 'green')">
                                            {{ auth()->user()->isSuperAdmin() ? 'Platform Admin' : (auth()->user()->isTenantStaff() ? 'Staff' : 'Tenant Admin') }}
                                        </flux:badge>
                                    </span>
                                @endauth
                            </div>
                            @isset($subheading)
                                <p class="mt-1 hidden text-sm text-zinc-500 sm:block dark:text-zinc-400">{{ $subheading }}</p>
                            @endisset
                        </div>
                    </div>

                    <div class="ml-auto flex shrink-0 items-center gap-2">
                        <flux:dropdown x-data align="end">
                            <flux:button variant="subtle" square aria-label="{{ __('Preferred color scheme') }}">
                                <flux:icon.sun x-show="$flux.appearance === 'light'" variant="mini" />
                                <flux:icon.moon x-show="$flux.appearance === 'dark'" variant="mini" />
                                <flux:icon.computer-desktop x-show="$flux.appearance === 'system'" variant="mini" />
                            </flux:button>
                            <flux:menu>
                                <flux:menu.item icon="sun" x-on:click="$flux.appearance = 'light'">{{ __('Light') }}</flux:menu.item>
                                <flux:menu.item icon="moon" x-on:click="$flux.appearance = 'dark'">{{ __('Dark') }}</flux:menu.item>
                                <flux:menu.item icon="computer-desktop" x-on:click="$flux.appearance = 'system'">{{ __('System') }}</flux:menu.item>
                            </flux:menu>
                        </flux:dropdown>

                        @auth
                            <livewire:admin.notification-bell />

                            <div class="relative" @keydown.escape.window="headerAccountMenuOpen = false">
                                <button
                                    type="button"
                                    @click="headerAccountMenuOpen = ! headerAccountMenuOpen"
                                    class="flex items-center gap-2 rounded-lg border border-zinc-200 bg-white p-2 text-sm hover:bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900 dark:hover:bg-zinc-800"
                                    title="{{ auth()->user()->name }}"
                                >
                                    <span class="grid h-8 w-8 place-items-center overflow-hidden rounded-md bg-zinc-950 text-xs font-semibold text-white dark:bg-zinc-100 dark:text-zinc-900">
                                        @if (auth()->user()->avatarUrl())
                                            <img src="{{ auth()->user()->avatarUrl() }}" alt="{{ auth()->user()->name }} profile photo" class="h-full w-full object-cover">
                                        @else
                                            {{ auth()->user()->initials() }}
                                        @endif
                                    </span>
                                    <span class="hidden max-w-36 truncate font-medium xl:block">{{ auth()->user()->name }}</span>
                                    <flux:icon.chevron-down class="size-4 text-zinc-500 dark:text-zinc-400" />
                                </button>

                                <div
                                    x-cloak
                                    x-show="headerAccountMenuOpen"
                                    x-transition.origin.top.right
                                    @click.outside="headerAccountMenuOpen = false"
                                    class="absolute right-0 z-50 mt-3 w-64 rounded-lg border border-zinc-200 bg-white p-2 text-sm shadow-lg dark:border-zinc-700 dark:bg-zinc-900"
                                >
                                    <div class="px-3 py-2">
                                        <p class="truncate font-medium">{{ auth()->user()->name }}</p>
                                        <p class="mt-1 truncate text-xs text-zinc-500 dark:text-zinc-400">{{ auth()->user()->email }}</p>
                                    </div>

                                    <a href="{{ route('admin.profile.edit') }}" wire:navigate class="flex items-center gap-3 rounded-md px-3 py-2 text-zinc-700 hover:bg-zinc-100 dark:text-zinc-300 dark:hover:bg-zinc-800">
                                        <flux:icon.user-circle class="size-4" />
                                        <span>{{ __('Profile') }}</span>
                                    </a>

                                    <a href="{{ route('admin.passkeys.index') }}" wire:navigate class="flex items-center gap-3 rounded-md px-3 py-2 text-zinc-700 hover:bg-zinc-100 dark:text-zinc-300 dark:hover:bg-zinc-800">
                                        <flux:icon.key class="size-4" />
                                        <span>{{ __('Passkeys') }}</span>
                                    </a>

                                    @if (auth()->user()->isTenantAdmin() && auth()->user()->tenant)
                                        <a href="{{ auth()->user()->tenant->publicUrl() }}" target="_blank" class="flex items-center gap-3 rounded-md px-3 py-2 text-zinc-700 hover:bg-zinc-100 dark:text-zinc-300 dark:hover:bg-zinc-800">
                                            <flux:icon.arrow-top-right-on-square class="size-4" />
                                            <span>{{ __('Public page') }}</span>
                                        </a>
                                    @endif

                                    <form method="POST" action="{{ route('look.toggle') }}" class="mt-1 border-t border-zinc-100 pt-1 dark:border-zinc-800">
                                        @csrf
                                        <button class="flex w-full items-center gap-3 rounded-md px-3 py-2 text-left text-zinc-700 hover:bg-zinc-100 dark:text-zinc-300 dark:hover:bg-zinc-800">
                                            <flux:icon.sparkles class="size-4" />
                                            <span>{{ __('Try the new look') }}</span>
                                        </button>
                                    </form>

                                    <form method="POST" action="{{ route('logout') }}" class="mt-1 border-t border-zinc-100 pt-1 dark:border-zinc-800">
                                        @csrf
                                        <button class="flex w-full items-center gap-3 rounded-md px-3 py-2 text-left text-red-700 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-950/40">
                                            <flux:icon.arrow-left-start-on-rectangle class="size-4" />
                                            <span>{{ __('Sign out') }}</span>
                                        </button>
                                    </form>
                                </div>
                            </div>
                        @endauth

                        @isset($action)
                            {{ $action }}
                        @endisset
                    </div>
                </div>
            </header>

            <div class="relative min-w-0 max-w-full overflow-x-hidden px-5 py-6 lg:px-8">
                <div
                    wire:loading.delay.longest.flex
                    class="pointer-events-none fixed inset-0 z-40 hidden items-start justify-center bg-white/40 pt-32 backdrop-blur-[1px] dark:bg-zinc-950/40"
                >
                    <flux:icon icon="loading" class="size-8 text-zinc-400 dark:text-zinc-500" />
                </div>

                @if (isset($subheading) || auth()->check())
                    <div class="mb-5 sm:hidden">
                        @auth
                            <flux:badge :color="auth()->user()->isSuperAdmin() ? 'blue' : (auth()->user()->isTenantStaff() ? 'amber' : 'green')">
                                {{ auth()->user()->isSuperAdmin() ? 'Platform Admin' : (auth()->user()->isTenantStaff() ? 'Staff' : 'Tenant Admin') }}
                            </flux:badge>
                        @endauth
                        @isset($subheading)
                            <p class="mt-2 text-sm text-zinc-500 dark:text-zinc-400">{{ $subheading }}</p>
                        @endisset
                    </div>
                @endif

                @if (session('status'))
                    <div class="mb-5 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800 dark:border-emerald-900 dark:bg-emerald-950/40 dark:text-emerald-300">
                        {{ session('status') }}
                    </div>
                @endif

                @if ($errors->any())
                    <div class="mb-5 rounded-md border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800 dark:border-red-900 dark:bg-red-950/40 dark:text-red-300">
                        <p class="font-medium">{{ __('Please fix the highlighted fields.') }}</p>
                    </div>
                @endif

                {{ $slot }}
            </div>

            <x-site-footer class="mt-6" />
        </main>
    </div>

    @persist('toast')
        <flux:toast />
    @endpersist

    @fluxScripts
</body>
</html>
