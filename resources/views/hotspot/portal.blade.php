<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __(':shop Hotspot', ['shop' => $shop->name]) }}</title>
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

    // Phase 3 (2026-12-18): structured portal design -- see
    // App\Support\PortalDesign. Every value is from a closed set or a
    // validated hex colour, and is escaped below.
    $design = $portalDesign ?? (\App\Support\PortalDesign::defaults() + ['background_url' => null]);
    $isLightTheme = in_array($hotspotTemplate ?? null, [\App\Support\HotspotTemplateCatalog::BRIGHT_MINIMAL, \App\Support\HotspotTemplateCatalog::SUNSET_WARM], true);
    $brandColor = $design['accent_color'] ?: ($shop->tenant->brand_color ?? '#10b981');
    $fontStack = \App\Support\PortalDesign::fontStack($design['font']);
    $cardClass = match ($design['card_style']) {
        'glass' => 'border border-white/40 bg-white/80 shadow-lg backdrop-blur-md',
        'outline' => 'border-2 border-zinc-300 bg-white',
        default => 'border border-white/10 bg-white shadow-sm',
    };
    // The voucher box can be hidden only while there's another way in:
    // with online payments off, it's the customer's only option.
    $showVoucherBox = $design['show_voucher_box'] || ! ($onlinePaymentsEnabled ?? true) || $packages->isEmpty();
