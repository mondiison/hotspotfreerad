@props(['title' => null, 'heading' => null, 'subheading' => null])
@php
    // Web redesign (2026-12-26): the mobile app's frame on the web. Five
    // tabs (Home, Vouchers, Plans, Routers, More) as a side rail on a laptop
    // and a bottom bar on a phone; see App\Support\AppShell.
    $user = auth()->user();
    $tabs = \App\Support\AppShell::tabs($user);
    $brand = \App\Support\AppShell::brandColor($user);
    $pageTitle = $heading ?? $title ?? 'Home';
    $roleLabel = $user->isSuperAdmin() ? 'Platform admin' : ($user->isTenantStaff() ? 'Operator' : ($user->isClient() ? 'Client' : 'Tenant admin'));
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="{{ $brand }}">
    <title>{{ $title ?? config('app.name') }}</title>
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=inter:400,500,600,700,800&display=swap" rel="stylesheet">
    @include('partials.brand-head')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @fluxAppearance
    <style>[x-cloak] { display: none !important; }</style>
</head>
<body class="ui-v2 min-h-screen overflow-x-hidden bg-zinc-50 text-zinc-900 antialiased dark:bg-zinc-950 dark:text-zinc-100" style="--brand: {{ $brand }};">
    {{-- Side rail (laptop) --}}
    <aside class="fixed inset-y-0 left-0 z-40 hidden w-24 flex-col items-center border-r border-zinc-200/70 bg-white py-5 lg:flex dark:border-zinc-800 dark:bg-zinc-900">
        <a href="{{ $tabs[0]['route'] ? route($tabs[0]['route']) : '#' }}" wire:navigate class="ui-v2-mark mb-6 grid size-11 place-items-center rounded-2xl text-sm font-bold text-white" title="{{ config('app.name') }}">
            <x-brand.symbol variant="white" class="size-7" />
        </a>
        <nav class="flex w-full flex-1 flex-col items-center gap-1 px-2" aria-label="{{ __('Main') }}">
            @foreach ($tabs as $tab)
                <a href="{{ route($tab['route']) }}" wire:navigate
                    class="ui-v2-tab group flex w-full flex-col items-center gap-1 rounded-2xl py-2 text-[11px] font-medium {{ $tab['active'] ? 'is-active' : 'text-zinc-500 hover:text-zinc-900 dark:text-zinc-400 dark:hover:text-zinc-100' }}"
                    @if ($tab['active']) aria-current="page" @endif>
                    <span class="ui-v2-pill grid h-8 w-14 place-items-center rounded-full">
                        <x-dynamic-component :component="'flux::icon.'.$tab['icon']" class="size-5" />
                    </span>
                    {{ __($tab['label']) }}
                </a>
            @endforeach
        </nav>
    </aside>

    <div class="min-w-0 lg:pl-24">
        <header class="sticky top-0 z-30 border-b border-zinc-200/60 bg-zinc-50/85 backdrop-blur dark:border-zinc-800/60 dark:bg-zinc-950/85" x-data="{ menu: false }">
            <div class="mx-auto flex max-w-6xl flex-wrap items-center gap-3 px-4 py-3 lg:px-8">
                <div class="min-w-0 flex-1">
                    <h1 class="truncate text-xl font-bold tracking-tight sm:text-2xl">{{ $pageTitle }}</h1>
                    @isset($subheading)
                        <p class="hidden truncate text-sm text-zinc-500 sm:block dark:text-zinc-400">{{ $subheading }}</p>
                    @endisset
                </div>

                @isset($action)
                    <div class="order-last w-full sm:order-none sm:w-auto">{{ $action }}</div>
                @endisset

                <flux:dropdown x-data align="end">
                    <flux:button variant="subtle" square aria-label="{{ __('Colour scheme') }}">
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

                @unless ($user->isClient())
                    <livewire:admin.notification-bell />
                @endunless

                <div class="relative" @keydown.escape.window="menu = false">
                    <button type="button" @click="menu = ! menu" class="grid size-10 place-items-center overflow-hidden rounded-full bg-zinc-200 text-xs font-semibold dark:bg-zinc-800" aria-label="{{ __('Account menu') }}" title="{{ $user->name }}">
                        @if (method_exists($user, 'avatarUrl') && $user->avatarUrl())
                            <img src="{{ $user->avatarUrl() }}" alt="" class="size-full object-cover">
                        @else
                            {{ method_exists($user, 'initials') ? $user->initials() : mb_substr($user->name, 0, 1) }}
                        @endif
                    </button>
                    <div x-cloak x-show="menu" x-transition.origin.top.right @click.outside="menu = false"
                        class="absolute right-0 z-50 mt-2 w-64 rounded-2xl border border-zinc-200 bg-white p-2 text-sm shadow-xl dark:border-zinc-700 dark:bg-zinc-900">
                        <div class="px-3 py-2">
                            <p class="truncate font-semibold">{{ $user->name }}</p>
                            <p class="truncate text-xs text-zinc-500">{{ $user->email }}</p>
                            <p class="mt-1 text-xs text-zinc-500">{{ $roleLabel }}</p>
                        </div>
                        @unless ($user->isClient())
                            <a href="{{ route('admin.profile.edit') }}" wire:navigate class="flex items-center gap-3 rounded-xl px-3 py-2 hover:bg-zinc-100 dark:hover:bg-zinc-800"><flux:icon.user-circle class="size-4" /> {{ __('Profile') }}</a>
                            <a href="{{ route('admin.passkeys.index') }}" wire:navigate class="flex items-center gap-3 rounded-xl px-3 py-2 hover:bg-zinc-100 dark:hover:bg-zinc-800"><flux:icon.key class="size-4" /> {{ __('Passkeys') }}</a>
                            @if ($user->isTenantAdmin() && $user->tenant)
                                <a href="{{ $user->tenant->publicUrl() }}" target="_blank" class="flex items-center gap-3 rounded-xl px-3 py-2 hover:bg-zinc-100 dark:hover:bg-zinc-800"><flux:icon.arrow-top-right-on-square class="size-4" /> {{ __('Public page') }}</a>
                            @endif
                        @endunless
                        <form method="POST" action="{{ route('look.toggle') }}" class="mt-1 border-t border-zinc-100 pt-1 dark:border-zinc-800">
                            @csrf
                            <button class="flex w-full items-center gap-3 rounded-xl px-3 py-2 text-left hover:bg-zinc-100 dark:hover:bg-zinc-800"><flux:icon.sparkles class="size-4" /> {{ __('Back to the classic look') }}</button>
                        </form>
                        <form method="POST" action="{{ route('logout') }}">
                            @csrf
                            <button class="flex w-full items-center gap-3 rounded-xl px-3 py-2 text-left text-red-600 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-950/40"><flux:icon.arrow-left-start-on-rectangle class="size-4" /> {{ __('Sign out') }}</button>
                        </form>
                    </div>
                </div>
            </div>
        </header>

        <main class="mx-auto min-w-0 max-w-6xl px-4 pb-10 pt-5 lg:px-8">
            <div wire:loading.delay.longest.flex class="pointer-events-none fixed inset-0 z-40 hidden items-start justify-center pt-32">
                <flux:icon icon="loading" class="size-8 text-zinc-400" />
            </div>

            @isset($subheading)
                <p class="mb-4 text-sm text-zinc-500 sm:hidden dark:text-zinc-400">{{ $subheading }}</p>
            @endisset

            @if (session('status'))
                <div class="mb-5 rounded-2xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800 dark:border-emerald-900 dark:bg-emerald-950/40 dark:text-emerald-300">{{ session('status') }}</div>
            @endif
            @if ($errors->any())
                <div class="mb-5 rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800 dark:border-red-900 dark:bg-red-950/40 dark:text-red-300">
                    @if ($user->isClient())
                        @foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach
                    @else
                        <p class="font-medium">{{ __('Please fix the highlighted fields.') }}</p>
                    @endif
                </div>
            @endif

            {{ $slot }}
        </main>

        <x-site-footer class="mt-6 pb-24 lg:pb-0" />
    </div>

    {{-- Bottom tab bar (phone) --}}
    <nav class="fixed inset-x-0 bottom-0 z-40 border-t border-zinc-200 bg-white/95 pb-[env(safe-area-inset-bottom)] backdrop-blur lg:hidden dark:border-zinc-800 dark:bg-zinc-900/95" aria-label="{{ __('Main') }}">
        <div class="mx-auto grid max-w-lg" style="grid-template-columns: repeat({{ count($tabs) }}, minmax(0, 1fr));">
            @foreach ($tabs as $tab)
                <a href="{{ route($tab['route']) }}" wire:navigate
                    class="ui-v2-tab flex flex-col items-center gap-1 py-2 text-[11px] font-medium {{ $tab['active'] ? 'is-active' : 'text-zinc-500 dark:text-zinc-400' }}"
                    @if ($tab['active']) aria-current="page" @endif>
                    <span class="ui-v2-pill grid h-8 w-14 place-items-center rounded-full">
                        <x-dynamic-component :component="'flux::icon.'.$tab['icon']" class="size-5" />
                    </span>
                    {{ __($tab['label']) }}
                </a>
            @endforeach
        </div>
    </nav>

    @persist('toast')
        <flux:toast />
    @endpersist

    @fluxScripts
</body>
</html>
