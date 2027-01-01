<x-layouts.admin
    :title="$shop->exists ? 'Edit Shop' : 'Add Shop'"
    :heading="$shop->exists ? 'Edit Shop' : 'Add Shop'"
    subheading="{{ __('Shops own routers, packages, portal branding, and payment credentials.') }}"
>
    <div class="max-w-3xl space-y-6">
        @include('admin.partials.billing-usage', ['usage' => $billingUsage ?? null])

        <form method="POST" action="{{ $shop->exists ? route('admin.shops.update', $shop) : route('admin.shops.store') }}" class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-6">
        @csrf
        @if ($shop->exists)
            @method('PUT')
        @endif

        <div class="grid gap-5 md:grid-cols-2">
            <flux:field class="md:col-span-2">
                <flux:label>{{ __('Tenant') }}</flux:label>
                <flux:select name="tenant_id" required>
                    <option value="">{{ __('Select tenant') }}</option>
                    @foreach ($tenants as $tenant)
                        <option value="{{ $tenant->id }}" @selected(old('tenant_id', $shop->tenant_id) == $tenant->id)>{{ $tenant->company_name }}</option>
                    @endforeach
                </flux:select>
                <flux:error name="tenant_id" />
            </flux:field>

            <flux:field>
                <flux:label>{{ __('Shop name') }}</flux:label>
                <flux:input name="name" value="{{ old('name', $shop->name) }}" icon="building-storefront" required />
                <flux:error name="name" />
            </flux:field>

            <flux:field>
                <flux:label>{{ __('City') }}</flux:label>
                <flux:input name="location_city" value="{{ old('location_city', $shop->location_city) }}" icon="map-pin" />
                <flux:error name="location_city" />
            </flux:field>

            <flux:field>
                <flux:label>{{ __('Contact phone') }}</flux:label>
                <flux:input name="contact_phone" value="{{ old('contact_phone', $shop->contact_phone) }}" icon="phone" placeholder="{{ __('Phone number with country code') }}" />
                <flux:description>{{ __('Shown on the hotspot portal\'s "Call to get a voucher" link. Leave blank to use the tenant\'s own contact phone.') }}</flux:description>
                <flux:error name="contact_phone" />
            </flux:field>

            <flux:field>
                <flux:label>{{ __('Portal language') }}</flux:label>
                <flux:select name="portal_locale">
                    <flux:select.option value="">{{ __('Automatic (customer\'s phone language)') }}</flux:select.option>
                    @foreach (\App\Support\Locales::SUPPORTED as $code => $languageName)
                        <flux:select.option value="{{ $code }}" :selected="old('portal_locale', $shop->portal_locale) === $code">{{ $languageName }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:description>{{ __('The language the Wi-Fi portal opens in. Customers can still switch language at the bottom of the page.') }}</flux:description>
                <flux:error name="portal_locale" />
            </flux:field>

            <flux:checkbox name="is_active" value="1" :checked="(bool) old('is_active', $shop->is_active ?? true)" label="{{ __('Active') }}" />

            <flux:field class="md:col-span-2">
                <input type="hidden" name="online_payments_enabled" value="0">
                <flux:checkbox name="online_payments_enabled" value="1" :checked="(bool) old('online_payments_enabled', $shop->online_payments_enabled ?? true)" label="{{ __('Take online payments') }}" />
                <flux:description>{{ __('When off, customers see your packages and a call/WhatsApp link to get a voucher code instead of a pay button. The pay button also stays hidden until this shop has a payment gateway set up, or wallet mode is on.') }}</flux:description>
            </flux:field>

            <flux:field class="md:col-span-2">
                <flux:checkbox name="allow_test_access" value="1" :checked="(bool) old('allow_test_access', $shop->allow_test_access ?? false)" label="{{ __('Allow free test access (per package, for staff testing only)') }}" />
                <flux:description>{{ __('Shows a "Start test access" button inside every package\'s details on this shop\'s captive portal, granting that package\'s full duration and bandwidth with no payment. Intended for staff to verify a router/package is working -- not a customer-facing promotion. Off by default.') }}</flux:description>
            </flux:field>

            <flux:field class="md:col-span-2">
                <flux:checkbox name="auto_recover_mac_changes" value="1" :checked="(bool) old('auto_recover_mac_changes', $shop->auto_recover_mac_changes ?? false)" label="{{ __('Automatically recover access when a device\'s MAC address changes') }}" />
                <flux:description>{{ __('iOS/Android can present a different (privacy-randomized) MAC address on reconnect, leaving an already-paid customer stuck on the login screen for access they already own. When on, a device recognized by its recognition cookie as one that still has an active subscription under a different MAC is moved to its current MAC automatically, with no support contact needed -- skipped entirely if the new MAC already has its own active subscription. Off by default.') }}</flux:description>
            </flux:field>

            <flux:field class="md:col-span-2">
                <flux:checkbox name="pppoe_expiry_reminders_enabled" value="1" :checked="(bool) old('pppoe_expiry_reminders_enabled', $shop->pppoe_expiry_reminders_enabled ?? false)" label="{{ __('Send PPPoE expiry reminder emails') }}" />
                <flux:description>{{ __('Emails this shop\'s PPPoE subscribers 3 days before expiry, 1 day before, and once expired -- each with a link to pay and renew automatically, no admin action needed. Off by default.') }}</flux:description>
            </flux:field>

            <div class="md:col-span-2 grid gap-4 rounded-lg border border-zinc-200 dark:border-zinc-700 p-4 sm:grid-cols-2">
                <flux:field>
                    <flux:checkbox name="collect_customer_phone" value="1" :checked="(bool) old('collect_customer_phone', $shop->collect_customer_phone ?? false)" label="{{ __('Ask for phone number at checkout') }}" />
                    <flux:description>{{ __('Shown as a field on the payment form. Useful for following up with a customer struggling to pay online. Off by default.') }}</flux:description>
                </flux:field>
                <flux:field>
                    <flux:checkbox name="collect_customer_email" value="1" :checked="(bool) old('collect_customer_email', $shop->collect_customer_email ?? false)" label="{{ __('Ask for email at checkout') }}" />
                    <flux:description>{{ __('Same as phone above -- shown on the payment form only, never blocks checkout. Off by default.') }}</flux:description>
                </flux:field>
                <flux:field class="sm:col-span-2">
                    <flux:checkbox name="require_customer_phone" value="1" :checked="(bool) old('require_customer_phone', $shop->require_customer_phone ?? false)" label="{{ __('Require phone number before checkout') }}" />
                    <flux:description>{{ __('Blocks checkout until a phone number is entered -- use this if failed/abandoned payments are hard to follow up on without one. Only takes effect while "Ask for phone number at checkout" above is also on; saving with that off clears this automatically.') }}</flux:description>
                </flux:field>
            </div>

            <div class="md:col-span-2 rounded-lg border border-zinc-200 dark:border-zinc-700 p-4">
                <flux:field>
                    <flux:checkbox name="trial_enabled" value="1" :checked="(bool) old('trial_enabled', $shop->trial_enabled ?? false)" label="{{ __('Enable free trial (customer-facing promotion)') }}" />
                    <flux:description>{{ __('Shows a standalone "Free trial" option on the captive portal, separate from every package -- a limited, throttled taste of the service meant to draw in real customers. Capped per device per day.') }}</flux:description>
                </flux:field>

                <div class="mt-4 grid gap-4 sm:grid-cols-3">
                    <flux:field>
                        <flux:label>{{ __('Duration (minutes)') }}</flux:label>
                        <flux:input type="number" min="1" max="1440" name="trial_duration_minutes" value="{{ old('trial_duration_minutes', $shop->trial_duration_minutes ?? 15) }}" />
                        <flux:error name="trial_duration_minutes" />
                    </flux:field>
                    <flux:field>
                        <flux:label>{{ __('Uses per device / day') }}</flux:label>
                        <flux:input type="number" min="1" max="255" name="trial_max_uses_per_day" value="{{ old('trial_max_uses_per_day', $shop->trial_max_uses_per_day ?? 1) }}" />
                        <flux:error name="trial_max_uses_per_day" />
                    </flux:field>
                    <flux:field>
                        <flux:label>{{ __('Bandwidth (rate limit)') }}</flux:label>
                        <flux:input name="trial_speed_limit_profile" value="{{ old('trial_speed_limit_profile', $shop->trial_speed_limit_profile ?? '1M/1M') }}" placeholder="1M/1M" />
                        <flux:description>{{ __('MikroTik rate-limit format: upload/download, e.g. 1M/1M.') }}</flux:description>
                        <flux:error name="trial_speed_limit_profile" />
                    </flux:field>
                </div>
            </div>
        </div>

        <div class="mt-6 flex gap-3">
            <flux:button type="submit" variant="primary" icon="check">{{ __('Save Shop') }}</flux:button>
            <flux:button href="{{ route('admin.shops.index') }}" wire:navigate variant="outline">{{ __('Cancel') }}</flux:button>
        </div>
        </form>

        @if (! $shop->exists)
            <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4 text-sm leading-6 text-zinc-600 dark:text-zinc-400">
                {{ __('Save this shop first, then reopen it here to choose the payment gateway, enter its credentials, and set Live/Test environment where the gateway supports it.') }}
            </div>
        @elseif ($shop->tenant?->online_payments_enabled ?? true)
            <livewire:admin.payment-settings-card :shop="$shop" />
        @else
            <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4 text-sm leading-6 text-zinc-600 dark:text-zinc-400">
                {{ __('Online payments are turned off for your account. Contact your platform administrator if you believe this is a mistake.') }}
            </div>
        @endif
    </div>
</x-layouts.admin>
