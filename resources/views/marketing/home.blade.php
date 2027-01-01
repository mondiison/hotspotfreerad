<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="{{ __('Sell Wi-Fi, take payments and manage your MikroTik routers from one app. Hotspot, PPPoE and POS billing with vouchers, online checkout and phone-based router setup.') }}">
    <title>{{ __(':app -- Wi-Fi billing for MikroTik, run from your phone', ['app' => config('app.name', 'MMS Radius')]) }}</title>

    <meta property="og:title" content="{{ __(':app: Wi-Fi billing for MikroTik networks', ['app' => config('app.name')]) }}">
    <meta property="og:description" content="{{ __('Sell Wi-Fi, take payments and manage your MikroTik routers from one app.') }}">
    <meta property="og:image" content="{{ asset('brand/mms-radius-social-share-1200x630.png') }}">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta property="og:url" content="{{ url('/') }}">
    <meta property="og:type" content="website">
    <meta name="twitter:card" content="summary_large_image">

    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=inter:400,500,600,700|sora:400,600,700,800&display=swap" rel="stylesheet">

    @include('partials.brand-head')

    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @fluxAppearance

    {{-- 2026-12-27 landing redesign: MMS Radius brand tokens (Radius Teal,
         Signal Mint, Night). Plain CSS so the page needs no new utility
         classes compiled. --}}
    <style>
        .mk { --teal: #0F766E; --teal-600: #0D9488; --mint: #2EE9C9; --night: #0B1110; --night-2: #121A19; }
        .mk .font-display { font-family: 'Sora', 'Inter', ui-sans-serif, system-ui, sans-serif; }
        .mk .bg-night { background-color: var(--night); }
        .mk .bg-teal { background-color: var(--teal); }
        .mk .text-teal { color: var(--teal); }
        .mk .text-mint { color: var(--mint); }
        .mk .btn-primary { background-color: var(--teal); color: #fff; }
        .mk .btn-primary:hover { background-color: var(--teal-600); }
        .mk .btn-mint { background-color: var(--mint); color: var(--night); }
        .mk .btn-mint:hover { filter: brightness(0.95); }
        .mk .icon-chip { background-color: color-mix(in oklab, var(--teal), transparent 88%); color: var(--teal); }
        .dark .mk .icon-chip { background-color: color-mix(in oklab, var(--mint), transparent 86%); color: var(--mint); }
        .dark .mk .text-teal { color: var(--mint); }
        .mk .hero-glow { background:
            radial-gradient(55rem 28rem at 10% -10%, color-mix(in oklab, var(--teal), transparent 55%), transparent),
            radial-gradient(40rem 24rem at 100% 20%, color-mix(in oklab, var(--mint), transparent 88%), transparent); }
        .mk .grid-lines { background-image: linear-gradient(rgba(255,255,255,.04) 1px, transparent 1px), linear-gradient(90deg, rgba(255,255,255,.04) 1px, transparent 1px); background-size: 48px 48px; mask-image: radial-gradient(ellipse at 30% 30%, #000 30%, transparent 75%); }
        .mk .phone { border-radius: 2.4rem; border: 7px solid #1c2524; background: #1c2524; box-shadow: 0 40px 80px -20px rgba(0,0,0,.6), 0 0 0 1px rgba(255,255,255,.06); }
        .mk .phone-screen { border-radius: 1.9rem; overflow: hidden; }
        .mk .pulse-dot { box-shadow: 0 0 0 0 rgba(46,233,201,.6); animation: mk-pulse 2s infinite; }
        @keyframes mk-pulse { 0% { box-shadow: 0 0 0 0 rgba(46,233,201,.55); } 70% { box-shadow: 0 0 0 10px rgba(46,233,201,0); } 100% { box-shadow: 0 0 0 0 rgba(46,233,201,0); } }
        .dark .mk .plan-featured { border-color: color-mix(in oklab, var(--mint), transparent 55%); }
        @media (prefers-reduced-motion: reduce) { .mk .pulse-dot { animation: none; } }
    </style>
</head>
<body class="mk min-h-screen bg-white font-sans text-zinc-950 antialiased dark:bg-zinc-950 dark:text-zinc-100">

    {{-- Nav --}}
    <header class="sticky top-0 z-40 border-b border-zinc-200/80 bg-white/85 backdrop-blur-lg dark:border-white/10 dark:bg-zinc-950/85">
        <div class="mx-auto flex max-w-7xl items-center justify-between gap-2 px-4 py-3 sm:gap-4 sm:px-8 sm:py-3.5">
            <a href="{{ route('home') }}" class="flex min-w-0 items-center gap-2 sm:gap-2.5" aria-label="{{ config('app.name', 'MMS Radius') }} home">
                <x-brand.symbol class="h-8 w-8 shrink-0 sm:h-9 sm:w-9" />
                <x-brand.wordmark class="font-display whitespace-nowrap text-base tracking-[0.06em] sm:text-lg sm:tracking-[0.08em]" />
            </a>

            <nav class="hidden items-center gap-7 text-sm font-medium text-zinc-600 dark:text-zinc-400 lg:flex">
                <a href="#features" class="transition hover:text-zinc-950 dark:hover:text-white">{{ __('Features') }}</a>
                <a href="#how-it-works" class="transition hover:text-zinc-950 dark:hover:text-white">{{ __('How it works') }}</a>
                <a href="#portal" class="transition hover:text-zinc-950 dark:hover:text-white">{{ __('Customer portal') }}</a>
                @if ($routerModels->isNotEmpty())
                    <a href="#routers" class="transition hover:text-zinc-950 dark:hover:text-white">{{ __('Routers') }}</a>
                @endif
                <a href="#pricing" class="transition hover:text-zinc-950 dark:hover:text-white">{{ __('Pricing') }}</a>
                <a href="#faq" class="transition hover:text-zinc-950 dark:hover:text-white">{{ __('FAQ') }}</a>
            </nav>

            <div class="flex items-center shrink-0 gap-1.5 sm:gap-3">
                <a href="{{ route('login') }}" class="hidden rounded-lg px-4 py-2 text-sm font-semibold text-zinc-700 transition hover:text-zinc-950 dark:text-zinc-300 dark:hover:text-white sm:inline-flex">{{ __('Sign in') }}</a>
                <a href="#contact" class="btn-primary inline-flex items-center gap-1.5 whitespace-nowrap rounded-lg px-3 py-2 text-xs sm:px-4 sm:text-sm font-semibold shadow-sm transition">{{ __('Get started') }}</a>

                {{-- Small-screen menu: no JavaScript needed --}}
                <details class="relative lg:hidden">
                    <summary class="grid size-10 cursor-pointer list-none place-items-center rounded-lg text-zinc-700 hover:bg-zinc-100 dark:text-zinc-300 dark:hover:bg-white/10 [&::-webkit-details-marker]:hidden" aria-label="{{ __('Menu') }}">
                        <flux:icon name="bars-3" class="size-5" />
                    </summary>
                    <div class="absolute right-0 mt-2 w-56 rounded-xl border border-zinc-200 bg-white p-2 text-sm font-medium shadow-xl dark:border-white/10 dark:bg-zinc-900">
                        <a href="#features" class="block rounded-lg px-3 py-2 hover:bg-zinc-100 dark:hover:bg-white/5">{{ __('Features') }}</a>
                        <a href="#how-it-works" class="block rounded-lg px-3 py-2 hover:bg-zinc-100 dark:hover:bg-white/5">{{ __('How it works') }}</a>
                        <a href="#portal" class="block rounded-lg px-3 py-2 hover:bg-zinc-100 dark:hover:bg-white/5">{{ __('Customer portal') }}</a>
                        @if ($routerModels->isNotEmpty())
                            <a href="#routers" class="block rounded-lg px-3 py-2 hover:bg-zinc-100 dark:hover:bg-white/5">{{ __('Routers') }}</a>
                        @endif
                        <a href="#pricing" class="block rounded-lg px-3 py-2 hover:bg-zinc-100 dark:hover:bg-white/5">{{ __('Pricing') }}</a>
                        <a href="#faq" class="block rounded-lg px-3 py-2 hover:bg-zinc-100 dark:hover:bg-white/5">{{ __('FAQ') }}</a>
                        <a href="{{ route('login') }}" class="mt-1 block rounded-lg border-t border-zinc-100 px-3 py-2 hover:bg-zinc-100 dark:border-white/5 dark:hover:bg-white/5">{{ __('Sign in') }}</a>
                    </div>
                </details>
            </div>
        </div>
    </header>

    <main>
        {{-- Hero --}}
        <section class="bg-night relative overflow-hidden">
            <div class="hero-glow pointer-events-none absolute inset-0"></div>
            <div class="grid-lines pointer-events-none absolute inset-0"></div>

            <div class="relative mx-auto grid max-w-7xl gap-14 px-5 py-16 sm:px-8 sm:py-24 lg:grid-cols-[1.1fr_0.9fr] lg:items-center lg:py-28">
                <div>
                    <span class="inline-flex items-center gap-2 rounded-full border border-white/10 bg-white/5 px-3 py-1 text-xs font-medium text-zinc-300">
                        <span class="pulse-dot h-2 w-2 rounded-full" style="background-color: var(--mint)"></span>
                        {{ __('Wi-Fi billing for MikroTik routers') }}
                    </span>

                    <h1 class="font-display mt-6 max-w-xl text-4xl font-bold leading-[1.08] tracking-tight text-white sm:text-5xl lg:text-[3.6rem]">
                        {{ __('Sell Wi-Fi. Get paid.') }}<br class="hidden sm:block">
                        <span class="text-mint">{{ __('Run it from your phone.') }}</span>
                    </h1>

                    <p class="mt-6 max-w-lg text-lg leading-8 text-zinc-400">
                        {{ __('Set up your MikroTik router in minutes, sell vouchers and online plans, and follow every shop, router and sale from one app.') }}
                    </p>

                    <div class="mt-9 flex items-center gap-2 sm:gap-3">
                        <a href="#contact" class="btn-mint inline-flex flex-1 items-center justify-center gap-1.5 whitespace-nowrap rounded-xl px-3 py-3 text-[13px] sm:flex-none sm:gap-2 sm:px-6 sm:py-3.5 sm:text-sm font-semibold shadow-lg shadow-black/30 transition">
                            {{ __('Get started') }}
                            <flux:icon name="arrow-right" class="size-4" />
                        </a>
                        @if ($appDownloadUrl)
                            <a href="{{ $appDownloadUrl }}" class="inline-flex flex-1 items-center justify-center gap-1.5 whitespace-nowrap rounded-xl border border-white/15 bg-white/5 px-3 py-3 text-[13px] sm:flex-none sm:gap-2 sm:px-6 sm:py-3.5 sm:text-sm font-semibold text-white transition hover:bg-white/10">
                                <flux:icon name="arrow-down-tray" class="size-4" />
                                {{ __('Download the app') }}
                            </a>
                        @else
                            <a href="#how-it-works" class="inline-flex flex-1 items-center justify-center gap-1.5 whitespace-nowrap rounded-xl border border-white/15 bg-white/5 px-3 py-3 text-[13px] sm:flex-none sm:gap-2 sm:px-6 sm:py-3.5 sm:text-sm font-semibold text-white transition hover:bg-white/10">
                                {{ __('See how it works') }}
                            </a>
                        @endif
                    </div>

                    <ul class="mt-10 grid max-w-lg gap-3 text-sm text-zinc-400 sm:grid-cols-2">
                        @foreach ([__('Router setup from your phone'), __('Card, bank and mobile money checkout'), __('Printed and QR vouchers'), __('Alerts when a router goes down')] as $point)
                            <li class="flex items-center gap-2"><flux:icon name="check-circle" class="size-4 shrink-0 text-mint" /> {{ $point }}</li>
                        @endforeach
                    </ul>
                </div>

                {{-- Phone: a real screenshot when one is uploaded, otherwise an illustration of the app's home screen --}}
                <div class="relative mx-auto w-full max-w-[19rem]">
                    <div class="absolute -inset-10 rounded-full opacity-60 blur-3xl" style="background: radial-gradient(circle, color-mix(in oklab, var(--mint), transparent 75%), transparent 70%)"></div>

                    <div class="phone relative">
                        <div class="phone-screen bg-[#f6f8f8]">
                            @if (count($showcase) > 0)
                                <img src="{{ $showcase[0]['url'] }}" alt="{{ $showcase[0]['caption'] }}" class="aspect-[9/19] w-full object-cover object-top">
                            @else
                                <div class="flex aspect-[9/19] w-full flex-col text-zinc-900" role="img" aria-label="{{ __('Illustration of the app home screen') }}">
                                    <div class="bg-teal px-4 pb-6 pt-5 text-white">
                                        <div class="flex items-center justify-between text-[10px] opacity-80"><span>9:41</span><span>●●● ▮</span></div>
                                        <p class="mt-4 text-[11px] opacity-80">{{ __('Welcome back') }}</p>
                                        <p class="font-display text-base font-semibold">{{ __('Today at a glance') }}</p>
                                    </div>
                                    <div class="-mt-4 flex-1 space-y-2.5 px-3">
                                        <div class="rounded-2xl bg-white p-3 shadow-sm">
                                            <p class="text-[10px] font-medium text-zinc-500">{{ __('Sales today') }}</p>
                                            <p class="font-display text-xl font-bold">{{ config('marketing.sample_currency') }}485.00</p>
                                            <div class="mt-2 flex h-8 items-end gap-1">
                                                @foreach ([35, 55, 40, 70, 50, 85, 100] as $h)
                                                    <span class="flex-1 rounded-sm" style="height: {{ $h }}%; background-color: {{ $loop->last ? 'var(--teal)' : '#cfe6e3' }}"></span>
                                                @endforeach
                                            </div>
                                        </div>
                                        <div class="grid grid-cols-2 gap-2.5">
                                            <div class="rounded-2xl bg-white p-3 shadow-sm">
                                                <p class="text-[10px] font-medium text-zinc-500">{{ __('Online now') }}</p>
                                                <p class="font-display text-lg font-bold">37</p>
                                            </div>
                                            <div class="rounded-2xl bg-white p-3 shadow-sm">
                                                <p class="text-[10px] font-medium text-zinc-500">{{ __('Routers') }}</p>
                                                <p class="font-display flex items-center gap-1.5 text-lg font-bold">3/3 <span class="h-2 w-2 rounded-full bg-emerald-500"></span></p>
                                            </div>
                                        </div>
                                        <div class="rounded-2xl bg-white p-3 shadow-sm">
                                            <p class="text-[10px] font-medium text-zinc-500">{{ __('Recent') }}</p>
                                            @foreach ([[__('Voucher sold'), __('Daily 1GB'), config('marketing.sample_currency').'3.00'], [__('Online payment'), __('Weekly 5GB'), config('marketing.sample_currency').'15.00'], [__('Voucher sold'), __('3 Hours'), config('marketing.sample_currency').'1.50']] as [$what, $plan, $amount])
                                                <div class="mt-2 flex items-center justify-between text-[11px]">
                                                    <span><span class="font-semibold">{{ $what }}</span> <span class="text-zinc-500">· {{ $plan }}</span></span>
                                                    <span class="font-semibold">{{ $amount }}</span>
                                                </div>
                                            @endforeach
                                        </div>
                                    </div>
                                    <div class="mt-3 flex items-center justify-around border-t border-zinc-200 bg-white px-2 py-2.5 text-[9px] font-medium text-zinc-400">
                                        @foreach ([__('Home'), __('Vouchers'), __('Plans'), __('Routers'), __('More')] as $tab)
                                            <span @class(["flex flex-col items-center gap-1", "text-teal" => $loop->first])><span @class(["h-1.5 w-5 rounded-full", "bg-teal" => $loop->first, "bg-zinc-200" => ! $loop->first])></span>{{ $tab }}</span>
                                        @endforeach
                                    </div>
                                </div>
                            @endif
                        </div>
                    </div>

                    {{-- Floating notification card --}}
                    <div class="absolute -left-6 bottom-16 hidden w-52 rounded-2xl border border-white/10 bg-zinc-900/90 p-3 text-white shadow-2xl backdrop-blur sm:block" aria-hidden="true">
                        <div class="flex items-start gap-2.5">
                            <span class="grid size-8 shrink-0 place-items-center rounded-lg" style="background-color: color-mix(in oklab, var(--mint), transparent 80%)">
                                <flux:icon name="banknotes" class="size-4 text-mint" />
                            </span>
                            <div>
                                <p class="text-xs font-semibold">{{ __('Payment received') }}</p>
                                <p class="text-[11px] text-zinc-400">{{ config('marketing.sample_currency') }}15.00 · Weekly 5GB</p>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        {{-- Works with --}}
        <section class="border-b border-zinc-200 bg-zinc-50 py-9 dark:border-white/10 dark:bg-zinc-900/40">
            <div class="mx-auto max-w-7xl px-5 sm:px-8">
                <p class="text-center text-xs font-semibold uppercase tracking-wider text-zinc-500 dark:text-zinc-400">{{ __('Works with the tools you already use') }}</p>
                <div class="mt-5 flex flex-wrap items-center justify-center gap-x-9 gap-y-3 text-sm font-semibold text-zinc-400 dark:text-zinc-500">
                    @foreach ([__('MikroTik RouterOS'), __('FreeRADIUS'), __('WireGuard'), __('Stripe'), __('Flutterwave'), __('Paystack'), __('Monnify'), __('Squad'), __('Bluetooth receipt printers')] as $name)
                        <span>{{ $name }}</span>
                    @endforeach
                </div>
            </div>
        </section>

        {{-- Features --}}
        <section id="features" class="mx-auto max-w-7xl px-5 py-20 sm:px-8 sm:py-28">
            <div class="mx-auto max-w-2xl text-center">
                <p class="text-teal text-sm font-semibold uppercase tracking-wider">{{ __('Everything in one app') }}</p>
                <h2 class="font-display mt-3 text-3xl font-bold tracking-tight sm:text-4xl">{{ __('Everything you need to run a Wi-Fi business') }}</h2>
                <p class="mt-4 text-lg leading-7 text-zinc-600 dark:text-zinc-400">{{ __('From the router on the wall to the money in your account, without Winbox and without scripts.') }}</p>
            </div>

            <div class="mt-14 grid gap-5 sm:grid-cols-2 lg:grid-cols-4">
                @foreach ([
                    ['icon' => 'device-phone-mobile', 'title' => __('Set up from your phone'), 'body' => __('Connect to a new router\'s Wi-Fi and the app detects its ports and radios, then configures the hotspot, security and remote access for you.')],
                    ['icon' => 'ticket', 'title' => __('Vouchers & printing'), 'body' => __('Generate batches, print compact A4 sheets or receipts on a Bluetooth printer, and add QR codes customers can scan to sign in.')],
                    ['icon' => 'credit-card', 'title' => __('Online payments'), 'body' => __('Customers pay by card, bank transfer or mobile money right on the sign-in page and get online instantly. Use your own gateway or our wallet.')],
                    ['icon' => 'wifi', 'title' => __('Hotspot, PPPoE & POS'), 'body' => __('Sell time or data plans on the hotspot, bill PPPoE subscribers monthly, and keep POS terminals and staff devices on their own networks.')],
                    ['icon' => 'heart', 'title' => __('Router health & alerts'), 'body' => __('See every router\'s heartbeat, CPU, memory and uptime history, and get a phone alert the moment a site goes offline.')],
                    ['icon' => 'no-symbol', 'title' => __('Content filter'), 'body' => __('Block adult and scam sites, betting or social media, or your own list of websites, with a few taps per shop.')],
                    ['icon' => 'chart-bar', 'title' => __('Sales reports'), 'body' => __('Sales by shop, plan, channel and staff member, compared with the last period, with PDF and Excel export.')],
                    ['icon' => 'user-group', 'title' => __('Staff & resellers'), 'body' => __('Give each operator their own login limited to one shop, and resell to your own clients with their own billing.')],
                ] as $feature)
                    <div class="group rounded-2xl border border-zinc-200 bg-white p-6 shadow-sm transition hover:-translate-y-0.5 hover:shadow-md dark:border-white/10 dark:bg-zinc-900">
                        <div class="icon-chip grid size-11 place-items-center rounded-xl">
                            <flux:icon :name="$feature['icon']" class="size-5" />
                        </div>
                        <h3 class="font-display mt-5 text-base font-semibold">{{ $feature['title'] }}</h3>
                        <p class="mt-2 text-sm leading-6 text-zinc-600 dark:text-zinc-400">{{ $feature['body'] }}</p>
                    </div>
                @endforeach
            </div>
        </section>

        {{-- How it works --}}
        <section id="how-it-works" class="bg-night relative overflow-hidden py-20 sm:py-28">
            <div class="grid-lines pointer-events-none absolute inset-0"></div>
            <div class="relative mx-auto max-w-7xl px-5 sm:px-8">
                <div class="mx-auto max-w-2xl text-center">
                    <p class="text-mint text-sm font-semibold uppercase tracking-wider">{{ __('How it works') }}</p>
                    <h2 class="font-display mt-3 text-3xl font-bold tracking-tight text-white sm:text-4xl">{{ __('From a new router to your first sale') }}</h2>
                    <p class="mt-4 text-lg leading-7 text-zinc-400">{{ __('No technician needed for the setup. If you can connect to Wi-Fi, you can do it.') }}</p>
                </div>

                <ol class="mt-14 grid gap-5 md:grid-cols-3">
                    @foreach ([
                        ['icon' => 'bolt', 'title' => __('Plug in the router'), 'body' => __('Connect your MikroTik to power and your internet line. A fresh or reset router is all you need.')],
                        ['icon' => 'device-phone-mobile', 'title' => __('Set it up with the app'), 'body' => __('Join the router\'s Wi-Fi, follow the steps, and the app configures everything. It takes a few minutes.')],
                        ['icon' => 'banknotes', 'title' => __('Start selling'), 'body' => __('Create your plans, print vouchers or let customers pay online, and watch sales come in on your phone.')],
                    ] as $step)
                        <li class="relative rounded-2xl border border-white/10 bg-white/[0.03] p-7">
                            <div class="flex items-center justify-between">
                                <span class="grid size-11 place-items-center rounded-xl" style="background-color: color-mix(in oklab, var(--mint), transparent 85%)">
                                    <flux:icon :name="$step['icon']" class="size-5 text-mint" />
                                </span>
                                <span class="font-display text-4xl font-bold text-white/10">0{{ $loop->iteration }}</span>
                            </div>
                            <h3 class="font-display mt-6 text-lg font-semibold text-white">{{ $step['title'] }}</h3>
                            <p class="mt-2 text-sm leading-6 text-zinc-400">{{ $step['body'] }}</p>
                        </li>
                    @endforeach
                </ol>
            </div>
        </section>

        {{-- Customer portal spotlight --}}
        <section id="portal" class="mx-auto max-w-7xl px-5 py-20 sm:px-8 sm:py-28">
            <div class="grid gap-14 lg:grid-cols-2 lg:items-center">
                <div class="order-2 lg:order-1">
                    {{-- Illustration of a branded hotspot sign-in page --}}
                    <div class="mx-auto max-w-sm rounded-3xl border border-zinc-200 bg-zinc-950 p-5 text-white shadow-xl dark:border-white/10" role="img" aria-label="{{ __('Illustration of a branded hotspot sign-in page') }}">
                        <div class="flex items-center gap-2.5">
                            <span class="bg-teal grid size-9 place-items-center rounded-xl font-display text-sm font-bold">A</span>
                            <div>
                                <p class="text-sm font-semibold">{{ __('Ade\'s Cafe Wi-Fi') }}</p>
                                <p class="text-[11px] text-zinc-400">{{ __('Fast internet, pay as you go') }}</p>
                            </div>
                        </div>
                        <div class="mt-5 rounded-2xl bg-white p-4 text-zinc-900">
                            <p class="text-xs font-semibold">{{ __('Have a voucher?') }}</p>
                            <div class="mt-2 flex gap-2">
                                <span class="flex-1 rounded-lg border border-zinc-200 px-3 py-2 font-mono text-xs text-zinc-400">K7Q2M9</span>
                                <span class="btn-primary rounded-lg px-3 py-2 text-xs font-semibold">{{ __('Connect') }}</span>
                            </div>
                            <div class="mt-4 space-y-2">
                                @foreach ([[__('3 Hours'), __('1GB'), config('marketing.sample_currency').'1.50'], [__('Daily'), __('2GB'), config('marketing.sample_currency').'3.00'], [__('Weekly'), __('10GB'), config('marketing.sample_currency').'15.00']] as [$name, $data, $price])
                                    <div class="flex items-center justify-between rounded-xl border border-zinc-200 px-3 py-2.5 text-xs">
                                        <span><span class="font-semibold">{{ $name }}</span> <span class="text-zinc-500">· {{ $data }}</span></span>
                                        <span class="font-semibold text-teal">{{ $price }}</span>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                        <p class="mt-4 text-center text-[11px] text-zinc-500">{{ __('Card · Transfer · Mobile money') }}</p>
                    </div>
                </div>

                <div class="order-1 lg:order-2">
                    <p class="text-teal text-sm font-semibold uppercase tracking-wider">{{ __('The customer side') }}</p>
                    <h2 class="font-display mt-3 text-3xl font-bold tracking-tight sm:text-4xl">{{ __('A sign-in page that sells for you') }}</h2>
                    <p class="mt-4 text-lg leading-7 text-zinc-600 dark:text-zinc-400">{{ __('When customers join your Wi-Fi they see your brand and your plans, pay in seconds and get online straight away.') }}</p>
                    <ul class="mt-8 space-y-4">
                        @foreach ([
                            [__('Your brand, your look'), __('Pick a template, add your logo, colours, background photo and welcome message.')],
                            [__('Pay or redeem in one place'), __('Online checkout and voucher codes side by side, including vouchers bought to use later.')],
                            [__('Free trial, if you want one'), __('Let new customers try the Wi-Fi for a few minutes, limited per device each day.')],
                            [__('Fewer "my phone changed" calls'), __('Find a customer\'s payment and send them a fresh code in seconds.')],
                        ] as [$title, $body])
                            <li class="flex gap-3">
                                <flux:icon name="check-circle" class="text-teal mt-0.5 size-5 shrink-0" />
                                <span><span class="font-semibold">{{ $title }}.</span> <span class="text-zinc-600 dark:text-zinc-400">{{ $body }}</span></span>
                            </li>
                        @endforeach
                    </ul>
                </div>
            </div>
        </section>

        {{-- Cloud vs standalone --}}
        <section class="border-t border-zinc-200 bg-zinc-50 py-20 dark:border-white/10 dark:bg-zinc-900/40 sm:py-28">
            <div class="mx-auto max-w-5xl px-5 sm:px-8">
                <div class="mx-auto max-w-2xl text-center">
                    <p class="text-teal text-sm font-semibold uppercase tracking-wider">{{ __('Why :app', ['app' => config('app.name', 'MMS Radius')]) }}</p>
                    <h2 class="font-display mt-3 text-3xl font-bold tracking-tight sm:text-4xl">{{ __('More than a router script') }}</h2>
                    <p class="mt-4 text-lg leading-7 text-zinc-600 dark:text-zinc-400">{{ __('A standalone setup sells printed vouchers on one router. :app turns your routers into a business you can run from anywhere.', ['app' => config('app.name', 'MMS Radius')]) }}</p>
                </div>
                <div class="mt-12 overflow-x-auto rounded-2xl border border-zinc-200 bg-white shadow-sm dark:border-white/10 dark:bg-zinc-900">
                    <table class="w-full min-w-[640px] text-left text-sm">
                        <thead class="border-b border-zinc-200 text-zinc-500 dark:border-white/10 dark:text-zinc-400">
                            <tr>
                                <th class="px-5 py-3.5 font-medium"><span class="sr-only">{{ __('Feature') }}</span></th>
                                <th class="px-5 py-3.5 font-medium">{{ __('Standalone router') }}</th>
                                <th class="text-teal px-5 py-3.5 font-semibold">{{ config('app.name', 'MMS Radius') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-zinc-100 dark:divide-white/5">
                            @foreach ([
                                [__('Customer payments'), __('Cash and printed vouchers'), __('Online checkout plus vouchers')],
                                [__('Managing it'), __('Winbox, on site'), __('Phone app and web, from anywhere')],
                                [__('Multiple sites'), __('Each router on its own'), __('Every shop and router in one account')],
                                [__('Staff'), __('Share the router login'), __('Own logins, limited to their shop')],
                                [__('Reports'), __('Basic'), __('Sales by shop, plan and staff, with charts')],
                                [__('Monitoring'), __('None built in'), __('Online status, CPU and memory history, alerts')],
                                [__('Router setup'), __('Configure by hand'), __('Guided setup from your phone')],
                            ] as [$label, $standalone, $cloud])
                                <tr>
                                    <td class="px-5 py-3.5 font-medium">{{ $label }}</td>
                                    <td class="px-5 py-3.5 text-zinc-500 dark:text-zinc-400">{{ $standalone }}</td>
                                    <td class="px-5 py-3.5"><span class="inline-flex items-center gap-2"><flux:icon name="check" class="text-teal size-4 shrink-0" />{{ $cloud }}</span></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </section>

        {{-- App showcase: real screenshots from public/images/showcase --}}
        @if (count($showcase) > 0)
            <section id="app" class="py-20 sm:py-28">
                <div class="mx-auto max-w-7xl px-5 sm:px-8">
                    <div class="mx-auto max-w-2xl text-center">
                        <p class="text-teal text-sm font-semibold uppercase tracking-wider">{{ __('The app') }}</p>
                        <h2 class="font-display mt-3 text-3xl font-bold tracking-tight sm:text-4xl">{{ __('Your whole network in your pocket') }}</h2>
                    </div>
                    <div class="mt-14 flex snap-x snap-mandatory gap-8 overflow-x-auto pb-4">
                        @foreach ($showcase as $shot)
                            <figure class="w-56 shrink-0 snap-center text-center">
                                <div class="rounded-[2.2rem] border-[6px] border-zinc-900 bg-zinc-900 p-1 shadow-xl dark:border-zinc-700">
                                    <img src="{{ $shot['url'] }}" alt="{{ $shot['caption'] }}" loading="lazy" class="aspect-[9/19] w-full rounded-[1.7rem] object-cover object-top">
                                </div>
                                <figcaption class="mt-4 text-sm font-medium">{{ $shot['caption'] }}</figcaption>
                            </figure>
                        @endforeach
                    </div>
                </div>
            </section>
        @endif

        {{-- Video --}}
        @if ($videoEmbedUrl)
            <section class="mx-auto max-w-5xl px-5 py-20 sm:px-8 sm:py-28">
                <div class="mx-auto max-w-2xl text-center">
                    <p class="text-teal text-sm font-semibold uppercase tracking-wider">{{ __('See it in action') }}</p>
                    <h2 class="font-display mt-3 text-3xl font-bold tracking-tight sm:text-4xl">{{ __('Watch the walkthrough') }}</h2>
                </div>
                <div class="mt-10 aspect-video overflow-hidden rounded-2xl border border-zinc-200 shadow-lg dark:border-white/10">
                    <iframe src="{{ $videoEmbedUrl }}" title="{{ __('Product walkthrough') }}" class="h-full w-full" loading="lazy" allow="accelerometer; encrypted-media; picture-in-picture" allowfullscreen></iframe>
                </div>
            </section>
        @endif

        {{-- Supported routers (super-admin managed) --}}
        @if ($routerModels->isNotEmpty())
            <section id="routers" class="border-t border-zinc-200 py-20 dark:border-white/10 sm:py-28">
                <div class="mx-auto max-w-7xl px-5 sm:px-8">
                    <div class="mx-auto max-w-2xl text-center">
                        <p class="text-teal text-sm font-semibold uppercase tracking-wider">{{ __('Compatible hardware') }}</p>
                        <h2 class="font-display mt-3 text-3xl font-bold tracking-tight sm:text-4xl">{{ __('Works with your MikroTik router') }}</h2>
                        <p class="mt-4 text-lg leading-7 text-zinc-600 dark:text-zinc-400">{{ __('Models we\'ve set up and tested. Other RouterOS devices work too.') }}</p>
                    </div>
                    {{--
                        Router slider: 4 per view on desktop (3, 2, then ~1 on smaller screens), arrows,
                        swipe, and a gentle auto-advance that pauses on hover, touch, focus or when the
                        viewer is open (and for people who prefer reduced motion). Pictures load lazily
                        and fade in. Tapping a router opens its picture full size.
                    --}}
                    <div
                        class="mt-12"
                        x-data="{ open: false, src: '', name: '', zoomed: false }"
                        x-on:keydown.escape.window="open = false"
                        x-effect="document.documentElement.style.overflow = open ? 'hidden' : ''"
                    >
                    <div
                        class="relative"
                        x-data="slider(4500)"
                        x-on:resize.window.debounce.150ms="update()"
                        x-on:mouseenter="paused = true"
                        x-on:mouseleave="paused = false"
                        x-on:focusin="paused = true"
                        x-on:focusout="paused = false"
                    >
                        <div
                            x-ref="track"
                            x-on:scroll.debounce.60ms="update()"
                            x-on:touchstart.passive="paused = true"
                            class="-mx-5 flex snap-x snap-mandatory scroll-px-5 gap-4 overflow-x-auto scroll-smooth px-5 pb-3 pt-1 [scrollbar-width:none] sm:mx-0 sm:scroll-px-1 sm:gap-5 sm:px-1 [&::-webkit-scrollbar]:hidden"
                            aria-label="{{ __('Supported routers') }}"
                        >
                            @foreach ($routerModels as $model)
                                <div data-slide class="w-[82%] max-w-80 shrink-0 snap-start sm:max-w-none sm:w-[calc((100%-1.25rem)/2)] md:w-[calc((100%-2.5rem)/3)] lg:w-[calc((100%-3.75rem)/4)]">
                                    @if ($model->imageUrl())
                                        <button type="button"
                                            x-on:click="src = @js($model->imageUrl()); name = @js($model->name); zoomed = false; open = true"
                                            class="group flex h-full w-full flex-col items-center rounded-2xl border border-zinc-200 bg-white p-5 text-center shadow-sm transition duration-300 hover:-translate-y-0.5 hover:shadow-md focus:outline-none focus-visible:ring-2 focus-visible:ring-teal-600 dark:border-white/10 dark:bg-zinc-900"
                                            aria-label="View {{ $model->name }} details"
                                        >
                                            <div class="relative flex h-36 w-full items-center justify-center overflow-hidden rounded-xl bg-zinc-100 dark:bg-zinc-800" x-data="{ loaded: false }">
                                                <div class="absolute inset-0 animate-pulse bg-zinc-200/70 dark:bg-zinc-700/50" x-show="! loaded" aria-hidden="true"></div>
                                                <img src="{{ $model->imageUrl() }}" alt="{{ $model->name }}" loading="lazy" decoding="async"
                                                    x-init="if ($el.complete) loaded = true"
                                                    x-on:load="loaded = true"
                                                    class="relative max-h-36 w-full object-contain opacity-0 transition-opacity duration-500"
                                                    x-bind:class="loaded && 'opacity-100'">
                                                <span class="absolute bottom-2 right-2 grid size-8 place-items-center rounded-full bg-zinc-900/70 text-white opacity-80 transition group-hover:opacity-100">
                                                    <flux:icon name="magnifying-glass-plus" class="size-4" />
                                                </span>
                                            </div>
                                            <p class="font-display mt-4 font-semibold">{{ $model->name }}</p>
                                            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $model->caption() }}</p>
                                        </button>
                                    @else
                                        <div class="flex h-full flex-col items-center rounded-2xl border border-zinc-200 bg-white p-5 text-center shadow-sm dark:border-white/10 dark:bg-zinc-900">
                                            <div class="flex h-36 w-full items-center justify-center">
                                                <flux:icon name="signal" class="size-12 text-zinc-300 dark:text-zinc-600" />
                                            </div>
                                            <p class="font-display mt-4 font-semibold">{{ $model->name }}</p>
                                            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $model->caption() }}</p>
                                        </div>
                                    @endif
                                </div>
                            @endforeach
                        </div>

                        <button type="button" x-on:click="step(-1)" x-show="! atStart" x-transition.opacity x-cloak aria-label="{{ __('Previous routers') }}"
                            class="absolute left-0 top-1/2 hidden size-11 -translate-x-1/2 -translate-y-1/2 place-items-center rounded-full border border-zinc-200 bg-white text-zinc-700 shadow-lg transition hover:scale-105 sm:grid dark:border-white/10 dark:bg-zinc-900 dark:text-zinc-200">
                            <flux:icon name="chevron-left" class="size-5" />
                        </button>
                        <button type="button" x-on:click="step(1)" x-show="! atEnd" x-transition.opacity x-cloak aria-label="{{ __('Next routers') }}"
                            class="absolute right-0 top-1/2 hidden size-11 -translate-y-1/2 translate-x-1/2 place-items-center rounded-full border border-zinc-200 bg-white text-zinc-700 shadow-lg transition hover:scale-105 sm:grid dark:border-white/10 dark:bg-zinc-900 dark:text-zinc-200">
                            <flux:icon name="chevron-right" class="size-5" />
                        </button>
                    </div>

                        <template x-teleport="body">
                            <div
                                x-show="open"
                                x-cloak
                                x-transition.opacity
                                class="fixed inset-0 z-[100] flex flex-col bg-black sm:bg-black/90 sm:p-8"
                                role="dialog"
                                aria-modal="true"
                                x-bind:aria-label="name"
                                x-on:click.self="open = false"
                            >
                                <div class="flex items-center justify-between gap-3 px-4 py-3 text-white sm:mx-auto sm:w-full sm:max-w-6xl sm:px-0">
                                    <p class="font-display truncate font-semibold" x-text="name"></p>
                                    <div class="flex shrink-0 items-center gap-2">
                                        <button type="button" x-on:click="zoomed = ! zoomed" class="grid size-10 place-items-center rounded-full bg-white/10 hover:bg-white/20 sm:hidden" x-bind:aria-label="zoomed ? 'Fit to screen' : 'Zoom in'">
                                            <flux:icon name="magnifying-glass-plus" class="size-5" x-show="! zoomed" />
                                            <flux:icon name="magnifying-glass-minus" class="size-5" x-show="zoomed" x-cloak />
                                        </button>
                                        <button type="button" x-on:click="open = false" class="grid size-10 place-items-center rounded-full bg-white/10 hover:bg-white/20" aria-label="{{ __('Close') }}">
                                            <flux:icon name="x-mark" class="size-6" />
                                        </button>
                                    </div>
                                </div>
                                <div class="flex min-h-0 flex-1 overflow-auto" x-on:click.self="open = false">
                                    <img
                                        x-bind:src="src"
                                        x-bind:alt="name"
                                        x-on:click="zoomed = ! zoomed"
                                        class="m-auto block cursor-zoom-in rounded-lg bg-white object-contain sm:max-h-full sm:max-w-6xl sm:cursor-default"
                                        x-bind:class="zoomed ? 'max-w-none w-[220%]' : 'max-h-full w-full'"
                                    >
                                </div>
                                <p class="px-4 py-2 text-center text-xs text-white/60 sm:hidden">{{ __('Tap the picture or the magnifier to zoom. Scroll to move around.') }}</p>
                            </div>
                        </template>
                    </div>
                </div>
            </section>
        @endif

        {{-- Testimonials: real, consented quotes only; hidden when there are none --}}
        @if ($testimonials->isNotEmpty())
            <section id="testimonials" class="border-t border-zinc-200 bg-zinc-50 py-20 dark:border-white/10 dark:bg-zinc-900/40 sm:py-28">
                <div class="mx-auto max-w-7xl px-5 sm:px-8">
                    <div class="mx-auto max-w-2xl text-center">
                        <p class="text-teal text-sm font-semibold uppercase tracking-wider">{{ __('Customers') }}</p>
                        <h2 class="font-display mt-3 text-3xl font-bold tracking-tight sm:text-4xl">{{ __('What operators say') }}</h2>
                    </div>
                    {{-- Same slider as the routers: 3 per view on desktop, 2 on tablets, one at a time on phones. --}}
                    <div
                        class="relative mt-12"
                        x-data="slider(6500)"
                        x-on:resize.window.debounce.150ms="update()"
                        x-on:mouseenter="paused = true"
                        x-on:mouseleave="paused = false"
                        x-on:focusin="paused = true"
                        x-on:focusout="paused = false"
                    >
                        <div
                            x-ref="track"
                            x-on:scroll.debounce.60ms="update()"
                            x-on:touchstart.passive="paused = true"
                            class="-mx-5 flex snap-x snap-mandatory scroll-px-5 gap-4 overflow-x-auto scroll-smooth px-5 pb-3 pt-1 [scrollbar-width:none] sm:mx-0 sm:scroll-px-1 sm:gap-6 sm:px-1 [&::-webkit-scrollbar]:hidden"
                            aria-label="{{ __('Customer testimonials') }}"
                        >
                        @foreach ($testimonials as $testimonial)
                            <figure data-slide class="flex w-[86%] max-w-96 shrink-0 snap-start flex-col rounded-2xl border border-zinc-200 bg-white p-6 shadow-sm sm:max-w-none md:w-[calc((100%-1.5rem)/2)] lg:w-[calc((100%-3rem)/3)] dark:border-white/10 dark:bg-zinc-900">
                                @if ($testimonial->rating)
                                    <p class="mb-3 text-lg leading-none text-amber-400" role="img" aria-label="Rated {{ $testimonial->rating }} out of 5">{{ str_repeat('★', $testimonial->rating) }}<span class="text-zinc-300 dark:text-zinc-600">{{ str_repeat('★', 5 - $testimonial->rating) }}</span></p>
                                @endif
                                <blockquote class="flex-1 leading-7 text-zinc-700 dark:text-zinc-300">&ldquo;{{ $testimonial->quote }}&rdquo;</blockquote>
                                <figcaption class="mt-5 flex items-center gap-3">
                                    @if ($testimonial->photoUrl())
                                        <img src="{{ $testimonial->photoUrl() }}" alt="" loading="lazy" class="size-10 rounded-full object-cover">
                                    @else
                                        <span class="bg-teal grid size-10 place-items-center rounded-full text-sm font-semibold text-white">{{ \Illuminate\Support\Str::upper(\Illuminate\Support\Str::substr($testimonial->author_name, 0, 1)) }}</span>
                                    @endif
                                    <span>
                                        <span class="block text-sm font-semibold">{{ $testimonial->author_name }}</span>
                                        <span class="block text-xs text-zinc-500 dark:text-zinc-400">{{ collect([$testimonial->business_name, $testimonial->city])->filter()->implode(', ') }}</span>
                                    </span>
                                </figcaption>
                            </figure>
                        @endforeach
                        </div>

                        <button type="button" x-on:click="step(-1)" x-show="! atStart" x-transition.opacity x-cloak aria-label="{{ __('Previous testimonials') }}"
                            class="absolute left-0 top-1/2 hidden size-11 -translate-x-1/2 -translate-y-1/2 place-items-center rounded-full border border-zinc-200 bg-white text-zinc-700 shadow-lg transition hover:scale-105 sm:grid dark:border-white/10 dark:bg-zinc-900 dark:text-zinc-200">
                            <flux:icon name="chevron-left" class="size-5" />
                        </button>
                        <button type="button" x-on:click="step(1)" x-show="! atEnd" x-transition.opacity x-cloak aria-label="{{ __('Next testimonials') }}"
                            class="absolute right-0 top-1/2 hidden size-11 -translate-y-1/2 translate-x-1/2 place-items-center rounded-full border border-zinc-200 bg-white text-zinc-700 shadow-lg transition hover:scale-105 sm:grid dark:border-white/10 dark:bg-zinc-900 dark:text-zinc-200">
                            <flux:icon name="chevron-right" class="size-5" />
                        </button>
                    </div>
                </div>
            </section>
        @endif

        {{-- Pricing --}}
        <section id="pricing" class="mx-auto max-w-7xl px-5 py-20 sm:px-8 sm:py-28">
            <div class="mx-auto max-w-2xl text-center">
                <p class="text-teal text-sm font-semibold uppercase tracking-wider">{{ __('Pricing') }}</p>
                <h2 class="font-display mt-3 text-3xl font-bold tracking-tight sm:text-4xl">{{ __('Simple monthly plans') }}</h2>
                <p class="mt-4 text-lg leading-7 text-zinc-600 dark:text-zinc-400">{{ __('Start small and grow. Every plan includes the app, vouchers, reports and router monitoring.') }}</p>

                {{-- Regional pricing: the visitor's currency is detected from their country; they can switch. --}}
                <div class="mt-6 inline-flex flex-wrap items-center justify-center gap-1 rounded-full border border-zinc-200 bg-white p-1 text-sm dark:border-white/10 dark:bg-zinc-900" aria-label="{{ __('Show prices in') }}">
                    @foreach ($pricingCurrencies as $code)
                        <a href="{{ request()->fullUrlWithQuery(['currency' => $code]) }}#pricing" @class([
                            'rounded-full px-3 py-1 font-medium transition',
                            'btn-primary' => $code === $pricingCurrency,
                            'text-zinc-600 hover:text-zinc-950 dark:text-zinc-400 dark:hover:text-white' => $code !== $pricingCurrency,
                        ]) @if ($code === $pricingCurrency) aria-current="true" @endif>{{ $code }}</a>
                    @endforeach
                </div>
            </div>

            @if ($plans->isNotEmpty())
                @php
                    $pricingGridClass = match (true) {
                        $plans->count() === 1 => 'lg:grid-cols-1 max-w-md mx-auto',
                        $plans->count() === 2 => 'lg:grid-cols-2 max-w-4xl mx-auto',
                        $plans->count() === 4 => 'md:grid-cols-2 xl:grid-cols-4',
                        default => 'md:grid-cols-2 lg:grid-cols-3',
                    };
                    $featuredIndex = $plans->count() >= 2 ? 2 : 0;
                @endphp
                <div class="mt-14 grid gap-6 {{ $pricingGridClass }}">
                    @foreach ($plans as $plan)
                        @php
                            $featured = $loop->iteration === $featuredIndex;
                            $shownPrice = $plan->displayPrice($pricingCurrency);
                            $planPoints = array_merge(
                                [
                                    $plan->shop_limit ? trans_choice('Up to :count shop|Up to :count shops', $plan->shop_limit, ['count' => number_format($plan->shop_limit)]) : __('Unlimited shops'),
                                    $plan->router_limit ? trans_choice('Up to :count router|Up to :count routers', $plan->router_limit, ['count' => number_format($plan->router_limit)]) : __('Unlimited routers'),
                                    $plan->package_limit ? trans_choice('Up to :count plan|Up to :count plans', $plan->package_limit, ['count' => number_format($plan->package_limit)]) : __('Unlimited Wi-Fi plans'),
                                ],
                                array_values(array_filter([
                                    $plan->supports_pppoe ? __('PPPoE subscribers') : null,
                                    $plan->supports_content_filter ? __('Content filter') : null,
                                    $plan->supports_wallet ? __('Platform wallet payouts') : null,
                                    $plan->supports_client_reselling ? __('Resell to your own clients') : null,
                                    $plan->supports_remove_powered_by ? __('Remove our footer from your portal') : null,
                                ])),
                                (array) ($plan->features ?? []),
                            );
                        @endphp
                        <div @class([
                            'relative flex flex-col rounded-2xl border p-7 shadow-sm',
                            'border-zinc-200 bg-white dark:border-white/10 dark:bg-zinc-900' => ! $featured,
                            'bg-night plan-featured border-transparent text-white shadow-xl' => $featured,
                        ])>
                            @if ($featured)
                                <span class="btn-mint absolute -top-3 left-7 rounded-full px-3 py-1 text-xs font-semibold">{{ __('Most popular') }}</span>
                            @endif
                            <h3 class="font-display text-lg font-semibold">{{ $plan->name }}</h3>
                            <p class="mt-4 flex flex-wrap items-baseline gap-x-1">
                                <span class="font-display whitespace-nowrap text-3xl font-bold tracking-tight">{{ \App\Support\PricingRegions::format($shownPrice['amount'], $shownPrice['currency']) }}</span>
                                <span @class(['text-sm', 'text-zinc-500 dark:text-zinc-400' => ! $featured, 'text-zinc-400' => $featured])>{{ __('/month') }}</span>
                            </p>

                            <ul @class(['mt-6 flex-1 space-y-3 text-sm', 'text-zinc-600 dark:text-zinc-400' => ! $featured, 'text-zinc-300' => $featured])>
                                @foreach ($planPoints as $point)
                                    <li class="flex items-start gap-2"><flux:icon name="check" @class(['mt-0.5 size-4 shrink-0', 'text-teal' => ! $featured, 'text-mint' => $featured]) /> {{ $point }}</li>
                                @endforeach
                            </ul>

                            <a href="#contact" @class([
                                'mt-8 inline-flex items-center justify-center rounded-xl px-5 py-3 text-sm font-semibold transition',
                                'btn-primary' => ! $featured,
                                'btn-mint' => $featured,
                            ])>{{ __('Get started') }}</a>
                        </div>
                    @endforeach
                </div>
            @else
                <div class="mx-auto mt-14 max-w-lg rounded-2xl border border-zinc-200 bg-zinc-50 p-10 text-center dark:border-white/10 dark:bg-zinc-900">
                    <p class="font-display text-lg font-semibold">{{ __('Pricing tailored to your network') }}</p>
                    <p class="mt-2 text-sm leading-6 text-zinc-600 dark:text-zinc-400">{{ __('Tell us how many locations and routers you\'re running, and we\'ll put together a plan that fits.') }}</p>
                    <a href="#contact" class="btn-primary mt-6 inline-flex items-center justify-center rounded-xl px-5 py-3 text-sm font-semibold transition">{{ __('Talk to our team') }}</a>
                </div>
            @endif
        </section>

        {{-- FAQ --}}
        <section id="faq" class="border-t border-zinc-200 bg-zinc-50 py-20 dark:border-white/10 dark:bg-zinc-900/40 sm:py-28">
            <div class="mx-auto max-w-3xl px-5 sm:px-8">
                <div class="text-center">
                    <p class="text-teal text-sm font-semibold uppercase tracking-wider">{{ __('Questions') }}</p>
                    <h2 class="font-display mt-3 text-3xl font-bold tracking-tight sm:text-4xl">{{ __('Frequently asked') }}</h2>
                </div>

                <flux:accordion class="mt-12 rounded-2xl border border-zinc-200 bg-white px-6 shadow-sm dark:border-white/10 dark:bg-zinc-900 py-2" transition>
                    <flux:accordion.item heading="{{ __('Do I need a technician to set up the router?') }}">
                        {{ __('No. On RouterOS 7 you set the router up from the app: connect your phone to the router\'s Wi-Fi, follow the steps, and the app configures the hotspot, security and remote access. RouterOS 6 routers use a generated script you paste once.') }}
                    </flux:accordion.item>
                    <flux:accordion.item heading="{{ __('Do I need my own payment gateway account?') }}">
                        {{ __('No. You can connect your own payment gateway account (Stripe, Flutterwave, Paystack, Monnify or Squad), or use the platform wallet and withdraw your earnings without managing a gateway account yourself.') }}
                    </flux:accordion.item>
                    <flux:accordion.item heading="{{ __('How can customers pay?') }}">
                        {{ __('Depending on the gateway you use, customers pay by card, bank transfer or mobile money right on the Wi-Fi sign-in page. Printed vouchers, QR vouchers and an optional free trial are available too.') }}
                    </flux:accordion.item>
                    <flux:accordion.item heading="{{ __('What MikroTik hardware does this support?') }}">
                        {{ __('Any MikroTik router running RouterOS. The app detects your router\'s ports and Wi-Fi automatically. See the supported routers list for models we\'ve tested.') }}
                    </flux:accordion.item>
                    <flux:accordion.item heading="{{ __('Can I block websites on my Wi-Fi?') }}">
                        {{ __('Yes. The content filter blocks adult and scam sites, categories like betting or social media, or any websites you add, per shop.') }}
                    </flux:accordion.item>
                    <flux:accordion.item heading="{{ __('Can my staff use it without seeing everything?') }}">
                        {{ __('Yes. Each operator gets their own login limited to one shop and only the areas you allow, such as selling vouchers or viewing sales.') }}
                    </flux:accordion.item>
                    <flux:accordion.item heading="{{ __('What\'s the difference from a standalone MikroTik setup?') }}">
                        {{ __('A standalone setup keeps everything on the router and sells printed vouchers only. Here your routers connect securely to the platform, so you get online payments, all your sites in one account, staff logins, sales reports and router alerts. The trade-off is that customer logins need the platform to be reachable.') }}
                    </flux:accordion.item>
                    <flux:accordion.item heading="{{ __('Does it work with a MikroTik CCR or CRS?') }}">
                        {{ __('Yes. A CCR (Cloud Core Router) is a great fit for busy sites; it has no built-in Wi-Fi, so you connect your own access points. A CRS (Cloud Router Switch) works best as a switch behind your router. Despite the name, "Cloud" in these models doesn\'t mean cloud-managed; that\'s what :app adds.', ['app' => config('app.name', 'MMS Radius')]) }}
                    </flux:accordion.item>
                </flux:accordion>
            </div>
        </section>

        {{-- Final CTA --}}
        <section id="contact" class="bg-night relative overflow-hidden py-20 sm:py-28">
            <div class="hero-glow pointer-events-none absolute inset-0"></div>
            <div class="relative mx-auto max-w-3xl px-5 text-center sm:px-8">
                <x-brand.symbol variant="on-dark" class="mx-auto h-14 w-14" />
                <h2 class="font-display mt-6 text-3xl font-bold tracking-tight text-white sm:text-4xl">{{ __('Ready to turn your Wi-Fi into a business?') }}</h2>
                <p class="mt-4 text-lg leading-7 text-zinc-400">{{ __('Tell us about your network and we\'ll help you get your first router live.') }}</p>
                <div class="mt-9 flex flex-wrap items-center justify-center gap-3">
                    @if ($whatsappNumber)
                        <a href="{{ $whatsappUrl }}" target="_blank" rel="noopener" class="inline-flex items-center gap-2.5 rounded-xl bg-[#25D366] px-6 py-3.5 text-sm font-semibold text-white shadow-lg shadow-black/30 transition hover:bg-[#1EBE5A]">
                            <x-icons.whatsapp class="size-5" />
                            {{ __('Chat on WhatsApp') }}
                        </a>
                    @endif
                    <a href="{{ $mailtoUrl }}" @class([
                        'inline-flex items-center gap-2 rounded-xl px-6 py-3.5 text-sm font-semibold transition',
                        'btn-mint shadow-lg shadow-black/30' => ! $whatsappNumber,
                        'border border-white/15 bg-white/5 text-white hover:bg-white/10' => $whatsappNumber,
                    ])>
                        <flux:icon name="envelope" class="size-4" />
                        {{ config('mail.from.address') }}
                    </a>
                    @if ($appDownloadUrl)
                        <a href="{{ $appDownloadUrl }}" class="inline-flex items-center gap-2 rounded-xl border border-white/15 bg-white/5 px-6 py-3.5 text-sm font-semibold text-white transition hover:bg-white/10">
                            <flux:icon name="arrow-down-tray" class="size-4" />
                            {{ __('Download for Android') }}
                        </a>
                    @endif
                </div>
            </div>
        </section>
    </main>

    <x-site-footer />

    @if ($whatsappNumber)
        {{-- Floating WhatsApp button: the real green circle and glyph, a soft "ping" ring (skipped for reduced motion), and a label that slides out on hover. --}}
        <a href="{{ $whatsappUrl }}" target="_blank" rel="noopener" aria-label="{{ __('Chat with us on WhatsApp') }}"
           class="group fixed bottom-5 right-5 z-50 flex items-center sm:bottom-6 sm:right-6">
            <span class="pointer-events-none mr-3 hidden translate-x-2 whitespace-nowrap rounded-full bg-white px-4 py-2 text-sm font-semibold text-zinc-800 opacity-0 shadow-lg ring-1 ring-black/5 transition duration-200 group-hover:translate-x-0 group-hover:opacity-100 group-focus-visible:translate-x-0 group-focus-visible:opacity-100 sm:block dark:bg-zinc-800 dark:text-zinc-100">
                {{ __('Chat with us') }}
            </span>
            <span class="relative grid size-14 place-items-center rounded-full bg-[#25D366] text-white shadow-[0_8px_24px_rgba(37,211,102,0.45)] transition duration-200 group-hover:scale-105 group-hover:bg-[#1EBE5A] group-focus-visible:ring-4 group-focus-visible:ring-[#25D366]/40">
                <span class="absolute inset-0 rounded-full bg-[#25D366] opacity-60 motion-safe:animate-[wa-ping_2.4s_cubic-bezier(0,0,0.2,1)_infinite]" aria-hidden="true"></span>
                <x-icons.whatsapp class="relative size-8" />
            </span>
        </a>
        <style>@keyframes wa-ping { 75%, 100% { transform: scale(1.6); opacity: 0; } }</style>
    @endif

    @fluxScripts
</body>
</html>
