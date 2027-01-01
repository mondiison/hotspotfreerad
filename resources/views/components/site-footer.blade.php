{{--
    The one site footer (2026-12-27): landing page, admin and client pages
    and the sign-in pages all use this, so they always match. Links point at
    the home page sections so they work from any page.
--}}
@php
    $home = route('home');
    $user = auth()->user();
    $mailtoUrl = \App\Support\MarketingLinks::mailtoUrl();
    $whatsappUrl = \App\Support\MarketingLinks::whatsappUrl();
    $appDownloadUrl = \App\Support\MarketingLinks::appDownloadUrl();
    $dashboardUrl = $user ? ($user->isClient() ? route('client.dashboard') : route('admin.dashboard')) : null;
    $linkClass = 'hover:text-zinc-950 dark:hover:text-white';
@endphp
<footer {{ $attributes->class('border-t border-zinc-200 bg-white dark:border-white/10 dark:bg-zinc-950') }}>
    <div class="mx-auto max-w-7xl px-5 py-12 sm:px-8">
        <div class="grid gap-10 sm:grid-cols-2 lg:grid-cols-4">
            <div>
                <a href="{{ $home }}" class="flex w-fit items-center gap-2.5">
                    <x-brand.symbol class="h-8 w-8 shrink-0" />
                    <x-brand.wordmark class="text-sm tracking-[0.06em]" style="font-family: 'Sora', 'Inter', ui-sans-serif, system-ui, sans-serif" />
                </a>
                <p class="mt-4 text-sm leading-6 text-zinc-500 dark:text-zinc-400">{{ __('Hotspot, PPPoE and POS billing for MikroTik networks, run from your phone.') }}</p>
            </div>

            <div>
                <p class="text-sm font-semibold">{{ __('Product') }}</p>
                <ul class="mt-4 space-y-3 text-sm text-zinc-500 dark:text-zinc-400">
                    <li><a href="{{ $home }}#features" class="{{ $linkClass }}">{{ __('Features') }}</a></li>
                    <li><a href="{{ $home }}#how-it-works" class="{{ $linkClass }}">{{ __('How it works') }}</a></li>
                    <li><a href="{{ $home }}#pricing" class="{{ $linkClass }}">{{ __('Pricing') }}</a></li>
                    <li><a href="{{ $home }}#faq" class="{{ $linkClass }}">{{ __('FAQ') }}</a></li>
                </ul>
            </div>

            <div>
                <p class="text-sm font-semibold">{{ __('Account') }}</p>
                <ul class="mt-4 space-y-3 text-sm text-zinc-500 dark:text-zinc-400">
                    @if ($dashboardUrl)
                        <li><a href="{{ $dashboardUrl }}" class="{{ $linkClass }}">{{ __('Dashboard') }}</a></li>
                    @else
                        <li><a href="{{ route('login') }}" class="{{ $linkClass }}">{{ __('Sign in') }}</a></li>
                        <li><a href="{{ route('password.request') }}" class="{{ $linkClass }}">{{ __('Forgot password') }}</a></li>
                    @endif
                    @if ($appDownloadUrl)
                        <li><a href="{{ $appDownloadUrl }}" class="{{ $linkClass }}">{{ __('Download the app') }}</a></li>
                    @endif
                </ul>
            </div>

            <div>
                <p class="text-sm font-semibold">{{ __('Contact') }}</p>
                <ul class="mt-4 space-y-3 text-sm text-zinc-500 dark:text-zinc-400">
                    <li><a href="{{ $mailtoUrl }}" class="{{ $linkClass }}">{{ config('mail.from.address') }}</a></li>
                    @if ($whatsappUrl)
                        <li><a href="{{ $whatsappUrl }}" target="_blank" rel="noopener" class="{{ $linkClass }}">{{ __('WhatsApp') }}</a></li>
                    @endif
                </ul>
                @if (request()->routeIs('home'))
                    <x-hotspot.language-switcher class="mt-5 text-zinc-500 dark:text-zinc-400" />
                @endif
            </div>
        </div>

        <div class="mt-12 flex flex-col gap-3 border-t border-zinc-200 pt-8 text-sm text-zinc-500 sm:flex-row sm:items-center sm:justify-between dark:border-white/10 dark:text-zinc-400">
            <p>&copy; {{ now()->year }} {{ config('app.name', 'MMS Radius') }}. {{ __('All rights reserved.') }}</p>
            <div class="flex gap-5">
                <a href="{{ route('privacy') }}" class="{{ $linkClass }}">{{ __('Privacy Policy') }}</a>
                <a href="{{ route('terms') }}" class="{{ $linkClass }}">{{ __('Terms of Service') }}</a>
            </div>
        </div>
    </div>
</footer>
