<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('Access Granted') }}</title>
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=inter:400,500,600,700,800&display=swap" rel="stylesheet">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <style>[x-cloak] { display: none !important; }</style>
</head>
@php
    $tenant = $router?->shop?->tenant;
    $brandColor = $tenant?->brand_color ?? '#10b981';
    $flyerImageUrl = $tenant?->flyer_image_path ? \Illuminate\Support\Facades\Storage::disk('public')->url($tenant->flyer_image_path) : null;

    $formatDuration = function (?int $seconds): string {
        if (! $seconds) {
            return __('0 minutes');
        }

        if ($seconds >= 86400) {
            $days = (int) round($seconds / 86400);

            return $days.' '.trans_choice(':count day|:count days', $days);
        }

        if ($seconds >= 3600) {
            $hours = intdiv($seconds, 3600);
            $minutes = intdiv($seconds % 3600, 60);

            return $hours.'h '.$minutes.'m';
        }

        $minutes = (int) max(1, round($seconds / 60));

        return $minutes.' '.trans_choice(':count minute|:count minutes', $minutes);
    };

    $formatData = function (?int $bytes): string {
        if ($bytes === null) {
            return __('Unlimited');
        }

        return number_format($bytes / 1073741824, $bytes % 1073741824 === 0 ? 0 : 1).' GB';
    };
