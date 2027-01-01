@props([
    'title',
    'eyebrow' => null,
    'heading',
    'subheading' => null,
])
{{--
    Shared sign-in layout (2026-12-27 redesign): login, forgot password, reset
    password, 2FA and change password all use it, so they look the same and
    match the landing page (Radius Teal, Night, mint, Sora headings).
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title }} - {{ config('app.name') }}</title>
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=inter:400,500,600,700|sora:400,600,700&display=swap" rel="stylesheet">
    @include('partials.brand-head')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @fluxAppearance
    <style>
        [x-cloak] { display: none !important; }
        .auth { --teal: #0F766E; --teal-600: #0D9488; --mint: #2EE9C9; --night: #0B1110; }
        .auth .font-display { font-family: 'Sora', 'Inter', ui-sans-serif, system-ui, sans-serif; }
        .auth .bg-night { background-color: var(--night); }
        .auth .text-teal { color: var(--teal); }
        .dark .auth .text-teal { color: var(--mint); }
        .auth .text-mint { color: var(--mint); }
        .auth .glow { background:
            radial-gradient(40rem 22rem at 0% 0%, color-mix(in oklab, var(--teal), transparent 50%), transparent),
            radial-gradient(30rem 20rem at 100% 100%, color-mix(in oklab, var(--mint), transparent 88%), transparent); }
        .auth .grid-lines { background-image: linear-gradient(rgba(255,255,255,.04) 1px, transparent 1px), linear-gradient(90deg, rgba(255,255,255,.04) 1px, transparent 1px); background-size: 44px 44px; mask-image: radial-gradient(ellipse at 20% 20%, #000 30%, transparent 75%); }
        .auth .auth-input { width: 100%; border-radius: .75rem; border: 1px solid #d4d4d8; background: #fff; padding: .7rem .9rem; font-size: .95rem; transition: border-color .15s, box-shadow .15s; }
        .auth .auth-input:focus { outline: none; border-color: var(--teal); box-shadow: 0 0 0 3px color-mix(in oklab, var(--teal), transparent 80%); }
        .auth .auth-input.has-error { border-color: #dc2626; }
        .dark .auth .auth-input { background: #09090b; border-color: #3f3f46; color: #f4f4f5; }
        .dark .auth .auth-input:focus { border-color: var(--mint); box-shadow: 0 0 0 3px color-mix(in oklab, var(--mint), transparent 82%); }
        .auth .btn-primary { background-color: var(--teal); color: #fff; }
        .auth .btn-primary:hover { background-color: var(--teal-600); }
        .auth .link { color: var(--teal); font-weight: 600; }
        .dark .auth .link { color: var(--mint); }
    </style>
</head>
<body class="auth min-h-screen bg-zinc-100 font-sans text-zinc-950 antialiased dark:bg-zinc-950 dark:text-zinc-100">
    <main class="flex min-h-screen items-stretch justify-center sm:items-center sm:px-6 sm:py-10">
        <section class="grid w-full max-w-5xl overflow-hidden bg-white shadow-sm dark:bg-zinc-900 sm:rounded-2xl sm:border sm:border-zinc-200 sm:dark:border-white/10 lg:min-h-[620px] lg:grid-cols-[0.95fr_1.05fr]">
            {{-- Brand panel (large screens) --}}
            <div class="bg-night relative hidden overflow-hidden p-10 text-white lg:flex lg:flex-col lg:justify-between xl:p-12">
                <div class="glow pointer-events-none absolute inset-0"></div>
                <div class="grid-lines pointer-events-none absolute inset-0"></div>

                <a href="{{ route('home') }}" class="relative flex w-fit items-center gap-2.5">
                    <x-brand.symbol variant="on-dark" class="h-9 w-9" />
                    <x-brand.wordmark class="font-display text-lg tracking-[0.08em]" />
                </a>

                <div class="relative">
                    <p class="text-mint text-xs font-semibold uppercase tracking-wider">{{ __('Wi-Fi billing for MikroTik') }}</p>
                    <h1 class="font-display mt-4 text-3xl font-bold leading-tight xl:text-4xl">{{ __('Sell Wi-Fi. Get paid.') }}<br><span class="text-mint">{{ __('Run it from your phone.') }}</span></h1>

                    <ul class="mt-10 space-y-4">
                        @foreach ([
                            ['icon' => 'ticket', 'title' => __('Vouchers in seconds'), 'body' => __('Generate, print or share codes from anywhere.')],
                            ['icon' => 'bell-alert', 'title' => __('Know when a router drops'), 'body' => __('Get an alert on your phone the moment a site goes offline.')],
                            ['icon' => 'banknotes', 'title' => __('Payments straight to you'), 'body' => __('Customers pay on the sign-in page and get online instantly.')],
                        ] as $point)
                            <li class="flex gap-3.5">
                                <span class="grid size-10 shrink-0 place-items-center rounded-xl" style="background-color: color-mix(in oklab, var(--mint), transparent 86%)">
                                    <flux:icon :name="$point['icon']" class="text-mint size-5" />
                                </span>
                                <span>
                                    <span class="block text-sm font-semibold">{{ __($point['title']) }}</span>
                                    <span class="mt-0.5 block text-sm text-zinc-400">{{ __($point['body']) }}</span>
                                </span>
                            </li>
                        @endforeach
                    </ul>
                </div>

                <p class="relative text-xs text-zinc-500">&copy; {{ now()->year }} {{ config('app.name') }}</p>
            </div>

            {{-- Form side --}}
            <div class="flex flex-col px-5 py-6 sm:px-10 sm:py-10 lg:px-12">
                <div class="flex items-center justify-between gap-4">
                    <a href="{{ route('home') }}" class="flex items-center gap-2.5 lg:invisible" aria-label="{{ config('app.name') }} home">
                        <x-brand.symbol class="h-8 w-8 shrink-0" />
                        <x-brand.wordmark class="font-display tracking-[0.08em]" />
                    </a>
                    <a href="{{ route('home') }}" class="inline-flex items-center gap-1 text-sm text-zinc-500 hover:text-zinc-900 dark:text-zinc-400 dark:hover:text-white">
                        <flux:icon name="arrow-left" class="size-4" />
                        <span>{{ __('Home') }}</span>
                    </a>
                </div>

                <div class="mx-auto flex w-full max-w-sm flex-1 flex-col pt-10 pb-8 sm:justify-center sm:py-10">
                    @if ($eyebrow)
                        <p class="text-teal text-sm font-semibold">{{ $eyebrow }}</p>
                    @endif
                    <h2 class="font-display mt-1 text-2xl font-bold tracking-tight sm:text-3xl">{{ $heading }}</h2>
                    @if ($subheading)
                        <p class="mt-2 text-sm leading-6 text-zinc-600 dark:text-zinc-400">{{ $subheading }}</p>
                    @endif

                    @if (session('status'))
                        <div class="mt-6 flex gap-2.5 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800 dark:border-emerald-500/30 dark:bg-emerald-500/10 dark:text-emerald-300" role="status">
                            <flux:icon name="check-circle" class="mt-0.5 size-4 shrink-0" />
                            <span>{{ session('status') }}</span>
                        </div>
                    @endif

                    @if ($errors->any())
                        <div class="mt-6 flex gap-2.5 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-300" role="alert">
                            <flux:icon name="exclamation-circle" class="mt-0.5 size-4 shrink-0" />
                            <div class="space-y-1">
                                @foreach ($errors->all() as $message)
                                    <p>{{ $message }}</p>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    <div class="mt-7">
                        {{ $slot }}
                    </div>

                    <x-hotspot.language-switcher class="mt-8 justify-center text-zinc-500 dark:text-zinc-400" />
                </div>
            </div>
        </section>
    </main>

    <x-site-footer />
    @fluxScripts
</body>
</html>
