<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $shop->name }} Hotspot</title>
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=inter:400,500,600,700,800&display=swap" rel="stylesheet">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <style>[x-cloak] { display: none !important; }</style>
@php
    // "custom hotspot login screen, template builder... template gallery
    // + config panel" (2026-12-12) -- every template reuses this exact
    // same markup/forms/Alpine state, reskinned purely via these tokens
    // (the inner accordion card is already a light panel regardless of
    // theme, so only the outer shell -- body/header/hero/trial-banner/
    // footer -- actually needs one). A second, independently-duplicated
    // page was deliberately rejected: the captive portal's payment/
    // voucher/trial forms have to keep working correctly no matter which
    // template a tenant picks, and two copies of that logic risks them
    // silently drifting apart. Computed here, before <body>, since its
    // own class attribute needs $theme immediately.
    $theme = match ($hotspotTemplate ?? \App\Support\HotspotTemplateCatalog::DEFAULT_KEY) {
        // "a cool, professional navy theme" -- Tailwind's slate scale is
        // genuinely blue-tinted (unlike zinc's neutral gray), so this
        // reads as a distinct hue family, not just "darker/lighter zinc".
        \App\Support\HotspotTemplateCatalog::MIDNIGHT_BLUE => [
            'body' => 'bg-slate-950 text-white',
            'border' => 'border-indigo-400/20',
            'surface' => 'bg-indigo-400/[0.08]',
            'muted' => 'text-slate-300',
            'footerLink' => 'text-slate-300 hover:text-white',
        ],
        \App\Support\HotspotTemplateCatalog::BRIGHT_MINIMAL => [
            'body' => 'bg-zinc-50 text-zinc-900',
            'border' => 'border-zinc-200',
            'surface' => 'bg-zinc-100',
            'muted' => 'text-zinc-500',
            'footerLink' => 'text-zinc-500 hover:text-zinc-900',
        ],
        // "a refined charcoal theme with gold accents -- a premium,
        // boardroom feel."
        \App\Support\HotspotTemplateCatalog::EXECUTIVE_SLATE => [
            'body' => 'bg-neutral-900 text-amber-50',
            'border' => 'border-amber-400/20',
            'surface' => 'bg-amber-400/[0.06]',
            'muted' => 'text-neutral-400',
            'footerLink' => 'text-amber-200/80 hover:text-amber-100',
        ],
        // "a deep emerald theme with warm gold highlights -- a luxury
        // storefront look."
        \App\Support\HotspotTemplateCatalog::EMERALD_LUXE => [
            'body' => 'bg-emerald-950 text-white',
            'border' => 'border-amber-300/20',
            'surface' => 'bg-emerald-400/[0.08]',
            'muted' => 'text-emerald-200/80',
            'footerLink' => 'text-amber-200/80 hover:text-white',
        ],
        // "an inviting warm-toned light theme with amber accents."
        \App\Support\HotspotTemplateCatalog::SUNSET_WARM => [
            'body' => 'bg-orange-50 text-zinc-900',
            'border' => 'border-orange-200',
            'surface' => 'bg-orange-100/70',
            'muted' => 'text-zinc-600',
            'footerLink' => 'text-orange-700 hover:text-zinc-900',
        ],
        default => [
            'body' => 'bg-zinc-950 text-white',
            'border' => 'border-white/10',
            'surface' => 'bg-white/[0.04]',
            'muted' => 'text-zinc-300',
            'footerLink' => 'text-zinc-300 hover:text-white',
        ],
    };
