@props(['title', 'updated'])
{{-- Public legal pages (Privacy Policy, Terms), 2026-12-27. Same header and footer as the landing page. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }} - {{ config('app.name') }}</title>
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=inter:400,500,600,700|sora:400,600,700&display=swap" rel="stylesheet">
    @include('partials.brand-head')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @fluxAppearance
    <style>
        .legal h2 { font-family: 'Sora', 'Inter', sans-serif; font-size: 1.25rem; font-weight: 700; margin-top: 2.25rem; margin-bottom: .75rem; }
        .legal h3 { font-weight: 600; margin-top: 1.25rem; margin-bottom: .5rem; }
        .legal p, .legal li { line-height: 1.75; color: #3f3f46; }
        .legal p { margin: .75rem 0; }
        .dark .legal p, .dark .legal li { color: #d4d4d8; }
        .legal ul { list-style: disc; padding-left: 1.25rem; margin: .5rem 0 1rem; }
        .legal li { margin: .25rem 0; }
        .legal a { color: #0f766e; font-weight: 600; }
        .dark .legal a { color: #2ee9c9; }
    </style>
</head>
<body class="min-h-screen bg-white font-sans text-zinc-950 antialiased dark:bg-zinc-950 dark:text-zinc-100">
    <header class="sticky top-0 z-40 border-b border-zinc-200/80 bg-white/85 backdrop-blur-lg dark:border-white/10 dark:bg-zinc-950/85">
        <div class="mx-auto flex max-w-7xl items-center justify-between gap-2 px-4 py-3 sm:px-8">
            <a href="{{ route('home') }}" class="flex items-center gap-2" aria-label="{{ config('app.name') }} home">
                <x-brand.symbol class="h-8 w-8 shrink-0" />
                <x-brand.wordmark class="whitespace-nowrap text-base tracking-[0.06em]" style="font-family: 'Sora', 'Inter', sans-serif" />
            </a>
            <a href="{{ route('home') }}" class="inline-flex items-center gap-1 text-sm text-zinc-500 hover:text-zinc-900 dark:text-zinc-400 dark:hover:text-white">
                <flux:icon name="arrow-left" class="size-4" /> {{ __('Home') }}
            </a>
        </div>
    </header>

    <main class="mx-auto max-w-3xl px-5 py-12 sm:px-8 sm:py-16">
        <p class="text-sm font-semibold uppercase tracking-wider text-teal-700 dark:text-teal-300">{{ __('Legal') }}</p>
        <h1 class="mt-2 text-3xl font-bold tracking-tight sm:text-4xl" style="font-family: 'Sora', 'Inter', sans-serif">{{ $title }}</h1>
        <p class="mt-3 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Last updated :date', ['date' => $updated]) }}</p>

        <div class="legal mt-8">
            {{ $slot }}
        </div>
    </main>

    <x-site-footer />
    @fluxScripts
</body>
</html>
