<x-layouts.admin
    title="{{ __('Billing') }}"
    heading="{{ __('Billing') }}"
    subheading="{{ __('Platform subscriptions are separate from hotspot customer payments.') }}"
>
    <section class="grid gap-4 lg:grid-cols-[minmax(0,1fr)_320px]">
        <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 shadow-sm">
            <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                <div class="min-w-0">
                    <div class="flex flex-wrap items-center gap-2">
                        <h2 class="text-base font-semibold">{{ $platformGateway['label'] }}</h2>
                        <flux:badge color="{{ $platformFlutterwaveConfigured ? 'green' : 'amber' }}" size="sm">
                            {{ $platformFlutterwaveConfigured ? 'Checkout ready' : 'Needs credentials' }}
                        </flux:badge>
                    </div>
                    <p class="mt-2 max-w-2xl text-sm leading-6 text-zinc-600 dark:text-zinc-400">{{ $platformGateway['summary'] }}</p>
                </div>
            </div>

            <div class="mt-5 grid gap-3 md:grid-cols-2">
                @foreach ($platformGateway['channels'] as $channel)
                    <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4">
                        <div class="flex items-start justify-between gap-3">
                            <div>
                                <p class="text-sm font-semibold text-zinc-950 dark:text-zinc-100">{{ $channel['label'] }}</p>
                                <p class="mt-1 text-xs font-medium text-zinc-500 dark:text-zinc-400">{{ $channel['requires'] }}</p>
                            </div>
                            <flux:badge color="{{ $channel['ready'] ? 'green' : 'amber' }}" size="sm">{{ $channel['ready'] ? 'Ready' : 'Missing' }}</flux:badge>
                        </div>
                        <p class="mt-2 text-xs leading-5 text-zinc-600 dark:text-zinc-400">{{ $channel['description'] }}</p>
                    </div>
                @endforeach
            </div>
        </div>

        <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 shadow-sm">
            <h2 class="text-base font-semibold">{{ __('Platform URLs') }}</h2>
            <p class="mt-1 text-sm leading-6 text-zinc-500 dark:text-zinc-400">{{ __('Use these only on the MMS Radius platform gateway account.') }}</p>

            @foreach ([['label' => __('Billing webhook'), 'url' => $platformWebhookUrl], ['label' => __('Billing callback'), 'url' => $platformCallbackUrl]] as $endpoint)
                <div class="mt-4">
                    <div class="flex items-center justify-between gap-2">
                        <p class="text-xs font-semibold uppercase text-zinc-500 dark:text-zinc-400">{{ $endpoint['label'] }}</p>
                        <button
                            type="button"
                            class="text-xs font-semibold text-zinc-950 dark:text-zinc-100 underline decoration-zinc-300 underline-offset-4"
                            x-data="{ copied: false }"
                            x-on:click="navigator.clipboard?.writeText('{{ $endpoint['url'] }}'); copied = true; setTimeout(() => copied = false, 1400)"
                            x-text="copied ? @js(__('Copied')) : @js(__('Copy'))"
                        >{{ __('Copy') }}</button>
                    </div>
                    <div class="mt-2 max-w-full overflow-x-auto rounded-md bg-zinc-950 px-3 py-2 font-mono text-xs text-white">
                        <span class="whitespace-nowrap">{{ $endpoint['url'] }}</span>
                    </div>
                </div>
            @endforeach
        </div>
    </section>

    <section class="mt-5 grid gap-4 md:grid-cols-5">
        @foreach ([
            ['label' => __('Billing payments'), 'value' => number_format($platformPaymentSummary['count']), 'hint' => __('Platform checkout attempts')],
            ['label' => __('Successful'), 'value' => number_format($platformPaymentSummary['successful']), 'hint' => __('Confirmed subscription payments')],
            ['label' => __('Pending'), 'value' => number_format($platformPaymentSummary['pending']), 'hint' => __('Awaiting webhook or callback')],
            ['label' => __('Failed'), 'value' => number_format($platformPaymentSummary['failed']), 'hint' => __('Failed or mismatched verification')],
            ['label' => __('Revenue'), 'value' => 'NGN '.number_format($platformPaymentSummary['revenue'], 2), 'hint' => __('Successful platform billing')],
        ] as $stat)
            <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 shadow-sm">
                <p class="text-sm font-medium text-zinc-500 dark:text-zinc-400">{{ $stat['label'] }}</p>
                <p class="mt-3 text-2xl font-semibold">{{ $stat['value'] }}</p>
                <p class="mt-2 text-xs leading-5 text-zinc-500 dark:text-zinc-400">{{ $stat['hint'] }}</p>
            </div>
        @endforeach
    </section>

    @if (auth()->user()->isSuperAdmin())
        <div class="mt-6">
            <livewire:admin.billing-plans-manager />
        </div>

        <div class="mt-6">
            <h2 class="mb-3 font-semibold">{{ __('Coupons') }}</h2>
            <livewire:admin.coupons-manager />
        </div>

        <section class="mt-6">
            <livewire:admin.platform-payment-settings-card />
        </section>

        <section class="mt-6">
            <livewire:admin.platform-settlement-account-card />
        </section>

        <section class="mt-6">
            <livewire:admin.offline-billing-payment-card />
        </section>

        <section class="mt-6 rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5">
            <h2 class="font-semibold">{{ __('Assign Tenant Subscription') }}</h2>
            <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Use this for manual billing status when a tenant is trialing, paid offline, or gateway checkout needs admin correction.') }}</p>

            <form method="POST" action="{{ route('admin.billing.subscriptions.store') }}" class="mt-5 grid gap-4 md:grid-cols-3">
                @csrf
                <flux:field>
                    <flux:label>{{ __('Tenant') }}</flux:label>
                    <flux:select name="tenant_id" required>
                        <option value="">{{ __('Select tenant') }}</option>
                        @foreach ($tenants as $tenantOption)
                            <option value="{{ $tenantOption->id }}" @selected(old('tenant_id') == $tenantOption->id)>{{ $tenantOption->company_name }}</option>
                        @endforeach
                    </flux:select>
                    <flux:error name="tenant_id" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Billing plan') }}</flux:label>
                    <flux:select name="billing_plan_id" required>
                        <option value="">{{ __('Select plan') }}</option>
                        @foreach ($plans as $plan)
                            <option value="{{ $plan->id }}" @selected(old('billing_plan_id') == $plan->id)>{{ $plan->name }} - {{ $plan->currency }} {{ number_format($plan->monthly_price, 2) }}</option>
                        @endforeach
                    </flux:select>
                    <flux:error name="billing_plan_id" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Status') }}</flux:label>
                    <flux:select name="status" required>
                        @foreach (['trialing', 'active', 'past_due', 'canceled'] as $status)
                            <option value="{{ $status }}" @selected(old('status', 'trialing') === $status)>{{ str_replace('_', ' ', ucfirst($status)) }}</option>
                        @endforeach
                    </flux:select>
                    <flux:error name="status" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Trial ends') }}</flux:label>
                    <flux:input type="datetime-local" name="trial_ends_at" value="{{ old('trial_ends_at') }}" />
                    <flux:error name="trial_ends_at" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Period starts') }}</flux:label>
                    <flux:input type="datetime-local" name="current_period_starts_at" value="{{ old('current_period_starts_at') }}" />
                    <flux:error name="current_period_starts_at" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Period ends') }}</flux:label>
                    <flux:input type="datetime-local" name="current_period_ends_at" value="{{ old('current_period_ends_at') }}" />
                    <flux:error name="current_period_ends_at" />
                </flux:field>

                <div class="md:col-span-3">
                    <flux:button type="submit" variant="primary" icon="check">{{ __('Record Subscription') }}</flux:button>
                </div>
            </form>
        </section>

        <section class="mt-6 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900">
            <div class="border-b border-zinc-200 dark:border-zinc-700 px-4 py-3">
                <h2 class="font-semibold">{{ __('Tenant Billing History') }}</h2>
            </div>
            <div class="overflow-x-auto overflow-y-hidden">
            <table class="min-w-[760px] w-full text-left text-sm">
                <thead class="bg-zinc-50 dark:bg-zinc-800 text-zinc-500 dark:text-zinc-400">
                    <tr>
                        <th class="px-4 py-3 font-medium">{{ __('Tenant') }}</th>
                        <th class="px-4 py-3 font-medium">{{ __('Plan') }}</th>
                        <th class="px-4 py-3 font-medium">{{ __('Status') }}</th>
                        <th class="px-4 py-3 font-medium">{{ __('Amount') }}</th>
                        <th class="px-4 py-3 font-medium">{{ __('Current period') }}</th>
                        <th class="px-4 py-3 font-medium text-right">{{ __('Action') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                    @forelse ($subscriptions as $subscription)
                        <tr>
                            <td class="px-4 py-3">{{ $subscription->tenant->company_name }}</td>
                            <td class="px-4 py-3">{{ $subscription->billingPlan->name }}</td>
                            <td class="px-4 py-3">{{ str_replace('_', ' ', ucfirst($subscription->status)) }}</td>
                            <td class="px-4 py-3">{{ $subscription->currency }} {{ number_format($subscription->amount, 2) }}</td>
                            <td class="px-4 py-3 text-zinc-500 dark:text-zinc-400">
                                {{ $subscription->current_period_starts_at?->displayTz()->format('M j, Y') ?? 'Not started' }}
                                -
                                {{ $subscription->current_period_ends_at?->displayTz()->format('M j, Y') ?? 'Open' }}
                            </td>
                            <td class="px-4 py-3 text-right">
                                @php($editBag = $errors->getBag('editSubscription'.$subscription->id))
                                @php($editModal = 'edit-subscription-'.$subscription->id)
                                <flux:modal.trigger :name="$editModal">
                                    <flux:button size="sm" variant="ghost" icon="pencil-square">{{ __('Edit') }}</flux:button>
                                </flux:modal.trigger>

                                <flux:modal :name="$editModal" class="w-full max-w-lg text-left">
                                    <form method="POST" action="{{ route('admin.billing.subscriptions.update', $subscription) }}" class="space-y-4"
                                        @if ($editBag->any()) x-init="$nextTick(() => $flux.modal('{{ $editModal }}').show())" @endif>
                                        @csrf
                                        @method('PUT')
                                        <div>
                                            <flux:heading size="lg">{{ __('Edit subscription') }}</flux:heading>
                                            <flux:text class="mt-1">{{ $subscription->tenant->company_name }} &middot; {{ $subscription->billingPlan->name }}</flux:text>
                                        </div>

                                        <flux:field>
                                            <flux:label>{{ __('Status') }}</flux:label>
                                            <flux:select name="status" required>
                                                @foreach (['trialing', 'active', 'past_due', 'canceled'] as $status)
                                                    <option value="{{ $status }}" @selected(($editBag->any() ? old('status') : $subscription->status) === $status)>{{ str_replace('_', ' ', ucfirst($status)) }}</option>
                                                @endforeach
                                            </flux:select>
                                            @if ($editBag->has('status'))<p class="text-sm text-red-600">{{ $editBag->first('status') }}</p>@endif
                                        </flux:field>

                                        @foreach (['trial_ends_at' => 'Trial ends', 'current_period_starts_at' => 'Period starts', 'current_period_ends_at' => 'Period ends'] as $field => $label)
                                            <flux:field>
                                                <flux:label>{{ $label }}</flux:label>
                                                <flux:input type="datetime-local" name="{{ $field }}"
                                                    value="{{ $editBag->any() ? old($field) : $subscription->{$field}?->displayTz()->format('Y-m-d\TH:i') }}" />
                                                @if ($editBag->has($field))<p class="text-sm text-red-600">{{ $editBag->first($field) }}</p>@endif
                                            </flux:field>
                                        @endforeach

                                        <div class="flex justify-end gap-2">
                                            <flux:modal.close>
                                                <flux:button type="button" variant="ghost">{{ __('Cancel') }}</flux:button>
                                            </flux:modal.close>
                                            <flux:button type="submit" variant="primary" icon="check">{{ __('Save changes') }}</flux:button>
                                        </div>
                                    </form>
                                </flux:modal>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="px-4 py-8 text-center text-zinc-500 dark:text-zinc-400">{{ __('No platform billing subscriptions yet.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
            </div>
        </section>

        <div class="mt-4">{{ $subscriptions->links() }}</div>

        <section class="mt-6 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900">
            <div class="border-b border-zinc-200 dark:border-zinc-700 px-4 py-3">
                <h2 class="font-semibold">{{ __('Platform Payment Ledger') }}</h2>
                <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Tenant subscription checkout attempts and confirmations.') }}</p>
            </div>
            <div class="overflow-x-auto overflow-y-hidden">
                <table class="min-w-[900px] w-full text-left text-sm">
                    <thead class="bg-zinc-50 dark:bg-zinc-800 text-zinc-500 dark:text-zinc-400">
                        <tr>
                            <th class="px-4 py-3 font-medium">{{ __('Reference') }}</th>
                            <th class="px-4 py-3 font-medium">{{ __('Tenant') }}</th>
                            <th class="px-4 py-3 font-medium">{{ __('Plan') }}</th>
                            <th class="px-4 py-3 font-medium">{{ __('Status') }}</th>
                            <th class="px-4 py-3 text-right font-medium">{{ __('Amount') }}</th>
                            <th class="px-4 py-3 text-right font-medium">{{ __('Paid') }}</th>
                            <th class="px-4 py-3 text-right font-medium">{{ __('Action') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                        @forelse ($platformPayments as $payment)
                            <tr>
                                <td class="px-4 py-3">
                                    <p class="font-mono text-xs font-semibold">{{ $payment->tx_ref }}</p>
                                    <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $payment->provider_reference ?: 'No provider ref' }}</p>
                                </td>
                                <td class="px-4 py-3">{{ $payment->tenant?->company_name ?? 'Deleted tenant' }}</td>
                                <td class="px-4 py-3">{{ $payment->billingPlan?->name ?? 'Deleted plan' }}</td>
                                <td class="px-4 py-3">
                                    <flux:badge color="{{ $payment->status === 'successful' ? 'green' : ($payment->status === 'pending' ? 'amber' : 'red') }}">
                                        {{ str_replace('_', ' ', $payment->status) }}
                                    </flux:badge>
                                </td>
                                <td class="px-4 py-3 text-right font-medium">{{ $payment->currency }} {{ number_format($payment->amount, 2) }}</td>
                                <td class="px-4 py-3 text-right text-zinc-500 dark:text-zinc-400">{{ $payment->paid_at?->displayTz()->format('M j, Y g:i A') ?? '-' }}</td>
                                <td class="px-4 py-3 text-right">
                                    @if ($payment->status !== 'successful')
                                        <form method="POST" action="{{ route('admin.billing.payments.verify', $payment) }}" x-data="{ verifying: false }" @submit="verifying = true">
                                            @csrf
                                            <flux:button type="submit" size="sm" variant="outline" icon="arrow-path" ::disabled="verifying">
                                                <span x-show="!verifying">{{ __('Verify') }}</span>
                                                <span x-show="verifying" x-cloak>{{ __('Checking...') }}</span>
                                            </flux:button>
                                        </form>
                                    @else
                                        <span class="text-xs text-zinc-400 dark:text-zinc-500">{{ __('Confirmed') }}</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="px-4 py-8 text-center text-zinc-500 dark:text-zinc-400">{{ __('No platform billing payments yet.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <div class="mt-4">{{ $platformPayments->links() }}</div>
    @else
        <section class="mt-6 rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-6">
            <p class="text-sm font-medium text-zinc-500 dark:text-zinc-400">{{ $tenant->company_name }}</p>
            <h2 class="mt-2 text-2xl font-semibold">
                {{ $currentSubscription?->billingPlan?->name ?? 'No platform plan assigned' }}
            </h2>
            <p class="mt-2 max-w-2xl text-sm leading-6 text-zinc-600 dark:text-zinc-400">
                {{ __('This is your SaaS subscription to the hotspot platform. It is separate from your hotspot customer payments, which settle into the gateway account configured on each shop.') }}
            </p>

            <dl class="mt-6 grid gap-4 md:grid-cols-3">
                <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 p-4">
                    <dt class="text-sm text-zinc-500 dark:text-zinc-400">{{ __('Status') }}</dt>
                    <dd class="mt-1 font-semibold">{{ $currentSubscription ? str_replace('_', ' ', ucfirst($currentSubscription->status)) : 'Not assigned' }}</dd>
                </div>
                <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 p-4">
                    <dt class="text-sm text-zinc-500 dark:text-zinc-400">{{ __('Monthly amount') }}</dt>
                    <dd class="mt-1 font-semibold">{{ $currentSubscription ? $currentSubscription->currency.' '.number_format($currentSubscription->amount, 2) : 'Pending' }}</dd>
                </div>
                <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 p-4">
                    <dt class="text-sm text-zinc-500 dark:text-zinc-400">{{ __('Renews') }}</dt>
                    <dd class="mt-1 font-semibold">{{ $currentSubscription?->current_period_ends_at?->displayTz()->format('M j, Y') ?? 'Not set' }}</dd>
                </div>
            </dl>
        </section>

        <div class="mt-6">
            @include('admin.partials.offline-billing-payment', ['offlinePayment' => app(\App\Services\OfflineBillingPaymentService::class)->detailsFor($tenant, $currentSubscription?->billingPlan?->name, $currentSubscription?->billingPlan ? (float) $currentSubscription->billingPlan->monthly_price : null)])
        </div>

        <?php $renewalOffer = app(\App\Services\RenewalCouponService::class)->offerFor($tenant); ?>
        <section class="mt-6 rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-6" x-data="{ couponCode: @js(old('coupon_code', request('coupon', $renewalOffer['code'] ?? ''))) }">
            <div class="flex flex-col justify-between gap-3 md:flex-row md:items-start">
                <div>
                    <h2 class="font-semibold">{{ __('Choose Platform Plan') }}</h2>
                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Pay the platform subscription from here. Hotspot customer collections remain on your shop\'s selected tenant gateway.') }}</p>
                </div>
                @unless ($platformFlutterwaveConfigured)
                    <flux:badge color="amber">{{ __('Platform gateway not ready') }}</flux:badge>
                @endunless
            </div>

            @if ($renewalOffer)
                <div class="mt-4 rounded-lg border border-teal-200 bg-teal-50 px-4 py-3 text-sm text-teal-900 dark:border-teal-900 dark:bg-teal-950/30 dark:text-teal-200">
                    {{ __('Renewal offer: use code') }} <strong class="font-mono">{{ $renewalOffer['code'] }}</strong> for {{ $renewalOffer['summary'] }}. It's filled in below.
                </div>
            @endif

            <div class="mt-4 max-w-xs">
                <flux:field>
                    <flux:label>{{ __('Have a coupon code?') }}</flux:label>
                    <flux:input x-model="couponCode" icon="ticket" placeholder="{{ __('e.g. WELCOME20') }}" />
                    @error('coupon_code')
                        <flux:error>{{ $message }}</flux:error>
                    @enderror
                </flux:field>
            </div>

            <div class="mt-5 grid gap-4 md:grid-cols-3">
                @foreach ($plans as $plan)
                    <section class="rounded-lg border border-zinc-200 dark:border-zinc-700 p-4">
                        <div class="flex items-start justify-between gap-3">
                            <div>
                                <h3 class="font-semibold">{{ $plan->name }}</h3>
                                <?php $planCharge = $plan->chargeFor($tenant ?? null, app(\App\Services\PlatformPaymentSettingsService::class)->activeGateway()); ?>
                                <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ $planCharge['currency'] }} {{ number_format($planCharge['amount'], 2) }} / month</p>
                            </div>
                            @if ($currentSubscription?->billing_plan_id === $plan->id && $currentSubscription?->status === 'active')
                                <flux:badge color="emerald" size="sm">{{ __('Current') }}</flux:badge>
                            @endif
                        </div>
                        @if ($plan->features)
                            <ul class="mt-3 space-y-1 text-sm text-zinc-600 dark:text-zinc-400">
                                @foreach ($plan->features as $feature)
                                    <li>{{ $feature }}</li>
                                @endforeach
                            </ul>
                        @endif
                        <form method="POST" action="{{ route('admin.billing.payments.checkout') }}" class="mt-4">
                            @csrf
                            <input type="hidden" name="billing_plan_id" value="{{ $plan->id }}">
                            <input type="hidden" name="coupon_code" x-bind:value="couponCode">
                            <flux:button type="submit" class="w-full" variant="primary" :disabled="! $platformFlutterwaveConfigured">
                                {{ $currentSubscription?->billing_plan_id === $plan->id ? 'Renew Plan' : 'Pay for Plan' }}
                            </flux:button>
                        </form>
                    </section>
                @endforeach
            </div>
        </section>

        <section class="mt-6 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900">
            <div class="border-b border-zinc-200 dark:border-zinc-700 px-4 py-3">
                <h2 class="font-semibold">{{ __('Billing History') }}</h2>
            </div>
            <div class="overflow-x-auto overflow-y-hidden">
            <table class="min-w-[640px] w-full text-left text-sm">
                <thead class="bg-zinc-50 dark:bg-zinc-800 text-zinc-500 dark:text-zinc-400">
                    <tr>
                        <th class="px-4 py-3 font-medium">{{ __('Plan') }}</th>
                        <th class="px-4 py-3 font-medium">{{ __('Status') }}</th>
                        <th class="px-4 py-3 font-medium">{{ __('Amount') }}</th>
                        <th class="px-4 py-3 font-medium">{{ __('Period') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                    @forelse ($subscriptions as $subscription)
                        <tr>
                            <td class="px-4 py-3">{{ $subscription->billingPlan->name }}</td>
                            <td class="px-4 py-3">{{ str_replace('_', ' ', ucfirst($subscription->status)) }}</td>
                            <td class="px-4 py-3">{{ $subscription->currency }} {{ number_format($subscription->amount, 2) }}</td>
                            <td class="px-4 py-3 text-zinc-500 dark:text-zinc-400">{{ $subscription->current_period_starts_at?->displayTz()->format('M j, Y') ?? 'Not started' }} - {{ $subscription->current_period_ends_at?->displayTz()->format('M j, Y') ?? 'Open' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="px-4 py-8 text-center text-zinc-500 dark:text-zinc-400">{{ __('No billing history yet.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
            </div>
        </section>

        <div class="mt-4">{{ $subscriptions->links() }}</div>

        <section class="mt-6 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900">
            <div class="border-b border-zinc-200 dark:border-zinc-700 px-4 py-3">
                <h2 class="font-semibold">{{ __('Platform Payment History') }}</h2>
                <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Your subscription checkout attempts on the platform account.') }}</p>
            </div>
            <div class="overflow-x-auto overflow-y-hidden">
                <table class="min-w-[720px] w-full text-left text-sm">
                    <thead class="bg-zinc-50 dark:bg-zinc-800 text-zinc-500 dark:text-zinc-400">
                        <tr>
                            <th class="px-4 py-3 font-medium">{{ __('Reference') }}</th>
                            <th class="px-4 py-3 font-medium">{{ __('Plan') }}</th>
                            <th class="px-4 py-3 font-medium">{{ __('Status') }}</th>
                            <th class="px-4 py-3 text-right font-medium">{{ __('Amount') }}</th>
                            <th class="px-4 py-3 text-right font-medium">{{ __('Paid') }}</th>
                            <th class="px-4 py-3 text-right font-medium">{{ __('Action') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                        @forelse ($platformPayments as $payment)
                            <tr>
                                <td class="px-4 py-3">
                                    <p class="font-mono text-xs font-semibold">{{ $payment->tx_ref }}</p>
                                    <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $payment->provider_reference ?: 'No provider ref' }}</p>
                                </td>
                                <td class="px-4 py-3">{{ $payment->billingPlan?->name ?? 'Deleted plan' }}</td>
                                <td class="px-4 py-3">
                                    <flux:badge color="{{ $payment->status === 'successful' ? 'green' : ($payment->status === 'pending' ? 'amber' : 'red') }}">
                                        {{ str_replace('_', ' ', $payment->status) }}
                                    </flux:badge>
                                </td>
                                <td class="px-4 py-3 text-right font-medium">{{ $payment->currency }} {{ number_format($payment->amount, 2) }}</td>
                                <td class="px-4 py-3 text-right text-zinc-500 dark:text-zinc-400">{{ $payment->paid_at?->displayTz()->format('M j, Y g:i A') ?? '-' }}</td>
                                <td class="px-4 py-3 text-right">
                                    @if ($payment->status !== 'successful')
                                        <form method="POST" action="{{ route('admin.billing.payments.verify', $payment) }}" x-data="{ verifying: false }" @submit="verifying = true">
                                            @csrf
                                            <flux:button type="submit" size="sm" variant="outline" icon="arrow-path" ::disabled="verifying">
                                                <span x-show="!verifying">{{ __('Verify') }}</span>
                                                <span x-show="verifying" x-cloak>{{ __('Checking...') }}</span>
                                            </flux:button>
                                        </form>
                                    @else
                                        <span class="text-xs text-zinc-400 dark:text-zinc-500">{{ __('Confirmed') }}</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="px-4 py-8 text-center text-zinc-500 dark:text-zinc-400">{{ __('No platform billing payments yet.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <div class="mt-4">{{ $platformPayments->links() }}</div>
    @endif
</x-layouts.admin>