@endphp
</head>
<body class="min-h-screen {{ $theme['body'] }} antialiased" style="--brand: {{ $shop->tenant->brand_color ?? '#10b981' }}">
    @php
        $tenant = $shop->tenant;
        // 2026-11-13: a shop's own Client-set portal banner (Phase 2 self-
        // service branding) takes priority over the tenant-wide hero image
        // when set, reusing the exact same hero slot below rather than a
        // second image region -- the Client's own shop is what a customer
        // standing in front of it should see first.
        $heroImageUrl = $shop->portal_banner_path
            ? \Illuminate\Support\Facades\Storage::disk('public')->url($shop->portal_banner_path)
            : ($tenant->hero_image_path ? \Illuminate\Support\Facades\Storage::disk('public')->url($tenant->hero_image_path) : null);
        $flyerImageUrl = $tenant->flyer_image_path ? \Illuminate\Support\Facades\Storage::disk('public')->url($tenant->flyer_image_path) : null;
        $logoImageUrl = $tenant->logo_image_path ? \Illuminate\Support\Facades\Storage::disk('public')->url($tenant->logo_image_path) : null;
        $slideImageUrls = collect($tenant->public_site_slides ?? [])
            ->map(fn ($path) => \Illuminate\Support\Facades\Storage::disk('public')->url($path));

        $formatDuration = function (?int $seconds): string {
            if (! $seconds) {
                return 'Not set';
            }

            if ($seconds >= 86400) {
                $days = (int) round($seconds / 86400);

                return $days.' '.\Illuminate\Support\Str::plural('day', $days);
            }

            if ($seconds >= 3600) {
                $hours = (int) round($seconds / 3600);

                return $hours.' '.\Illuminate\Support\Str::plural('hour', $hours);
            }

            $minutes = (int) max(1, round($seconds / 60));

            return $minutes.' '.\Illuminate\Support\Str::plural('minute', $minutes);
        };

        $formatData = function (?int $bytes): string {
            if (! $bytes) {
                return 'Unlimited';
            }

            return number_format($bytes / 1073741824, $bytes % 1073741824 === 0 ? 0 : 1).' GB';
        };

        $gatewayKey = $shop->paymentGateway();
        $gatewayName = $shop->paymentGatewayName();
        $gatewayLogoUrl = $shop->paymentGatewayLogoUrl();
    @endphp

    <main class="mx-auto flex min-h-screen w-full max-w-5xl flex-col px-3 py-4 sm:px-5 sm:py-8">
        @if ($previewMode ?? false)
            {{-- "can we have preview of the template on mobile" (2026-12-12)
                 -- HotspotTemplatePreviewController renders this exact same
                 view with real shop branding/packages but no real
                 router/customer behind it; every submit button below is
                 force-disabled via this same flag so a preview visit can
                 never trigger a real payment/voucher/trial action. --}}
            {{-- A solid, opaque pill rather than a translucent-over-body
                 tint -- this has to stay legible against every template's
                 body color, light or dark, not just the one being
                 previewed right now. --}}
            <div class="mb-3 rounded-md bg-amber-600 px-3 py-2 text-center text-xs font-medium text-white">
                Preview mode -- this is how the page will look. Buttons are disabled here.
            </div>
        @endif
        <header class="flex items-start justify-between gap-3 border-b {{ $theme['border'] }} pb-4 sm:gap-4 sm:pb-5">
            <div class="flex min-w-0 gap-3 sm:gap-4">
                @if ($logoImageUrl)
                    <img src="{{ $logoImageUrl }}" alt="{{ $tenant->company_name }} logo" class="h-11 w-11 shrink-0 rounded-lg border {{ $theme['border'] }} bg-white object-cover sm:h-14 sm:w-14">
                @else
                    <span class="grid h-11 w-11 shrink-0 place-items-center rounded-lg text-base font-semibold text-white sm:h-14 sm:w-14 sm:text-lg" style="background-color: var(--brand)">{{ str($tenant->company_name)->substr(0, 1)->upper() }}</span>
                @endif
                <div class="min-w-0">
                    <p class="truncate text-sm font-medium" style="color: var(--brand)">{{ $tenant->company_name }}</p>
                    <h1 class="mt-1 truncate text-xl font-semibold sm:text-3xl">{{ $shop->name }}</h1>
                    <p class="mt-1 max-w-2xl text-xs {{ $theme['muted'] }} sm:mt-2 sm:text-sm">{{ $shop->portal_welcome_message ?: ($tenant->public_site_tagline ?: 'Choose an internet plan for this device.') }}</p>
                    <p class="mt-1 text-xs {{ $theme['muted'] }} sm:mt-2 sm:text-sm">Device {{ $macAddress }}</p>
                </div>
            </div>
            <div class="hidden rounded-md border {{ $theme['border'] }} px-3 py-2 text-right text-xs {{ $theme['muted'] }} sm:block">
                <p>{{ $router->nas_identifier }}</p>
                <p>{{ $router->wireguard_internal_ip }}</p>
            </div>
        </header>

        @if ($heroImageUrl || $flyerImageUrl || $slideImageUrls->isNotEmpty())
            <section class="grid gap-3 border-b {{ $theme['border'] }} py-4 sm:gap-4 sm:py-6 lg:grid-cols-[1.4fr_0.8fr]">
                @if ($heroImageUrl)
                    <img src="{{ $heroImageUrl }}" alt="{{ $tenant->company_name }} hero" class="h-28 w-full rounded-lg border {{ $theme['border'] }} object-cover sm:h-64">
                @else
                    <div class="rounded-lg border {{ $theme['border'] }} {{ $theme['surface'] }} p-4 sm:p-6">
                        <p class="text-sm font-medium" style="color: var(--brand)">Welcome</p>
                        <p class="mt-2 text-lg font-semibold sm:mt-3 sm:text-2xl">{{ $tenant->public_site_tagline ?: 'Internet access for this hotspot.' }}</p>
                    </div>
                @endif

                <div class="grid gap-3 sm:gap-4">
                    @if ($flyerImageUrl)
                        <img src="{{ $flyerImageUrl }}" alt="{{ $tenant->company_name }} flyer" class="h-28 w-full rounded-lg border {{ $theme['border'] }} object-cover sm:h-64">
                    @endif

                    @if ($slideImageUrls->isNotEmpty())
                        <div class="grid gap-3 {{ $flyerImageUrl ? 'grid-cols-2' : 'grid-cols-3' }}">
                            @foreach ($slideImageUrls->take($flyerImageUrl ? 2 : 3) as $slideImageUrl)
                                <img src="{{ $slideImageUrl }}" alt="{{ $tenant->company_name }} offer {{ $loop->iteration }}" class="h-16 w-full rounded-lg border {{ $theme['border'] }} object-cover sm:h-24">
                            @endforeach
                        </div>
                    @endif
                </div>
            </section>
        @endif

        @if ($activeTrialSubscription)
            <section class="mt-4 rounded-lg border {{ $theme['border'] }} {{ $theme['surface'] }} px-4 py-3 sm:mt-6">
                <p class="text-sm font-medium" style="color: var(--brand)">Free trial active — ends {{ $activeTrialSubscription->expires_at->diffForHumans() }}</p>
                <p class="mt-1 text-xs {{ $theme['muted'] }} sm:text-sm">Pick a package below any time to continue seamlessly once your trial ends — no need to disconnect or wait.</p>
            </section>
        @endif

        <section class="py-4 sm:py-8">
            <h2 class="text-lg font-semibold">Choose internet access</h2>

            <flux:accordion exclusive transition class="mt-3 rounded-lg border border-white/10 bg-white px-3 py-3 text-zinc-950 shadow-sm sm:mt-5 sm:px-5 sm:py-5">
                <flux:accordion.item heading="Have a voucher?" expanded>
                    <div x-data="{ redeeming: false }">
                        <div class="flex flex-col justify-between gap-3 sm:flex-row sm:items-center">
                            <p class="text-sm text-zinc-500">Enter your voucher code.</p>
                            <span class="shrink-0 rounded-md bg-zinc-100 px-2 py-1 text-xs font-medium text-zinc-600">One-time code</span>
                        </div>

                        <form method="POST" action="{{ route('hotspot.voucher.redeem') }}" class="mt-4 grid gap-2 sm:grid-cols-[1fr_auto]" @submit="redeeming = true">
                            @csrf
                            <input type="hidden" name="mac" value="{{ $macAddress }}">
                            <input type="hidden" name="nasid" value="{{ $router->nas_identifier }}">
                            @if ($loginUrl)
                                <input type="hidden" name="link-login" value="{{ $loginUrl }}">
                            @endif
                            @if ($originalUrl)
                                <input type="hidden" name="link-orig" value="{{ $originalUrl }}">
                            @endif
                            <div>
                                <input name="voucher_code" value="{{ old('voucher_code') }}" placeholder="Enter voucher code" class="w-full rounded-md border border-zinc-300 px-3 py-2 text-sm font-medium uppercase tracking-wide" required>
                                @error('voucher_code')
                                    <p class="mt-2 text-xs text-red-600">{{ $message }}</p>
                                @enderror
                            </div>
                            <button class="flex items-center justify-center gap-2 rounded-md px-4 py-2 text-sm font-medium text-white disabled:cursor-wait disabled:opacity-75" style="background-color: var(--brand)" :disabled="redeeming || {{ ($previewMode ?? false) ? 'true' : 'false' }}">
                                <span x-show="redeeming" class="h-4 w-4 animate-spin rounded-full border-2 border-white/30 border-t-white"></span>
                                <span x-text="redeeming ? 'Checking...' : 'Redeem voucher'">Redeem voucher</span>
                            </button>
                        </form>

                        @if ($shop->contactPhone())
                            <div class="mt-3">
                                <p class="text-xs font-medium text-zinc-500">Don't have a code? Reach us to get one:</p>
                                <div class="mt-2">
                                    <x-hotspot.contact-icons :phone="$shop->contactPhone()" />
                                </div>
                            </div>
                        @endif

                        {{--
                            2026-11-09, direct request: a display-only fallback
                            for customers who can't finish online checkout, or
                            prefer to pay by transfer and message in afterward --
                            independent of whichever gateway is actually active,
                            per-shop opt-in (show_bank_transfer_fallback, off by
                            default). No automated payment-to-voucher linking in
                            this first pass: the customer still messages the
                            tenant their reference after transferring, who then
                            issues a voucher by hand from the admin panel.

                            2026-11-10, direct follow-up: collapsed behind the
                            info icon by default (click to reveal, not hover --
                            this is a touch-first mobile page) rather than
                            always shown, plus a copy button on the account
                            number itself so it doesn't need to be retyped by
                            hand into a banking app.
                        --}}
                        @if ($shop->show_bank_transfer_fallback && filled($bankTransferFallback['account_number'] ?? null))
                            <div class="mt-4 rounded-md border border-zinc-200 bg-zinc-50" x-data="{ showBankDetails: false, copied: false }">
                                <button type="button" @click="showBankDetails = ! showBankDetails" class="flex w-full items-center justify-between gap-2 p-3 text-left">
                                    <span class="flex items-center gap-2 text-xs font-medium text-zinc-700">
                                        <flux:icon.information-circle class="size-4 shrink-0 text-zinc-400" />
                                        Prefer to pay by transfer?
                                    </span>
                                    <flux:icon.chevron-down class="size-4 shrink-0 text-zinc-400 transition-transform" x-bind:class="showBankDetails ? '-rotate-180' : ''" />
                                </button>

                                <div x-show="showBankDetails" x-collapse x-cloak class="px-3 pb-3">
                                    <dl class="space-y-1 text-xs text-zinc-600">
                                        @if (filled($bankTransferFallback['bank_name'] ?? null))
                                            <div class="flex justify-between gap-3"><dt>Bank</dt><dd class="font-medium text-zinc-950">{{ $bankTransferFallback['bank_name'] }}</dd></div>
                                        @endif
                                        @if (filled($bankTransferFallback['account_name'] ?? null))
                                            <div class="flex justify-between gap-3"><dt>Account name</dt><dd class="font-medium text-zinc-950">{{ $bankTransferFallback['account_name'] }}</dd></div>
                                        @endif
                                        <div class="flex items-center justify-between gap-3">
                                            <dt>Account number</dt>
                                            <dd class="flex items-center gap-2">
                                                <span class="font-mono font-medium text-zinc-950">{{ $bankTransferFallback['account_number'] }}</span>
                                                <button
                                                    type="button"
                                                    class="flex shrink-0 items-center gap-1 rounded-md border border-zinc-300 bg-white px-1.5 py-0.5 text-[11px] font-medium text-zinc-600"
                                                    @click="copied = await window.copyText(@js($bankTransferFallback['account_number'])); setTimeout(() => copied = false, 1800)"
                                                >
                                                    <flux:icon.clipboard x-show="! copied" class="size-3" />
                                                    <span x-show="! copied">Copy</span>
                                                    <span x-cloak x-show="copied">Copied</span>
                                                </button>
                                            </dd>
                                        </div>
                                    </dl>
                                    <p class="mt-2 text-xs leading-5 text-zinc-500">
                                        {{ filled($bankTransferFallback['instructions'] ?? null) ? $bankTransferFallback['instructions'] : 'Send to this account, then message us your reference'.($shop->contactPhone() ? ' at '.$shop->contactPhone() : '').' for a voucher code.' }}
                                    </p>
                                </div>
                            </div>
                        @endif
                    </div>
                </flux:accordion.item>

                @forelse ($packages as $package)
                    <flux:accordion.item heading="{{ $package->name }} — {{ $package->currency }} {{ number_format($package->price, 0) }}" :expanded="$errors->has('phone') && (int) old('package_id') === $package->id">
                        <div x-data="{ paying: false, testing: false, asVoucher: false }">
                            <p class="text-xs text-zinc-500">{{ $formatDuration($package->limit_uptime_seconds) }} / {{ $formatData($package->data_limit_bytes) }} / {{ $package->speed_limit_profile }}</p>

                            <dl class="mt-3 grid grid-cols-3 gap-2 text-xs text-zinc-600 sm:block sm:space-y-2 sm:text-sm">
                                <div class="rounded-md bg-zinc-50 p-2 sm:flex sm:justify-between sm:gap-4 sm:bg-transparent sm:p-0">
                                    <dt>Speed</dt>
                                    <dd class="mt-1 font-medium text-zinc-950 sm:mt-0">{{ $package->speed_limit_profile }}</dd>
                                </div>
                                <div class="rounded-md bg-zinc-50 p-2 sm:flex sm:justify-between sm:gap-4 sm:bg-transparent sm:p-0">
                                    <dt>Time</dt>
                                    <dd class="mt-1 font-medium text-zinc-950 sm:mt-0">{{ $formatDuration($package->limit_uptime_seconds) }}</dd>
                                </div>
                                <div class="rounded-md bg-zinc-50 p-2 sm:flex sm:justify-between sm:gap-4 sm:bg-transparent sm:p-0">
                                    <dt>Data</dt>
                                    <dd class="mt-1 font-medium text-zinc-950 sm:mt-0">{{ $formatData($package->data_limit_bytes) }}</dd>
                                </div>
                                @if ($package->fup_data_threshold_bytes && $package->fup_speed_limit_profile)
                                    <div class="col-span-3 rounded-md bg-zinc-50 p-2 sm:flex sm:justify-between sm:gap-4 sm:bg-transparent sm:p-0">
                                        <dt>Fair use</dt>
                                        <dd class="mt-1 font-medium text-zinc-950 sm:mt-0 sm:text-right">After {{ $formatData($package->fup_data_threshold_bytes) }}: {{ $package->fup_speed_limit_profile }}</dd>
                                    </div>
                                @endif
                            </dl>
                            {{--
                                2026-12-14, direct request: a super admin can
                                turn off online payments for a cash/voucher-
                                only tenant -- the package DETAILS above
                                always stay visible (so customers still know
                                what's on offer/priced), only the actual
                                online "pay now" mechanism is replaced with
                                a way to request a code by phone/SMS/
                                WhatsApp instead.
                            --}}
                            @if ($onlinePaymentsEnabled)
                                <form method="POST" action="{{ route('hotspot.pay') }}" class="mt-3 space-y-2 sm:mt-5 sm:space-y-3" @submit="paying = true">
                                    @csrf
                                    <input type="hidden" name="package_id" value="{{ $package->id }}">
                                    <input type="hidden" name="mac" value="{{ $macAddress }}">
                                    <input type="hidden" name="nasid" value="{{ $router->nas_identifier }}">
                                    <fieldset>
                                        <label for="payment_method" class="mb-2 block text-xs font-medium text-zinc-500">Pay with</label>
                                        @if ($gatewayKey === \App\Support\PaymentGatewayCatalog::FLUTTERWAVE)
                                            <select name="payment_method" id="payment_method" class="w-full rounded-md border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-700">
                                                @foreach ([['opay', 'OPay'], ['bank_transfer', 'Bank Transfer'], ['card', 'Card']] as [$methodValue, $methodLabel])
                                                    <option value="{{ $methodValue }}">{{ $methodLabel }}</option>
                                                @endforeach
                                            </select>
                                        @else
                                            <div class="flex items-center gap-2 rounded-md border border-zinc-200 bg-zinc-50 px-3 py-2">
                                                @if ($gatewayLogoUrl)
                                                    <img src="{{ $gatewayLogoUrl }}" alt="{{ $gatewayName }}" class="h-5 w-auto">
                                                @endif
                                                <span class="text-sm font-medium text-zinc-800">{{ $gatewayName }}</span>
                                            </div>
                                        @endif
                                    </fieldset>
                                    {{--
                                        2026-10-16, direct request: some tenants need a way to
                                        follow up with a customer who gets stuck mid-payment --
                                        PortalController::pay()'s own email/phone handling was
                                        never removed when these fields were dropped from the
                                        view (2026-09-25), only the inputs themselves were, so
                                        re-adding them here needed no controller change at all.
                                        Per-shop opt-in (collect_customer_phone/email, both off
                                        by default) and optional by default. 2026-10-22: a
                                        separate require_customer_phone toggle can make phone
                                        specifically block checkout when blank -- enforced in
                                        PortalController::pay() itself (the only way to catch a
                                        direct POST, not just this form's own `required`
                                        attribute), with the HTML `required` here as the
                                        friendlier first line of defense.
                                    --}}
                                    @if ($shop->collect_customer_phone)
                                        <div>
                                            <label for="phone-{{ $package->id }}" class="mb-1 block text-xs font-medium text-zinc-500">Phone number{{ $shop->require_customer_phone ? '' : ' (optional)' }}</label>
                                            <input type="tel" name="phone" id="phone-{{ $package->id }}" value="{{ old('phone') }}" placeholder="e.g. 08012345678" maxlength="15" class="w-full rounded-md border border-zinc-300 px-3 py-2 text-sm text-zinc-700" @if ($shop->require_customer_phone) required @endif>
                                            @error('phone')
                                                <p class="mt-2 text-xs text-red-600">{{ $message }}</p>
                                            @enderror
                                        </div>
                                    @endif
                                    @if ($shop->collect_customer_email)
                                        <div>
                                            <label for="email-{{ $package->id }}" class="mb-1 block text-xs font-medium text-zinc-500">Email (optional)</label>
                                            <input type="email" name="email" id="email-{{ $package->id }}" value="{{ old('email') }}" placeholder="In case we need to follow up" class="w-full rounded-md border border-zinc-300 px-3 py-2 text-sm text-zinc-700">
                                        </div>
                                    @endif
                                    @if ($loginUrl)
                                        <input type="hidden" name="link-login" value="{{ $loginUrl }}">
                                    @endif
                                    @if ($originalUrl)
                                        <input type="hidden" name="link-orig" value="{{ $originalUrl }}">
                                    @endif

                                    {{--
                                        2026-11-09, direct request: some customers
                                        can't finish online checkout on this
                                        device, or want to buy access for another
                                        device/person to use later -- this issues
                                        a voucher code instead of granting this
                                        device access (see PortalController::pay()
                                        and HotspotPaymentConfirmationService's
                                        as_voucher branch).
                                    --}}
                                    <label class="flex items-start gap-2 rounded-md bg-zinc-50 px-3 py-2">
                                        <input type="checkbox" name="as_voucher" value="1" x-model="asVoucher" class="mt-0.5 h-4 w-4 rounded border-zinc-300">
                                        <span class="text-xs text-zinc-600">Buy as a voucher code instead — use it later, or give it to another device/person.</span>
                                    </label>

                                    <button class="flex w-full items-center justify-center gap-2 rounded-md px-3 py-2 text-sm font-medium text-white disabled:cursor-wait disabled:opacity-75" style="background-color: var(--brand)" :disabled="paying || {{ ($previewMode ?? false) ? 'true' : 'false' }}">
                                        <span x-show="paying" class="h-4 w-4 animate-spin rounded-full border-2 border-white/30 border-t-white"></span>
                                        <span x-text="paying ? (asVoucher ? 'Generating code...' : 'Opening payment...') : (asVoucher ? 'Buy voucher code' : 'Continue to payment')">Continue to payment</span>
                                    </button>
                                </form>
                            @else
                                <div class="mt-3 rounded-md bg-zinc-50 p-3 sm:mt-5">
                                    <p class="text-xs font-medium text-zinc-600">Contact us to get a code for this package:</p>
                                    <div class="mt-2">
                                        <x-hotspot.contact-icons :phone="$shop->contactPhone()" />
                                    </div>
                                </div>
                            @endif

                            @if ($shop->allow_test_access && $onlinePaymentsEnabled)
                                {{-- Debugging-only convenience for staff (allow_test_access) -- deliberately
                                     separate from the standalone "Free trial" item below (trial_enabled),
                                     which is the real customer-facing promotion. --}}
                                <form method="POST" action="{{ route('hotspot.grant') }}" class="mt-3" @submit="testing = true">
                                    @csrf
                                    <input type="hidden" name="package_id" value="{{ $package->id }}">
                                    <input type="hidden" name="mac" value="{{ $macAddress }}">
                                    <input type="hidden" name="nasid" value="{{ $router->nas_identifier }}">
                                    @if ($loginUrl)
                                        <input type="hidden" name="link-login" value="{{ $loginUrl }}">
                                    @endif
                                    @if ($originalUrl)
                                        <input type="hidden" name="link-orig" value="{{ $originalUrl }}">
                                    @endif
                                    <button class="flex w-full items-center justify-center gap-2 rounded-md border border-zinc-200 px-3 py-2 text-sm font-medium text-zinc-700 disabled:cursor-wait disabled:opacity-70" :disabled="testing || {{ ($previewMode ?? false) ? 'true' : 'false' }}">
                                        <span x-show="testing" class="h-4 w-4 animate-spin rounded-full border-2 border-zinc-300 border-t-zinc-700"></span>
                                        <span x-text="testing ? 'Connecting...' : 'Start test access'">Start test access</span>
                                    </button>
                                </form>
                            @endif
                        </div>
                    </flux:accordion.item>
                @empty
                    <p class="py-5 text-sm text-zinc-500">No active packages are available for this hotspot yet.</p>
                @endforelse

                @if ($shop->trial_enabled && $onlinePaymentsEnabled)
                    <flux:accordion.item heading="Free trial{{ $trialUsesRemaining > 0 ? ' — '.$trialUsesRemaining.' left today' : ' — used up for today' }}" :expanded="$errors->has('trial')">
                        <div x-data="{ starting: false }">
                            @error('trial')
                                <p class="mb-3 text-xs text-red-600">{{ $message }}</p>
                            @enderror

                            @if ($trialUsesRemaining > 0)
                                <p class="text-sm text-zinc-500">
                                    Try this hotspot free for {{ $formatDuration($shop->trial_duration_minutes * 60) }} at {{ $shop->trial_speed_limit_profile }}.
                                    {{ $trialUsesRemaining }} {{ \Illuminate\Support\Str::plural('use', $trialUsesRemaining) }} left on this device today.
                                </p>
                                <form method="POST" action="{{ route('hotspot.trial.start') }}" class="mt-3" @submit="starting = true">
                                    @csrf
                                    <input type="hidden" name="mac" value="{{ $macAddress }}">
                                    <input type="hidden" name="nasid" value="{{ $router->nas_identifier }}">
                                    @if ($loginUrl)
                                        <input type="hidden" name="link-login" value="{{ $loginUrl }}">
                                    @endif
                                    @if ($originalUrl)
                                        <input type="hidden" name="link-orig" value="{{ $originalUrl }}">
                                    @endif
                                    <button class="flex w-full items-center justify-center gap-2 rounded-md px-3 py-2 text-sm font-medium text-white disabled:cursor-wait disabled:opacity-75" style="background-color: var(--brand)" :disabled="starting || {{ ($previewMode ?? false) ? 'true' : 'false' }}">
                                        <span x-show="starting" class="h-4 w-4 animate-spin rounded-full border-2 border-white/30 border-t-white"></span>
                                        <span x-text="starting ? 'Connecting...' : 'Start free trial'">Start free trial</span>
                                    </button>
                                </form>
                            @else
                                <p class="text-sm text-zinc-500">This device has used today's free trial. Come back tomorrow, or choose a package above.</p>
                            @endif
                        </div>
                    </flux:accordion.item>
                @endif
            </flux:accordion>
        </section>

        @unless ($hidePoweredBy ?? false)
            <footer class="mt-auto border-t {{ $theme['border'] }} pt-5 text-xs {{ $theme['muted'] }}">
                <p>Powered by <a href="{{ route('home') }}" target="_blank" rel="noopener" class="{{ $theme['footerLink'] }} underline">{{ $poweredByText }}</a>.</p>
            </footer>
        @endunless
    </main>

    @fluxScripts
</body>
</html>