@endphp
</head>
<body class="min-h-screen {{ $theme['body'] }} antialiased" style="--brand: {{ $brandColor }};{{ $fontStack ? ' font-family: '.$fontStack.';' : '' }}">
    @if ($design['background_url'])
        {{-- Custom background with a tone-matched overlay: dark templates
             darken the photo, light templates lighten it, so text stays
             readable either way. --}}
        <div class="pointer-events-none fixed inset-0 -z-10 bg-cover bg-center" style="background-image: url('{{ $design['background_url'] }}')"></div>
        <div class="pointer-events-none fixed inset-0 -z-10" style="background-color: {{ $isLightTheme ? '#ffffff' : '#000000' }}; opacity: {{ $design['overlay'] / 100 }}"></div>
    @endif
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
                return __('Not set');
            }

            if ($seconds >= 86400) {
                $days = (int) round($seconds / 86400);

                return $days.' '.trans_choice(':count day|:count days', $days);
            }

            if ($seconds >= 3600) {
                $hours = (int) round($seconds / 3600);

                return $hours.' '.trans_choice(':count hour|:count hours', $hours);
            }

            $minutes = (int) max(1, round($seconds / 60));

            return $minutes.' '.trans_choice(':count minute|:count minutes', $minutes);
        };

        $formatData = function (?int $bytes): string {
            if (! $bytes) {
                return __('Unlimited');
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
                {{ __('Preview mode -- this is how the page will look. Buttons are disabled here.') }}
            </div>
        @endif
        <header class="flex items-start justify-between gap-3 border-b {{ $theme['border'] }} pb-4 sm:gap-4 sm:pb-5">
            <div class="flex min-w-0 gap-3 sm:gap-4">
                @if ($logoImageUrl)
                    <img src="{{ $logoImageUrl }}" alt="{{ __(':name logo', ['name' => $tenant->company_name]) }}" class="h-11 w-11 shrink-0 rounded-lg border {{ $theme['border'] }} bg-white object-cover sm:h-14 sm:w-14">
                @else
                    <span class="grid h-11 w-11 shrink-0 place-items-center rounded-lg text-base font-semibold text-white sm:h-14 sm:w-14 sm:text-lg" style="background-color: var(--brand)">{{ str($tenant->company_name)->substr(0, 1)->upper() }}</span>
                @endif
                <div class="min-w-0">
                    <p class="truncate text-sm font-medium" style="color: var(--brand)">{{ $tenant->company_name }}</p>
                    <h1 class="mt-1 truncate text-xl font-semibold sm:text-3xl">{{ $shop->name }}</h1>
                    <p class="mt-1 max-w-2xl text-xs {{ $theme['muted'] }} sm:mt-2 sm:text-sm">{{ $shop->portal_welcome_message ?: ($tenant->public_site_tagline ?: __('Choose an internet plan for this device.')) }}</p>
                    <p class="mt-1 text-xs {{ $theme['muted'] }} sm:mt-2 sm:text-sm">{{ __('Device :mac', ['mac' => $macAddress]) }}</p>
                </div>
            </div>
        </header>

        @if ($design['show_banner'] && ($heroImageUrl || $flyerImageUrl || $slideImageUrls->isNotEmpty()))
            <section class="grid gap-3 border-b {{ $theme['border'] }} py-4 sm:gap-4 sm:py-6 lg:grid-cols-[1.4fr_0.8fr]">
                @if ($heroImageUrl)
                    <img src="{{ $heroImageUrl }}" alt="{{ $tenant->company_name }} hero" class="h-28 w-full rounded-lg border {{ $theme['border'] }} object-cover sm:h-64">
                @else
                    <div class="rounded-lg border {{ $theme['border'] }} {{ $theme['surface'] }} p-4 sm:p-6">
                        <p class="text-sm font-medium" style="color: var(--brand)">{{ __('Welcome') }}</p>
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
                <p class="text-sm font-medium" style="color: var(--brand)">{{ __('Free trial active — ends :when', ['when' => $activeTrialSubscription->expires_at->diffForHumans()]) }}</p>
                <p class="mt-1 text-xs {{ $theme['muted'] }} sm:text-sm">{{ __('Pick a package below any time to continue seamlessly once your trial ends — no need to disconnect or wait.') }}</p>
            </section>
        @endif

        <section class="py-4 sm:py-8">
            <h2 class="text-lg font-semibold">{{ $design['heading'] ?: 'Choose internet access' }}</h2>

            <flux:accordion exclusive transition class="mt-3 rounded-lg {{ $cardClass }} px-3 py-3 text-zinc-950 sm:mt-5 sm:px-5 sm:py-5">
                @if ($showVoucherBox && $design['voucher_position'] === 'top')
                    @include('hotspot.partials.portal-voucher-item')
                @endif

                @forelse ($packages as $package)
                    <flux:accordion.item heading="{{ $package->name }} — {{ $package->currency }} {{ number_format($package->price, 0) }}" :expanded="$errors->has('phone') && (int) old('package_id') === $package->id">
                        <div x-data="{ paying: false, testing: false, asVoucher: false }">
                            <p class="text-xs text-zinc-500">{{ $formatDuration($package->limit_uptime_seconds) }} / {{ $formatData($package->data_limit_bytes) }} / {{ $package->speed_limit_profile }}</p>

                            <dl class="mt-3 grid grid-cols-3 gap-2 text-xs text-zinc-600 sm:block sm:space-y-2 sm:text-sm">
                                <div class="rounded-md bg-zinc-50 p-2 sm:flex sm:justify-between sm:gap-4 sm:bg-transparent sm:p-0">
                                    <dt>{{ __('Speed') }}</dt>
                                    <dd class="mt-1 font-medium text-zinc-950 sm:mt-0">{{ $package->speed_limit_profile }}</dd>
                                </div>
                                <div class="rounded-md bg-zinc-50 p-2 sm:flex sm:justify-between sm:gap-4 sm:bg-transparent sm:p-0">
                                    <dt>{{ __('Time') }}</dt>
                                    <dd class="mt-1 font-medium text-zinc-950 sm:mt-0">{{ $formatDuration($package->limit_uptime_seconds) }}</dd>
                                </div>
                                <div class="rounded-md bg-zinc-50 p-2 sm:flex sm:justify-between sm:gap-4 sm:bg-transparent sm:p-0">
                                    <dt>{{ __('Data') }}</dt>
                                    <dd class="mt-1 font-medium text-zinc-950 sm:mt-0">{{ $formatData($package->data_limit_bytes) }}</dd>
                                </div>
                                @if ($package->fup_data_threshold_bytes && $package->fup_speed_limit_profile)
                                    <div class="col-span-3 rounded-md bg-zinc-50 p-2 sm:flex sm:justify-between sm:gap-4 sm:bg-transparent sm:p-0">
                                        <dt>{{ __('Fair use') }}</dt>
                                        <dd class="mt-1 font-medium text-zinc-950 sm:mt-0 sm:text-right">{{ __('After :data: :speed', ['data' => $formatData($package->fup_data_threshold_bytes), 'speed' => $package->fup_speed_limit_profile]) }}</dd>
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
                                        <label for="payment_method" class="mb-2 block text-xs font-medium text-zinc-500">{{ __('Pay with') }}</label>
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
                                            <label for="phone-{{ $package->id }}" class="mb-1 block text-xs font-medium text-zinc-500">{{ $shop->require_customer_phone ? __('Phone number') : __('Phone number (optional)') }}</label>
                                            <input type="tel" name="phone" id="phone-{{ $package->id }}" value="{{ old('phone') }}" placeholder="{{ __('e.g. :example', ['example' => \App\Support\PhoneNumbers::example($shop->tenant?->country)]) }}" maxlength="15" class="w-full rounded-md border border-zinc-300 px-3 py-2 text-sm text-zinc-700" @if ($shop->require_customer_phone) required @endif>
                                            @error('phone')
                                                <p class="mt-2 text-xs text-red-600">{{ $message }}</p>
                                            @enderror
                                        </div>
                                    @endif
                                    @if ($shop->collect_customer_email)
                                        <div>
                                            <label for="email-{{ $package->id }}" class="mb-1 block text-xs font-medium text-zinc-500">{{ __('Email (optional)') }}</label>
                                            <input type="email" name="email" id="email-{{ $package->id }}" value="{{ old('email') }}" placeholder="{{ __('In case we need to follow up') }}" class="w-full rounded-md border border-zinc-300 px-3 py-2 text-sm text-zinc-700">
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
                                        <span class="text-xs text-zinc-600">{{ __('Buy as a voucher code instead — use it later, or give it to another device/person.') }}</span>
                                    </label>

                                    <button class="flex w-full items-center justify-center gap-2 rounded-md px-3 py-2 text-sm font-medium text-white disabled:cursor-wait disabled:opacity-75" style="background-color: var(--brand)" :disabled="paying || {{ ($previewMode ?? false) ? 'true' : 'false' }}">
                                        <span x-show="paying" class="h-4 w-4 animate-spin rounded-full border-2 border-white/30 border-t-white"></span>
                                        <span x-text="paying ? (asVoucher ? @js(__('Generating code...')) : @js(__('Opening payment...'))) : (asVoucher ? @js(__('Buy voucher code')) : @js(__('Continue to payment')))">{{ __('Continue to payment') }}</span>
                                    </button>
                                </form>
                            @else
                                <div class="mt-3 rounded-md bg-zinc-50 p-3 sm:mt-5">
                                    <p class="text-xs font-medium text-zinc-600">{{ __('Contact us to get a code for this package:') }}</p>
                                    <div class="mt-2">
                                        <x-hotspot.contact-icons :phone="$shop->contactPhone()" :region="$shop->tenant?->country" />
                                    </div>
                                </div>
                            @endif

                            @if ($shop->allow_test_access && ($freeAccessAllowed ?? $onlinePaymentsEnabled))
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
                                        <span x-text="testing ? @js(__('Connecting...')) : @js(__('Start test access'))">{{ __('Start test access') }}</span>
                                    </button>
                                </form>
                            @endif
                        </div>
                    </flux:accordion.item>
                @empty
                    <p class="py-5 text-sm text-zinc-500">{{ __('No active packages are available for this hotspot yet.') }}</p>
                @endforelse

                @if ($showVoucherBox && $design['voucher_position'] === 'bottom')
                    @include('hotspot.partials.portal-voucher-item')
                @endif

                @if ($shop->trial_enabled && ($freeAccessAllowed ?? $onlinePaymentsEnabled))
                    <flux:accordion.item heading="Free trial{{ $trialUsesRemaining > 0 ? ' — '.$trialUsesRemaining.' left today' : ' — used up for today' }}" :expanded="$errors->has('trial')">
                        <div x-data="{ starting: false }">
                            @error('trial')
                                <p class="mb-3 text-xs text-red-600">{{ $message }}</p>
                            @enderror

                            @if ($trialUsesRemaining > 0)
                                <p class="text-sm text-zinc-500">
                                    {{ __('Try this hotspot free for :duration at :speed.', ['duration' => $formatDuration($shop->trial_duration_minutes * 60), 'speed' => $shop->trial_speed_limit_profile]) }}
                                    {{ trans_choice(':count use left on this device today.|:count uses left on this device today.', $trialUsesRemaining) }}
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
                                        <span x-text="starting ? @js(__('Connecting...')) : @js(__('Start free trial'))">{{ __('Start free trial') }}</span>
                                    </button>
                                </form>
                            @else
                                <p class="text-sm text-zinc-500">{{ __('This device has used today\'s free trial. Come back tomorrow, or choose a package above.') }}</p>
                            @endif
                        </div>
                    </flux:accordion.item>
                @endif
            </flux:accordion>
        </section>

        <x-hotspot.language-switcher class="mt-6 {{ $theme['muted'] }}" />

        @unless ($hidePoweredBy ?? false)
            <footer class="mt-auto border-t {{ $theme['border'] }} pt-5 text-xs {{ $theme['muted'] }}">
                <p>{{ __('Powered by') }} <a href="{{ route('home') }}" target="_blank" rel="noopener" class="{{ $theme['footerLink'] }} underline">{{ $poweredByText }}</a>.</p>
            </footer>
        @endunless
    </main>

    @fluxScripts
</body>
</html>
