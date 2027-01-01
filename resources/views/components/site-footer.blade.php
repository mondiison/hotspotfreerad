{{--
    The one site footer (2026-12-27): landing page, admin and client pages
    and the sign-in pages all use this, so they always match. Links point at
    the home page sections so they work from any page.
--}}
@php
    $home = route('home');
    $mailtoUrl = \App\Support\MarketingLinks::mailtoUrl();
    $whatsappUrl = \App\Support\MarketingLinks::whatsappUrl();
    $appDownloadUrl = \App\Support\MarketingLinks::appDownloadUrl();
    $linkClass = 'hover:text-zinc-950 dark:hover:text-white';
@endphp
<footer {{ $attributes->class('border-t border-zinc-200 bg-white dark:border-white/10 dark:bg-zinc-950') }}>
    <div class="mx-auto max-w-7xl px-5 py-7 sm:px-8">
        <div class="flex flex-col gap-5 lg:flex-row lg:items-center lg:justify-between">
            <div class="flex items-center gap-3">
                <a href="{{ $home }}" class="flex shrink-0 items-center gap-2" aria-label="{{ config('app.name') }}">
                    <x-brand.symbol class="h-7 w-7 shrink-0" />
                    <x-brand.wordmark class="text-sm tracking-[0.06em]" style="font-family: 'Sora', 'Inter', ui-sans-serif, system-ui, sans-serif" />
                </a>
                <p class="hidden text-sm text-zinc-500 sm:block dark:text-zinc-400">{{ __('Hotspot, PPPoE and POS billing for MikroTik networks, run from your phone.') }}</p>
            </div>

            <nav class="flex flex-wrap gap-x-5 gap-y-2 text-sm text-zinc-500 dark:text-zinc-400" aria-label="{{ __('Footer') }}">
                <a href="{{ $home }}#features" class="{{ $linkClass }}">{{ __('Features') }}</a>
                <a href="{{ $home }}#pricing" class="{{ $linkClass }}">{{ __('Pricing') }}</a>
                <a href="{{ $home }}#faq" class="{{ $linkClass }}">{{ __('FAQ') }}</a>
                @if ($appDownloadUrl)
                    <a href="{{ $appDownloadUrl }}" class="{{ $linkClass }}">{{ __('Download the app') }}</a>
                @endif
                <a href="{{ $mailtoUrl }}" class="{{ $linkClass }}">{{ __('Contact') }}</a>
                @if ($whatsappUrl)
                    <a href="{{ $whatsappUrl }}" target="_blank" rel="noopener" class="{{ $linkClass }}">{{ __('WhatsApp') }}</a>
                @endif
            </nav>
        </div>

        <div class="mt-5 flex flex-col gap-3 border-t border-zinc-200 pt-5 text-xs text-zinc-500 sm:flex-row sm:items-center sm:justify-between dark:border-white/10 dark:text-zinc-400">
            <p>&copy; {{ now()->year }} {{ config('app.name', 'MMS Radius') }}. {{ __('All rights reserved.') }}</p>
            <div class="flex flex-wrap items-center gap-x-5 gap-y-2">
                <a href="{{ route('privacy') }}" class="{{ $linkClass }}">{{ __('Privacy Policy') }}</a>
                <a href="{{ route('terms') }}" class="{{ $linkClass }}">{{ __('Terms of Service') }}</a>
                @if (request()->routeIs('home'))
                    <x-hotspot.language-switcher class="text-zinc-500 dark:text-zinc-400" />
                @endif
            </div>
        </div>
    </div>
</footer>