@endphp
<body class="min-h-screen bg-zinc-950 text-white antialiased" style="--brand: {{ $brandColor }}">
    <main class="mx-auto flex min-h-screen w-full max-w-2xl flex-col justify-center px-5 py-8">
        <section class="overflow-hidden rounded-lg border border-white/10 bg-white text-zinc-950">
            @if ($flyerImageUrl)
                <img src="{{ $flyerImageUrl }}" alt="{{ $tenant->company_name }} flyer" class="h-56 w-full object-cover">
            @endif

            <div class="p-6">
                <p class="text-sm font-medium" style="color: var(--brand)">{{ __('Access provisioned') }}</p>
                <h1 class="mt-2 text-2xl font-semibold">{{ __(':plan is ready for this device.', ['plan' => $package->name]) }}</h1>
                @if ($tenant)
                    <p class="mt-2 text-sm text-zinc-600">{{ __(':name hotspot access has been added for this device.', ['name' => $tenant->company_name]) }}</p>
                @endif
                <dl class="mt-5 space-y-3 text-sm">
                    <div>
                        <dt class="text-zinc-500">{{ __('Device') }}</dt>
                        <dd class="font-mono font-medium">{{ $macAddress }}</dd>
                    </div>
                    <div>
                        <dt class="text-zinc-500">{{ __('Expires') }}</dt>
                        <dd class="font-medium">{{ $subscription->expires_at->toDayDateTimeString() }}</dd>
                    </div>
                </dl>

                {{--
                    2026-10-02, direct request: this same screen is now also
                    reached via connect() with nothing left to log in to --
                    showing a real balance (not just a static expiry
                    timestamp) is what makes "scan this to check your
                    balance" actually true, not just "see your plan name."
                --}}
                @if ($balance ?? null)
                    <div class="mt-5 rounded-lg border border-zinc-200 bg-zinc-50 p-4">
                        <p class="text-sm font-medium text-zinc-900">{{ __('Your balance') }}</p>
                        <dl class="mt-3 grid grid-cols-2 gap-3 text-sm">
                            <div class="rounded-md bg-white p-3">
                                <dt class="text-xs text-zinc-500">{{ __('Time left') }}</dt>
                                <dd class="mt-1 font-semibold text-zinc-950">{{ $formatDuration($balance['seconds_remaining']) }}</dd>
                            </div>
                            <div class="rounded-md bg-white p-3">
                                <dt class="text-xs text-zinc-500">{{ __('Data left') }}</dt>
                                <dd class="mt-1 font-semibold text-zinc-950">{{ $formatData($balance['data_remaining_bytes']) }}</dd>
                            </div>
                        </dl>
                    </div>
                @endif

                @if ($loginUrl)
                    @if ($package->is_system)
                        {{--
                            2026-10-02, direct live report: the hidden-iframe
                            submission below (shipped 2026-09-30 to avoid
                            RouterOS's own popup=true status page intercepting
                            the flow) showed "You're connected" but the device
                            genuinely had no internet -- that text was only ever
                            a fixed 2s timer, never a real confirmation, and a
                            captive-portal mini-browser (iOS's Captive Network
                            Assistant, Android's equivalent) is known to run a
                            heavily locked-down WebView that can silently refuse
                            an iframe's mixed-content form POST (our HTTPS
                            portal page submitting to MikroTik's own plain-HTTP
                            local login endpoint) without any visible error --
                            exactly "looks connected, isn't." Reverted to the
                            same main-window POST the paid/voucher flow already
                            uses in production (proven to actually authenticate
                            the device), just pointed at the portal instead of
                            the customer's original destination, and with
                            popup=true dropped -- that field was never confirmed
                            as the actual cause of the original interception,
                            only suspected, and removing it is a smaller, safer
                            change than an unproven iframe. No fake "connected"
                            text either: the browser only ever reaches the
                            portal (showing real packages) once MikroTik has
                            actually processed the login and redirected it
                            there, so landing on it IS the confirmation.
                        --}}
                        <div class="mt-6 rounded-md bg-zinc-100 p-4 text-sm text-zinc-700">
                            <div class="flex items-center gap-3">
                                <span class="h-5 w-5 shrink-0 animate-spin rounded-full border-2 border-zinc-300 border-t-zinc-900"></span>
                                <div>
                                    <p class="font-medium text-zinc-950">{{ __('Connecting this device...') }}</p>
                                    <p class="mt-1 text-xs text-zinc-500">{{ __('You will be returned to the hotspot gateway automatically.') }}</p>
                                </div>
                            </div>
                        </div>

                        <form id="mikrotik-login" method="POST" action="{{ $loginUrl }}" class="mt-4">
                            <input type="hidden" name="username" value="{{ $username }}">
                            <input type="hidden" name="password" value="{{ $password }}">
                            @if ($originalUrl)
                                <input type="hidden" name="dst" value="{{ $originalUrl }}">
                            @endif
                            <button class="w-full rounded-md px-4 py-2 text-sm font-medium text-white" style="background-color: var(--brand)">
                                {{ __('Connect now') }}
                            </button>
                        </form>

                        <script>
                            window.setTimeout(() => document.getElementById('mikrotik-login')?.submit(), 1800);
                        </script>
                    @else
                        <div class="mt-6 rounded-md bg-zinc-100 p-4 text-sm text-zinc-700">
                            <div class="flex items-center gap-3">
                                <span class="h-5 w-5 shrink-0 animate-spin rounded-full border-2 border-zinc-300 border-t-zinc-900"></span>
                                <div>
                                    <p class="font-medium text-zinc-950">{{ __('Connecting this device...') }}</p>
                                    <p class="mt-1 text-xs text-zinc-500">{{ __('You will be returned to the hotspot gateway automatically.') }}</p>
                                </div>
                            </div>
                        </div>

                        {{--
                            Reverted 2026-09-22 back to a POST form -- a GET request to link-login-only
                            was tried instead (avoiding a suspected but never actually confirmed browser
                            "insecure form" warning for HTTPS -> HTTP form submissions), but live testing
                            (Chrome DevTools) showed RouterOS just serving the static login.html file
                            again for that GET request (cache/expires headers, no login processed) --
                            this RouterOS version does not treat a GET to link-login-only as a login
                            submission at all. A real <form method="POST"> is what MikroTik's own
                            documentation actually specifies for the login-only method, and matches what
                            this app used successfully earlier in development before this got changed.
                        --}}
                        <form id="mikrotik-login" method="POST" action="{{ $loginUrl }}" class="mt-4">
                            <input type="hidden" name="username" value="{{ $username }}">
                            <input type="hidden" name="password" value="{{ $password }}">
                            <input type="hidden" name="popup" value="true">
                            @if ($originalUrl)
                                <input type="hidden" name="dst" value="{{ $originalUrl }}">
                            @endif
                            <button class="w-full rounded-md px-4 py-2 text-sm font-medium text-white" style="background-color: var(--brand)">
                                {{ __('Connect now') }}
                            </button>
                        </form>

                        <script>
                            window.setTimeout(() => document.getElementById('mikrotik-login')?.submit(), 1800);
                        </script>
                    @endif
                @elseif ($balance ?? null)
                    {{--
                        2026-10-02: reached via connect() (the self-service
                        link/QR) with an already-active subscription --
                        there's genuinely nothing left to log in to, unlike
                        the generic "reopen a website" copy below, which
                        only ever made sense for the original captive-portal
                        re-grant case.
                    --}}
                    <div class="mt-6 rounded-md bg-zinc-100 p-4 text-sm text-zinc-700">
                        {{ __('You\'re already connected on this plan -- your balance is above.') }}
                    </div>
                @else
                    <div class="mt-6 rounded-md bg-zinc-100 p-4 text-sm text-zinc-700">
                        {{ __('Access has been added in RADIUS. Reopen a website from this phone to let MikroTik authenticate the device.') }}
                    </div>
                @endif

                {{--
                    2026-09-30, direct follow-up: the auto-redirect above already
                    sends a trial grant back to the portal once, but a customer who
                    navigates away before coming back to buy a package had no way
                    to find it again -- the portal URL needs mac+nasid query params
                    they have no way to know or type themselves. $originalUrl is
                    already the portal's own return URL for the trial flow
                    specifically (see PortalController::startTrial()), so this
                    reuses it rather than building a second link -- shown only for
                    the trial's own hidden package, since a real paid/voucher grant
                    has nothing to upsell and $originalUrl there is genuinely the
                    customer's own destination, not the portal.
                --}}
                @if ($package->is_system && $originalUrl)
                    <a href="{{ $originalUrl }}" class="mt-4 block text-center text-sm font-medium underline decoration-zinc-300 underline-offset-4" style="color: var(--brand)">
                        {{ __('View packages') }}
                    </a>
                @endif

                {{--
                    2026-10-02, direct follow-up: the link above only survives
                    for as long as this captive-portal browser stays open --
                    both iOS and Android auto-close it the moment real internet
                    is confirmed, regardless of what's showing. connectUrl()
                    (PortalController::connectUrl()/connect()) is the durable
                    fallback -- scan the QR or save the link now, and it still
                    works later from a normal browser, for the rest of the
                    trial window and beyond (packages, vouchers, both).
                --}}
                @if (($connectUrl ?? null) && ($connectQrSvg ?? null))
                    <div class="mt-5 rounded-lg border border-zinc-200 bg-zinc-50 p-4 text-center">
                        <p class="text-sm font-medium text-zinc-900">{{ __('Save this for later') }}</p>
                        <p class="mt-1 text-xs leading-5 text-zinc-500">{{ __('Scan with another device, or bookmark the link below, to view packages or buy a voucher anytime -- even after this trial ends.') }}</p>
                        <div class="mt-3 flex justify-center">
                            <div class="[&_svg]:h-32 [&_svg]:w-32 rounded-md border border-zinc-200 bg-white p-2">
                                {!! $connectQrSvg !!}
                            </div>
                        </div>
                        <a href="{{ $connectUrl }}" class="mt-3 block break-all font-mono text-xs font-medium underline decoration-zinc-300 underline-offset-4" style="color: var(--brand)">
                            {{ $connectUrl }}
                        </a>
                    </div>
                @endif
            </div>
        </section>
    </main>
</body>
</html>
