<div>
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <div class="space-y-2">
            @if ($savedMessage)
                <div class="rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                    {{ $savedMessage }}
                </div>
            @endif

            @error('owner_email')
                <div class="rounded-md border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                    {{ $message }}
                </div>
            @enderror
        </div>

        <flux:button type="button" variant="primary" icon="plus" wire:click="create" wire:loading.attr="disabled" wire:target="create,save">
            {{ __('Add Tenant') }}
        </flux:button>
    </div>

    @php
        $tenantsActiveFilters = [];
        if (filled($search)) {
            $tenantsActiveFilters[] = ['label' => 'Search: "'.$search.'"', 'clear' => "\$set('search', '')"];
        }
        if (filled($status)) {
            $tenantsActiveFilters[] = ['label' => 'Status: '.ucfirst($status), 'clear' => "\$set('status', '')"];
        }
        if (filled($billing_model)) {
            $tenantsActiveFilters[] = ['label' => 'Billing: '.($billing_model === 'subscription' ? 'Subscription' : 'Commission on sales'), 'clear' => "\$set('billing_model', '')"];
        }
        if (filled($two_factor_status)) {
            $tenantsActiveFilters[] = ['label' => '2FA: '.ucfirst($two_factor_status), 'clear' => "\$set('two_factor_status', '')"];
        }
    @endphp

    <x-admin.filter-bar modal-name="filters-tenants" :active="$tenantsActiveFilters">
        <div class="sm:col-span-2">
            <flux:input wire:model.live.debounce.350ms="search" icon="magnifying-glass" placeholder="{{ __('Search company, slug, or owner email') }}" />
        </div>
        <flux:select wire:model.live="status">
            <flux:select.option value="">{{ __('All statuses') }}</flux:select.option>
            <flux:select.option value="active">{{ __('Active') }}</flux:select.option>
            <flux:select.option value="inactive">{{ __('Inactive') }}</flux:select.option>
        </flux:select>
        <flux:select wire:model.live="billing_model">
            <flux:select.option value="">{{ __('All billing models') }}</flux:select.option>
            <flux:select.option value="subscription">{{ __('Subscription') }}</flux:select.option>
            <flux:select.option value="commission">{{ __('Commission on sales') }}</flux:select.option>
        </flux:select>
        <flux:select wire:model.live="two_factor_status">
            <flux:select.option value="">{{ __('All 2FA states') }}</flux:select.option>
            <flux:select.option value="required">{{ __('2FA required') }}</flux:select.option>
            <flux:select.option value="ready">{{ __('2FA ready') }}</flux:select.option>
            <flux:select.option value="missing">{{ __('2FA missing') }}</flux:select.option>
        </flux:select>
        <flux:button type="button" variant="outline" icon="x-mark" class="w-full sm:col-span-2" wire:click="clearFilters" x-on:click="$flux.modal('filters-tenants').close()" wire:loading.attr="disabled" wire:target="clearFilters,search,status,billing_model,two_factor_status">
            {{ __('Reset') }}
        </flux:button>
    </x-admin.filter-bar>

    {{-- 2026-12-14: one shared, auto-fitting rule replaces this page's own
         hand-tuned breakpoints -- see payments-index.blade.php's comment. --}}
    <section class="mb-4 grid gap-4 grid-cols-[repeat(auto-fit,minmax(170px,1fr))]">
        <button type="button" wire:click="$set('two_factor_status', 'required')" class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-4 text-left shadow-sm transition hover:border-zinc-300 dark:hover:border-zinc-600 hover:bg-zinc-50 dark:hover:bg-zinc-800">
            <span class="text-xs font-semibold uppercase text-zinc-500 dark:text-zinc-400">{{ __('2FA policy') }}</span>
            <span class="mt-2 block text-2xl font-semibold text-zinc-950 dark:text-zinc-100">{{ number_format($securitySummary['required']) }}</span>
            <span class="mt-1 block text-sm text-zinc-500 dark:text-zinc-400">{{ __('Tenants requiring owner 2FA') }}</span>
        </button>

        <button type="button" wire:click="$set('two_factor_status', 'ready')" class="rounded-lg border border-emerald-200 bg-emerald-50 p-4 text-left shadow-sm transition hover:border-emerald-300">
            <span class="text-xs font-semibold uppercase text-emerald-700">{{ __('Ready') }}</span>
            <span class="mt-2 block text-2xl font-semibold text-emerald-950">{{ number_format($securitySummary['ready']) }}</span>
            <span class="mt-1 block text-sm text-emerald-700">{{ __('Owners with confirmed 2FA') }}</span>
        </button>

        <button type="button" wire:click="$set('two_factor_status', 'missing')" class="rounded-lg border border-amber-200 bg-amber-50 p-4 text-left shadow-sm transition hover:border-amber-300">
            <span class="text-xs font-semibold uppercase text-amber-700">{{ __('Needs setup') }}</span>
            <span class="mt-2 block text-2xl font-semibold text-amber-950">{{ number_format($securitySummary['missing']) }}</span>
            <span class="mt-1 block text-sm text-amber-700">{{ __('Required tenants still exposed') }}</span>
        </button>
    </section>

    <div class="overflow-x-auto overflow-y-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 shadow-sm">
        <table class="min-w-[940px] w-full text-left text-sm">
            <thead class="border-b border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 text-zinc-500 dark:text-zinc-400">
                <tr>
                    <x-admin.sortable-th column="company_name" :sort-by="$sortBy" :sort-direction="$sortDirection">{{ __('Company') }}</x-admin.sortable-th>
                    <th class="px-4 py-3 font-medium">{{ __('Public site') }}</th>
                    <x-admin.sortable-th column="owner_email" :sort-by="$sortBy" :sort-direction="$sortDirection">{{ __('Owner') }}</x-admin.sortable-th>
                    <th class="px-4 py-3 font-medium">{{ __('Owner access') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('Plan') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('Status') }}</th>
                    <th class="px-4 py-3 text-right font-medium">{{ __('Actions') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                @forelse ($tenants as $tenant)
                    @php($ownerUser = $ownerUsers->get($tenant->id))
                    <tr wire:key="tenant-{{ $tenant->id }}">
                        <td class="px-4 py-3">
                            <p class="font-medium">{{ $tenant->company_name }}</p>
                            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">/{{ $tenant->slug }}</p>
                        </td>
                        <td class="px-4 py-3">
                            @if ($tenant->public_site_enabled)
                                <flux:button href="{{ $tenant->publicUrl() }}" target="_blank" variant="ghost" size="sm" icon="arrow-top-right-on-square">{{ __('Open') }}</flux:button>
                            @else
                                <flux:badge color="zinc">{{ __('Disabled') }}</flux:badge>
                            @endif
                        </td>
                        <td class="px-4 py-3">{{ $tenant->owner_email }}</td>
                        <td class="px-4 py-3">
                            <div class="flex flex-col gap-2">
                                @if (! $ownerUser)
                                    <flux:badge color="amber">{{ __('Login missing') }}</flux:badge>
                                @elseif ($ownerUser->must_change_password)
                                    <flux:badge color="amber">{{ __('Temporary password') }}</flux:badge>
                                @elseif (! $ownerUser->is_active)
                                    <flux:badge color="red">{{ __('Login inactive') }}</flux:badge>
                                @else
                                    <flux:badge color="green">{{ __('Ready') }}</flux:badge>
                                @endif

                                @if ($tenant->require_two_factor)
                                    <flux:badge :color="$ownerUser?->hasTwoFactorEnabled() ? 'emerald' : 'amber'">
                                        {{ $ownerUser?->hasTwoFactorEnabled() ? '2FA ready' : '2FA required' }}
                                    </flux:badge>
                                @endif

                                <flux:button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    icon="envelope"
                                    data-reset-url="{{ route('admin.tenants.owner-reset-link', $tenant) }}"
                                    wire:click="sendResetLink({{ $tenant->id }})"
                                    wire:loading.attr="disabled"
                                    wire:target="sendResetLink({{ $tenant->id }})"
                                >
                                    {{ __('Send reset link') }}
                                </flux:button>
                            </div>
                        </td>
                        <td class="px-4 py-3">
                            {{-- 2026-12-11: this used to show the free-text,
                                 cosmetic subscription_plan field (only ever
                                 used for the tenant's own public-site badge),
                                 which is exactly what got mistaken for the
                                 tenant's real platform billing plan -- see
                                 TenantManagementService::setBillingPlan()'s
                                 own docblock. Shows the REAL plan now. --}}
                            @if ($tenant->currentBillingSubscription)
                                <p class="font-medium">{{ $tenant->currentBillingSubscription->billingPlan?->name ?? 'Unknown plan' }}</p>
                                <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ str($tenant->currentBillingSubscription->status)->replace('_', ' ')->title() }}</p>
                            @else
                                <p class="font-medium text-zinc-400 dark:text-zinc-500">{{ __('No plan') }}</p>
                            @endif
                            @if (($tenant->billing_model ?? 'subscription') === 'commission')
                                <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ __(':rate% commission', ['rate' => number_format((float) $tenant->commission_rate, 2)]) }}</p>
                            @else
                                <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ __('Subscription billing') }}</p>
                            @endif
                        </td>
                        <td class="px-4 py-3">
                            <flux:badge :color="$tenant->is_active ? 'green' : 'zinc'">{{ $tenant->is_active ? 'Active' : 'Inactive' }}</flux:badge>
                        </td>
                        <td class="px-4 py-3">
                            <div class="flex justify-end gap-2">
                                <flux:button type="button" variant="outline" size="sm" icon="pencil-square" wire:click="edit({{ $tenant->id }})" wire:loading.attr="disabled" wire:target="edit({{ $tenant->id }})">{{ __('Edit') }}</flux:button>
                                <flux:dropdown>
                                    <flux:button type="button" variant="outline" size="sm" icon="ellipsis-vertical" aria-label="{{ __('More actions') }}" />
                                    <flux:menu>
                                        <flux:menu.item wire:click="confirmDelete({{ $tenant->id }})" icon="trash" variant="danger">{{ __('Delete') }}</flux:menu.item>
                                    </flux:menu>
                                </flux:dropdown>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="px-4 py-10 text-center">
                            <p class="font-medium">{{ __('No tenants match this view.') }}</p>
                            <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Create a tenant to issue an admin login and public workspace slug.') }}</p>
                            <flux:button type="button" variant="primary" icon="plus" class="mt-4" wire:click="create">{{ __('Add Tenant') }}</flux:button>
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-4">{{ $tenants->links() }}</div>

    <flux:modal wire:model.self="showFormModal" class="md:w-4xl" :dismissible="true" variant="flyout">
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">{{ $editingTenantId ? 'Edit Tenant' : 'Add Tenant' }}</flux:heading>
                <flux:text class="mt-2">{{ __('Tenant records group shops, routers, packages, branding, owner access, and billing settings.') }}</flux:text>
            </div>

            <form wire:submit.prevent="save" class="space-y-6">
                <section>
                    <h2 class="text-sm font-semibold uppercase text-zinc-500 dark:text-zinc-400">{{ __('Account') }}</h2>
                    <div class="mt-4 grid gap-5 md:grid-cols-2">
                        <flux:field>
                            <flux:label>{{ __('Company name') }}</flux:label>
                            <flux:input wire:model.blur="company_name" icon="building-office" required />
                            <flux:error name="company_name" />
                        </flux:field>

                        <flux:field>
                            <flux:label>{{ __('Owner email') }}</flux:label>
                            <flux:input type="email" wire:model.blur="owner_email" icon="envelope" required />
                            <flux:description>{{ $editingTenantId ? 'Use the row reset action to send a password link after saving.' : 'This email becomes the tenant admin login. A temporary password will be emailed after creation.' }}</flux:description>
                            <flux:error name="owner_email" />
                        </flux:field>

                        <x-admin.tenant-locale-fields :country="$country" :currency-locked="$currencyLocked" :locked-currency="$currency" />

                        <flux:field>
                            <flux:label>{{ __('Public site plan label') }}</flux:label>
                            <flux:input wire:model.blur="subscription_plan" icon="credit-card" required />
                            <flux:description>{{ __('Cosmetic only -- shows on this tenant\'s own public site hero badge (e.g. "Basic hotspot network"). Not the tenant\'s real platform billing plan -- see "Platform billing plan" below for that.') }}</flux:description>
                            <flux:error name="subscription_plan" />
                        </flux:field>

                        @if ($editingTenantId)
                            {{--
                                2026-12-11, direct report: this field used to be
                                labeled "Subscription plan" and was mistaken for
                                the tenant's real platform billing plan -- it
                                never was one, it only ever fed the cosmetic
                                public-site badge above. This card is the real
                                thing: picking a plan here creates/renews a real
                                TenantBillingSubscription row, the same one
                                admin/billing's own manual-assignment form
                                creates (see TenantManagementService::
                                setBillingPlan()). Deliberately its own save
                                action, same "save vs. provision" shape as the
                                subaccount cards below -- trialing/past_due/
                                custom dates still need admin/billing's own,
                                more deliberate form.
                            --}}
                            <section class="md:col-span-2 rounded-lg border border-blue-200 dark:border-blue-800 bg-blue-50 dark:bg-blue-950/30 p-4">
                                <h2 class="text-sm font-semibold text-zinc-950 dark:text-zinc-100">{{ __('Platform billing plan') }}</h2>
                                <p class="mt-1 text-sm leading-6 text-zinc-600 dark:text-zinc-400">
                                    @if ($editingTenant?->currentBillingSubscription)
                                        {{ __('Currently on') }} <strong>{{ $editingTenant->currentBillingSubscription->billingPlan?->name ?? __('an unknown plan') }}</strong>, {{ __('status') }} <strong>{{ __(str($editingTenant->currentBillingSubscription->status)->replace('_', ' ')->title()->toString()) }}</strong>.
                                    @else
                                        {{ __('No platform billing subscription yet.') }}
                                    @endif
                                    {{ __('Picking a plan and saving assigns/renews it as an active, one-month subscription -- for a trial period or custom dates, use the full form on') }} <a href="{{ route('admin.billing.index') }}" class="underline" wire:navigate>{{ __('Platform Billing') }}</a> {{ __('instead.') }}
                                </p>

                                @if ($billingPlanError)
                                    <p class="mt-3 text-sm text-red-600 dark:text-red-400">{{ $billingPlanError }}</p>
                                @endif

                                <div class="mt-4 flex flex-wrap items-end gap-3">
                                    <flux:field class="w-56">
                                        <flux:label>{{ __('Plan') }}</flux:label>
                                        <flux:select wire:model="billing_plan_id">
                                            <flux:select.option value="">{{ __('Leave unchanged') }}</flux:select.option>
                                            @foreach ($billingPlans as $plan)
                                                <flux:select.option value="{{ $plan->id }}">{{ $plan->name }}</flux:select.option>
                                            @endforeach
                                        </flux:select>
                                    </flux:field>
                                    <flux:button type="button" variant="outline" wire:click="saveBillingPlan" wire:loading.attr="disabled" wire:target="saveBillingPlan">
                                        <span wire:loading.remove wire:target="saveBillingPlan">{{ __('Save plan') }}</span>
                                        <span wire:loading wire:target="saveBillingPlan">{{ __('Saving...') }}</span>
                                    </flux:button>
                                </div>

                                @if ($editingTenant?->currentBillingSubscription)
                                    <div class="mt-4 border-t border-blue-200 pt-4 dark:border-blue-800">
                                        <p class="text-sm text-zinc-600 dark:text-zinc-400">
                                            {{ $editingTenant->currentBillingSubscription->status === 'trialing' ? 'Free trial ends' : 'Subscription ends' }} on the date below. Moving it forward extends access; a lapsed subscription becomes active again.
                                        </p>
                                        @if ($subscriptionEndError)
                                            <p class="mt-2 text-sm text-red-600 dark:text-red-400">{{ $subscriptionEndError }}</p>
                                        @endif
                                        <div class="mt-3 flex flex-wrap items-end gap-3">
                                            <flux:field class="w-56">
                                                <flux:label>{{ __('Ends on') }}</flux:label>
                                                <flux:input type="date" wire:model="subscription_ends_at" />
                                            </flux:field>
                                            <flux:button type="button" variant="outline" wire:click="saveSubscriptionEndDate" wire:loading.attr="disabled" wire:target="saveSubscriptionEndDate">
                                                <span wire:loading.remove wire:target="saveSubscriptionEndDate">{{ __('Save end date') }}</span>
                                                <span wire:loading wire:target="saveSubscriptionEndDate">{{ __('Saving...') }}</span>
                                            </flux:button>
                                        </div>
                                    </div>
                                @endif

                                {{-- Renewal coupon for this tenant (2026-12-28). --}}
                                <div class="mt-4 border-t border-blue-200 pt-4 dark:border-blue-800">
                                    <h3 class="text-sm font-semibold text-zinc-950 dark:text-zinc-100">{{ __('Renewal coupon') }}</h3>
                                    <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-400">
                                        {{ __('Offered in this tenant\'s renewal reminders and on their Billing page. "Use the one for all tenants" falls back to the coupon set on the Billing page.') }}
                                        @if ($renewalOffer)
                                            {{ __('They\'re currently offered') }} <strong class="font-mono">{{ $renewalOffer['code'] }}</strong> ({{ $renewalOffer['summary'] }}).
                                        @else
                                            {{ __('They\'re not offered a coupon right now.') }}
                                        @endif
                                    </p>
                                    <div class="mt-3 flex flex-wrap items-end gap-3">
                                        <flux:field class="w-56">
                                            <flux:label>{{ __('Coupon') }}</flux:label>
                                            <flux:select wire:model="renewal_coupon_id">
                                                <flux:select.option value="">{{ __('Use the one for all tenants') }}</flux:select.option>
                                                @foreach ($renewalCoupons as $renewalCoupon)
                                                    <flux:select.option value="{{ $renewalCoupon->id }}">{{ $renewalCoupon->code }}</flux:select.option>
                                                @endforeach
                                            </flux:select>
                                            <flux:error name="renewal_coupon_id" />
                                        </flux:field>
                                        <flux:button type="button" variant="outline" wire:click="saveRenewalCoupon">{{ __('Save coupon') }}</flux:button>
                                        <flux:button type="button" variant="primary" icon="bell-alert" wire:click="sendRenewalReminder" wire:confirm="Send this tenant's admins a renewal reminder now?">{{ __('Send reminder now') }}</flux:button>
                                    </div>
                                    <flux:error name="reminder" />
                                </div>

                                {{-- Offline renewal payment (2026-12-28): cash or a direct bank transfer. --}}
                                <div class="mt-4 border-t border-blue-200 pt-4 dark:border-blue-800">
                                    <h3 class="text-sm font-semibold text-zinc-950 dark:text-zinc-100">{{ __('Record offline payment') }}</h3>
                                    <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-400">
                                        {{ __('For a renewal paid by cash or bank transfer. It counts as paid straight away and shows in platform revenue. A tenant still in a trial or paid period is extended from its current end date; a lapsed tenant starts from today.') }}
                                    </p>
                                    <div class="mt-3 grid gap-3 sm:grid-cols-2">
                                        <flux:field>
                                            <flux:label>{{ __('Plan') }}</flux:label>
                                            <flux:select wire:model="payment_plan_id">
                                                <flux:select.option value="">{{ __('Choose a plan') }}</flux:select.option>
                                                @foreach ($billingPlans as $plan)
                                                    <flux:select.option value="{{ $plan->id }}">{{ $plan->name }} ({{ $plan->currency }} {{ number_format((float) $plan->monthly_price) }}/mo)</flux:select.option>
                                                @endforeach
                                            </flux:select>
                                            <flux:error name="billing_plan_id" />
                                        </flux:field>
                                        <flux:field>
                                            <flux:label>{{ __('Months paid for') }}</flux:label>
                                            <flux:select wire:model="payment_months">
                                                @foreach ([1, 2, 3, 6, 12] as $months)
                                                    <flux:select.option value="{{ $months }}">{{ $months }} {{ $months === 1 ? 'month' : 'months' }}</flux:select.option>
                                                @endforeach
                                            </flux:select>
                                            <flux:error name="months" />
                                        </flux:field>
                                        <flux:field>
                                            <flux:label>{{ __('Amount received') }}</flux:label>
                                            <flux:input type="number" step="0.01" min="0" wire:model="payment_amount" placeholder="{{ __('Plan price × months') }}" />
                                            <flux:description>{{ __('Leave blank to use the plan price × months.') }}</flux:description>
                                            <flux:error name="amount" />
                                        </flux:field>
                                        <flux:field>
                                            <flux:label>{{ __('Paid by') }}</flux:label>
                                            <flux:select wire:model="payment_method">
                                                <flux:select.option value="bank_transfer">{{ __('Bank transfer') }}</flux:select.option>
                                                <flux:select.option value="cash">{{ __('Cash') }}</flux:select.option>
                                                <flux:select.option value="other">{{ __('Other') }}</flux:select.option>
                                            </flux:select>
                                            <flux:error name="method" />
                                        </flux:field>
                                        <flux:field>
                                            <flux:label>{{ __('Reference (optional)') }}</flux:label>
                                            <flux:input wire:model="payment_reference" placeholder="{{ __('e.g. bank transfer reference') }}" />
                                            <flux:error name="reference" />
                                        </flux:field>
                                        <flux:field>
                                            <flux:label>{{ __('Note (optional)') }}</flux:label>
                                            <flux:input wire:model="payment_note" />
                                            <flux:error name="note" />
                                        </flux:field>
                                        <flux:field>
                                            <flux:label>{{ __('Coupon code (optional)') }}</flux:label>
                                            <flux:input wire:model="payment_coupon_code" icon="ticket" placeholder="{{ $renewalOffer['code'] ?? 'e.g. WELCOME20' }}" />
                                            <flux:description>{{ __('Checked like online checkout. With no amount entered, the discount is applied for you.') }}</flux:description>
                                            <flux:error name="coupon_code" />
                                        </flux:field>
                                    </div>
                                    <div class="mt-3">
                                        <flux:button type="button" variant="primary" icon="banknotes" wire:click="recordOfflinePayment" wire:loading.attr="disabled" wire:target="recordOfflinePayment">
                                            <span wire:loading.remove wire:target="recordOfflinePayment">{{ __('Record payment') }}</span>
                                            <span wire:loading wire:target="recordOfflinePayment">{{ __('Saving...') }}</span>
                                        </flux:button>
                                    </div>
                                </div>
                            </section>
                        @endif

                        <flux:field>
                            <flux:label>{{ __('Tenant billing model') }}</flux:label>
                            <flux:select wire:model.live="form_billing_model">
                                <flux:select.option value="subscription">{{ __('Subscription') }}</flux:select.option>
                                <flux:select.option value="commission">{{ __('Commission on sales') }}</flux:select.option>
                            </flux:select>
                            <flux:description>{{ __('Subscription bills tenants separately. Commission keeps a platform percentage from hotspot sales.') }}</flux:description>
                            <flux:error name="billing_model" />
                        </flux:field>

                        <flux:field>
                            <flux:label>{{ __('Commission rate') }}</flux:label>
                            <flux:input type="number" wire:model.blur="commission_rate" min="0" max="100" step="0.01" icon="receipt-percent" :disabled="$form_billing_model !== 'commission'" />
                            <flux:description>{{ __('Example: 10 means the platform keeps 10% and tenant net is 90%.') }}</flux:description>
                            <flux:error name="commission_rate" />
                        </flux:field>

                        <flux:field>
                            <flux:label>{{ __('Trial ends at') }}</flux:label>
                            <flux:description>{{ __('Changing this also moves the end of a current free trial.') }}</flux:description>
                            <flux:input type="datetime-local" wire:model.blur="trial_ends_at" />
                            <flux:error name="trial_ends_at" />
                        </flux:field>

                        @if ($editingTenantId)
                            <section class="md:col-span-2 rounded-lg border border-purple-200 dark:border-purple-800 bg-purple-50 dark:bg-purple-950/30 p-4">
                                <h2 class="text-sm font-semibold text-zinc-950 dark:text-zinc-100">{{ __('Client reselling (per-tenant override)') }}</h2>
                                <p class="mt-1 text-sm leading-6 text-zinc-600 dark:text-zinc-400">
                                    {{ $editingTenant?->client_reselling_enabled ? 'Client reselling is enabled for this tenant.' : 'Client reselling is not enabled for this tenant yet -- the tenant admin opts in from their own Clients page, gated by their platform plan.' }}
                                    {{ __('These values are copied from the tenant\'s plan the moment they enable it, and can be overridden here afterward.') }}
                                </p>

                                <div class="mt-4 grid gap-5 md:grid-cols-2">
                                    <flux:field>
                                        <flux:label>{{ __('Client commission rate (%)') }}</flux:label>
                                        <flux:input type="number" wire:model.blur="client_commission_rate" min="0" max="100" step="0.01" icon="receipt-percent" />
                                        <flux:description>{{ __('The platform\'s cut of every payment a Client makes to this tenant.') }}</flux:description>
                                        <flux:error name="client_commission_rate" />
                                    </flux:field>

                                    <flux:field>
                                        <flux:label>{{ __('Default Client trial length (days)') }}</flux:label>
                                        <flux:input type="number" wire:model.blur="default_client_trial_days" min="0" max="365" />
                                        <flux:error name="default_client_trial_days" />
                                    </flux:field>

                                    <div class="md:col-span-2">
                                        <flux:checkbox wire:model.live="auto_void_unused_vouchers_every_cycle" label="{{ __('Void every Client\'s unused vouchers at the end of every billing cycle (regardless of payment)') }}" />
                                        <p class="mt-1 text-sm leading-6 text-zinc-600 dark:text-zinc-400">{{ __('Stricter, premium option. By default, unused vouchers are only voided once a Client\'s subscription actually lapses unpaid.') }}</p>
                                    </div>
                                </div>
                            </section>
                        @endif

                        <div class="md:col-span-2">
                            <flux:checkbox wire:model.live="is_active" label="{{ __('Active tenant account') }}" />
                        </div>

                        <div class="md:col-span-2 rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4">
                            <flux:checkbox wire:model.live="require_two_factor" label="{{ __('Require 2FA for tenant admins') }}" />
                            <p class="mt-2 text-sm leading-6 text-zinc-600 dark:text-zinc-400">
                                {{ __('Tenant admins must enable two-factor authentication from Profile before opening the admin dashboard. Super admins are not affected by this tenant policy.') }}
                            </p>

                            @if ($editingTenantId)
                                <div class="mt-4 rounded-lg border border-white bg-white dark:bg-zinc-900 p-3 shadow-sm">
                                    <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                                        <div>
                                            <p class="text-sm font-semibold text-zinc-950 dark:text-zinc-100">{{ __('Owner 2FA readiness') }}</p>
                                            @if (! $editingOwnerUser)
                                                <p class="mt-1 text-sm leading-6 text-zinc-600 dark:text-zinc-400">{{ __('No tenant admin login matches this owner email yet. Use the reset link action after saving to create or recover access.') }}</p>
                                            @elseif ($editingOwnerUser->hasTwoFactorEnabled())
                                                <p class="mt-1 text-sm leading-6 text-zinc-600 dark:text-zinc-400">{{ __('The owner login has confirmed two-factor authentication and can satisfy this tenant policy.') }}</p>
                                            @else
                                                <p class="mt-1 text-sm leading-6 text-zinc-600 dark:text-zinc-400">{{ __('The owner login exists, but two-factor authentication is not confirmed yet. If this policy is enabled, they will be sent to Profile before using the dashboard.') }}</p>
                                            @endif
                                        </div>

                                        @if (! $editingOwnerUser)
                                            <flux:badge color="amber">{{ __('Login missing') }}</flux:badge>
                                        @elseif ($editingOwnerUser->hasTwoFactorEnabled())
                                            <flux:badge color="green">{{ __('2FA ready') }}</flux:badge>
                                        @else
                                            <flux:badge color="amber">{{ __('Needs setup') }}</flux:badge>
                                        @endif
                                    </div>
                                </div>
                            @else
                                <p class="mt-3 text-sm leading-6 text-zinc-600 dark:text-zinc-400">
                                    {{ __('New tenant owners receive their login first. If this is enabled now, their first dashboard visit will guide them through Profile and Security.') }}
                                </p>
                            @endif
                        </div>

                        <div class="md:col-span-2 rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4">
                            <flux:checkbox wire:model.live="online_payments_enabled" label="{{ __('Online payments enabled') }}" />
                            <p class="mt-2 text-sm leading-6 text-zinc-600 dark:text-zinc-400">
                                {{ __('Off for a cash/voucher-only tenant: "Payment Setup" disappears from their own account (sidebar, Shop edit screen, and the quick-edit modal all hide it), and their hotspot portal drops the "pay online" option -- customers see the package list, call/SMS/WhatsApp icons to request a code, and the voucher-redeem box, but no free trial or test-access button either.') }}
                            </p>
                        </div>
                    </div>
                </section>

                <section class="border-t border-zinc-200 dark:border-zinc-700 pt-6">
                    <div class="flex flex-col justify-between gap-2 md:flex-row md:items-start">
                        <div>
                            <h2 class="text-sm font-semibold uppercase text-zinc-500 dark:text-zinc-400">{{ __('Public site') }}</h2>
                            <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Each tenant can have a branded public page like :url.', ['url' => url('/demo-hotspot')]) }}</p>
                        </div>
                    </div>

                    <div class="mt-4 grid gap-5 md:grid-cols-2">
                        <flux:field>
                            <flux:label>{{ __('Unique slug') }}</flux:label>
                            <flux:input wire:model.blur="slug" icon="link" placeholder="{{ __('demo-hotspot') }}" />
                            <flux:description>{{ __('Use lowercase words with hyphens. Leave blank to generate it from company name.') }}</flux:description>
                            <flux:error name="slug" />
                        </flux:field>

                        <div class="block">
                            <span class="text-sm font-medium">{{ __('Brand color') }}</span>
                            <flux:color-picker
                                wire:model.live="brand_color"
                                format="hex"
                                copyable
                                :swatches="['#0f766e', '#2563eb', '#7c3aed', '#dc2626', '#f59e0b', '#16a34a', '#0891b2', '#111827']"
                            />
                            <flux:description>{{ __('Example: #0f766e. This accents buttons and public-site highlights.') }}</flux:description>
                            <flux:error name="brand_color" />
                        </div>

                        <flux:field class="md:col-span-2">
                            <flux:label>{{ __('Tagline') }}</flux:label>
                            <flux:input wire:model.blur="public_site_tagline" icon="sparkles" placeholder="{{ __('Fast Wi-Fi for guests, students, and daily users.') }}" />
                            <flux:error name="public_site_tagline" />
                        </flux:field>

                        <flux:field class="md:col-span-2">
                            <flux:label>{{ __('About this hotspot business') }}</flux:label>
                            <flux:textarea wire:model.blur="public_site_about" rows="4" placeholder="{{ __('Tell customers what kind of locations you serve, support hours, or why your internet access is reliable.') }}" />
                            <flux:error name="public_site_about" />
                        </flux:field>

                        <div class="md:col-span-2">
                            <flux:checkbox wire:model.live="public_site_enabled" label="{{ __('Public site enabled') }}" />
                        </div>
                    </div>
                </section>

                <section class="border-t border-zinc-200 dark:border-zinc-700 pt-6">
                    <h2 class="text-sm font-semibold uppercase text-zinc-500 dark:text-zinc-400">{{ __('Customer contact') }}</h2>
                    <div class="mt-4 grid gap-5 md:grid-cols-2">
                        <flux:field>
                            <flux:label>{{ __('Contact phone') }}</flux:label>
                            <flux:input wire:model.blur="contact_phone" icon="phone" placeholder="{{ __('Phone number with country code') }}" />
                            <flux:error name="contact_phone" />
                        </flux:field>

                        <flux:field>
                            <flux:label>{{ __('Contact email') }}</flux:label>
                            <flux:input type="email" wire:model.blur="contact_email" icon="envelope" placeholder="support@example.com" />
                            <flux:error name="contact_email" />
                        </flux:field>

                        <flux:field class="md:col-span-2">
                            <flux:label>{{ __('Contact address') }}</flux:label>
                            <flux:textarea wire:model.blur="contact_address" rows="3" placeholder="{{ __('Shop address or coverage area customers should recognize.') }}" />
                            <flux:error name="contact_address" />
                        </flux:field>
                    </div>
                </section>

                @if ($editingTenantId)
                    {{--
                        2026-10-10: automated per-tenant gateway subaccount
                        settlement pilot -- super-admin-only, deliberately
                        separate from the main "Save Tenant" submit below
                        (both buttons here are type="button" so they never
                        trigger the big form's own save()). "Paystack" is
                        the only real option since it's the only gateway
                        with a subaccount integration today -- picking a
                        gateway here overrides Shop::paymentGateway() for
                        THIS tenant only, independent of the platform's
                        global active gateway, so it's safe to pilot on one
                        tenant without affecting any other wallet tenant.
                    --}}
                    <section class="rounded-lg border border-amber-200 dark:border-amber-700 bg-amber-50 dark:bg-amber-900/20 p-4">
                        <h2 class="text-sm font-semibold text-zinc-950 dark:text-zinc-100">{{ __('Automated subaccount settlement (pilot)') }}</h2>
                        <p class="mt-1 text-sm leading-6 text-zinc-600 dark:text-zinc-400">
                            {{ __('Overrides which gateway THIS tenant\'s wallet checkout uses, independent of the platform\'s own active gateway -- lets one tenant pilot automated settlement without affecting any other wallet tenant. Once a subaccount is created, that tenant\'s share of every future charge settles straight to their verified bank account automatically.') }}
                        </p>

                        @if ($subaccountError)
                            <p class="mt-3 text-sm text-red-600 dark:text-red-400">{{ $subaccountError }}</p>
                        @endif

                        <div class="mt-4 flex flex-wrap items-end gap-3">
                            <flux:field class="w-56">
                                <flux:label>{{ __('Settlement gateway') }}</flux:label>
                                <flux:select wire:model="subaccount_settlement_gateway">
                                    <flux:select.option value="">{{ __('None (use platform default)') }}</flux:select.option>
                                    <flux:select.option value="paystack">{{ __('Paystack') }}</flux:select.option>
                                </flux:select>
                            </flux:field>
                            <flux:button type="button" variant="outline" wire:click="saveSubaccountGateway" wire:loading.attr="disabled" wire:target="saveSubaccountGateway">
                                <span wire:loading.remove wire:target="saveSubaccountGateway">{{ __('Save gateway') }}</span>
                                <span wire:loading wire:target="saveSubaccountGateway">{{ __('Saving...') }}</span>
                            </flux:button>
                        </div>

                        @if ($editingTenant?->subaccount_settlement_gateway)
                            <div class="mt-4 rounded-lg border border-white bg-white dark:bg-zinc-900 p-3 shadow-sm">
                                @if ($editingTenant->hasSubaccountSettlement())
                                    <p class="text-sm font-semibold text-zinc-950 dark:text-zinc-100">{{ __('Subaccount active') }}</p>
                                    <p class="mt-1 text-sm leading-6 text-zinc-600 dark:text-zinc-400">
                                        {{ __('Code') }} <span class="font-mono">{{ $editingTenant->subaccount_code }}</span>, created {{ $editingTenant->subaccount_created_at?->diffForHumans() }}.
                                    </p>
                                @elseif (! $editingTenant->hasVerifiedSettlementAccount())
                                    <p class="text-sm font-semibold text-amber-700 dark:text-amber-400">{{ __('Verified settlement account required') }}</p>
                                    <p class="mt-1 text-sm leading-6 text-zinc-600 dark:text-zinc-400">
                                        {{ __('Verify this tenant\'s settlement bank account from their Wallet page before a subaccount can be created.') }}
                                    </p>
                                @else
                                    <p class="text-sm font-semibold text-zinc-950 dark:text-zinc-100">{{ __('No subaccount yet') }}</p>
                                    <p class="mt-1 text-sm leading-6 text-zinc-600 dark:text-zinc-400">{{ __('Settlement account is verified -- ready to create the subaccount.') }}</p>
                                    <flux:button type="button" variant="primary" size="sm" class="mt-3" wire:click="createSubaccount" wire:loading.attr="disabled" wire:target="createSubaccount">
                                        <span wire:loading.remove wire:target="createSubaccount">{{ __('Create subaccount') }}</span>
                                        <span wire:loading wire:target="createSubaccount">{{ __('Creating...') }}</span>
                                    </flux:button>
                                @endif
                            </div>
                        @endif
                    </section>
                @endif

                @if ($editingTenantId && ! $editingTenant?->wallet_enabled)
                    {{--
                        2026-10-10: the mirror image of the wallet-pilot
                        card above -- this tenant uses their OWN gateway
                        credentials (not the platform's), but the platform
                        can still automatically collect its commission_rate
                        cut by registering as a subaccount on the tenant's
                        OWN Paystack account. No gateway picker needed here
                        (unlike the wallet pilot) since each tenant already
                        owns their own gateway choice -- this just checks
                        whether Paystack credentials are on file.
                    --}}
                    <section class="rounded-lg border border-amber-200 dark:border-amber-700 bg-amber-50 dark:bg-amber-900/20 p-4">
                        <h2 class="text-sm font-semibold text-zinc-950 dark:text-zinc-100">{{ __('Automated commission collection (own gateway, pilot)') }}</h2>
                        <p class="mt-1 text-sm leading-6 text-zinc-600 dark:text-zinc-400">
                            {{ __('Lets the platform collect its commission cut automatically even though this tenant uses their own Paystack account -- the platform gets registered as a subaccount on THEIR account, so the platform\'s share settles straight to the platform\'s own bank, and the rest keeps landing in the tenant\'s account exactly as it does today.') }}
                        </p>

                        @if ($commissionSubaccountError)
                            <p class="mt-3 text-sm text-red-600 dark:text-red-400">{{ $commissionSubaccountError }}</p>
                        @endif

                        <?php $hasPaystackCredentials = filled($editingTenant?->paymentGatewaySettings()['paystack']['secret_key'] ?? null); ?>

                        <div class="mt-4 rounded-lg border border-white bg-white dark:bg-zinc-900 p-3 shadow-sm">
                            @if ($editingTenant?->hasCommissionSubaccount())
                                <p class="text-sm font-semibold text-zinc-950 dark:text-zinc-100">{{ __('Commission subaccount active') }}</p>
                                <p class="mt-1 text-sm leading-6 text-zinc-600 dark:text-zinc-400">
                                    {{ __('Code') }} <span class="font-mono">{{ $editingTenant->commission_subaccount_code }}</span>, created {{ $editingTenant->commission_subaccount_created_at?->diffForHumans() }}.
                                </p>
                            @elseif (! $hasPaystackCredentials)
                                <p class="text-sm font-semibold text-amber-700 dark:text-amber-400">{{ __('Only Paystack is supported right now') }}</p>
                                <p class="mt-1 text-sm leading-6 text-zinc-600 dark:text-zinc-400">{{ __('This tenant has no saved Paystack secret key -- save one under this tenant\'s Payment Setup first.') }}</p>
                            @elseif ($form_billing_model !== 'commission' || (float) $commission_rate <= 0)
                                <p class="text-sm font-semibold text-amber-700 dark:text-amber-400">{{ __('Commission billing required') }}</p>
                                <p class="mt-1 text-sm leading-6 text-zinc-600 dark:text-zinc-400">{{ __('Set billing model to Commission with a rate above zero above, save, then come back here.') }}</p>
                            @else
                                <p class="text-sm font-semibold text-zinc-950 dark:text-zinc-100">{{ __('Not enabled yet') }}</p>
                                <p class="mt-1 text-sm leading-6 text-zinc-600 dark:text-zinc-400">{{ __('Paystack credentials and a commission rate are on file -- ready to create.') }}</p>
                                <flux:button type="button" variant="primary" size="sm" class="mt-3" wire:click="createCommissionSubaccount" wire:loading.attr="disabled" wire:target="createCommissionSubaccount">
                                    <span wire:loading.remove wire:target="createCommissionSubaccount">{{ __('Enable automated commission collection') }}</span>
                                    <span wire:loading wire:target="createCommissionSubaccount">{{ __('Creating...') }}</span>
                                </flux:button>
                            @endif
                        </div>
                    </section>
                @endif

                @if ($editingTenantId && $editingTenant?->client_reselling_enabled)
                    {{--
                        2026-11-12: the mirror image of the client-reselling
                        override card above, and a sibling of the own-gateway
                        commission-subaccount card -- this collects the
                        platform's cut of what a CLIENT pays THIS tenant,
                        not what this tenant's own hotspot customers pay.
                    --}}
                    <section class="rounded-lg border border-purple-200 dark:border-purple-700 bg-purple-50 dark:bg-purple-900/20 p-4">
                        <h2 class="text-sm font-semibold text-zinc-950 dark:text-zinc-100">{{ __('Automated client-commission collection (own gateway, pilot)') }}</h2>
                        <p class="mt-1 text-sm leading-6 text-zinc-600 dark:text-zinc-400">
                            {{ __('Lets the platform automatically collect its cut of what this tenant\'s Clients pay them -- the platform gets registered as a subaccount on the tenant\'s OWN Paystack account, settling straight to the platform\'s own bank, with the rest landing in the tenant\'s account as usual.') }}
                        </p>

                        @if ($clientCommissionSubaccountError)
                            <p class="mt-3 text-sm text-red-600 dark:text-red-400">{{ $clientCommissionSubaccountError }}</p>
                        @endif

                        <?php $hasPaystackCredentialsForClients = filled($editingTenant?->paymentGatewaySettings()['paystack']['secret_key'] ?? null); ?>

                        <div class="mt-4 rounded-lg border border-white bg-white dark:bg-zinc-900 p-3 shadow-sm">
                            @if ($editingTenant?->hasClientCommissionSubaccount())
                                <p class="text-sm font-semibold text-zinc-950 dark:text-zinc-100">{{ __('Commission subaccount active') }}</p>
                                <p class="mt-1 text-sm leading-6 text-zinc-600 dark:text-zinc-400">
                                    {{ __('Code') }} <span class="font-mono">{{ $editingTenant->client_commission_subaccount_code }}</span>, created {{ $editingTenant->client_commission_subaccount_created_at?->diffForHumans() }}.
                                </p>
                            @elseif (! $hasPaystackCredentialsForClients)
                                <p class="text-sm font-semibold text-amber-700 dark:text-amber-400">{{ __('Only Paystack is supported right now') }}</p>
                                <p class="mt-1 text-sm leading-6 text-zinc-600 dark:text-zinc-400">{{ __('This tenant has no saved Paystack secret key -- save one under this tenant\'s Payment Setup first.') }}</p>
                            @elseif ((float) $client_commission_rate <= 0)
                                <p class="text-sm font-semibold text-amber-700 dark:text-amber-400">{{ __('Commission rate required') }}</p>
                                <p class="mt-1 text-sm leading-6 text-zinc-600 dark:text-zinc-400">{{ __('Set a client commission rate above zero above, save, then come back here.') }}</p>
                            @else
                                <p class="text-sm font-semibold text-zinc-950 dark:text-zinc-100">{{ __('Not enabled yet') }}</p>
                                <p class="mt-1 text-sm leading-6 text-zinc-600 dark:text-zinc-400">{{ __('Paystack credentials and a commission rate are on file -- ready to create.') }}</p>
                                <flux:button type="button" variant="primary" size="sm" class="mt-3" wire:click="createClientCommissionSubaccount" wire:loading.attr="disabled" wire:target="createClientCommissionSubaccount">
                                    <span wire:loading.remove wire:target="createClientCommissionSubaccount">{{ __('Enable automated commission collection') }}</span>
                                    <span wire:loading wire:target="createClientCommissionSubaccount">{{ __('Creating...') }}</span>
                                </flux:button>
                            @endif
                        </div>
                    </section>
                @endif

                <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4">
                    <h2 class="text-sm font-semibold text-zinc-950 dark:text-zinc-100">{{ __('Owner access guide') }}</h2>
                    <p class="mt-1 text-sm leading-6 text-zinc-600 dark:text-zinc-400">
                        {{ __('New tenants receive a temporary password and must change it on first login. Existing owners should use the reset link action so passwords are never exposed in admin screens.') }}
                    </p>
                </div>

                <div class="flex justify-end gap-3">
                    <flux:button type="button" variant="ghost" wire:click="$set('showFormModal', false)">{{ __('Cancel') }}</flux:button>
                    <flux:button type="submit" variant="primary" icon="check" wire:loading.attr="disabled" wire:target="save">
                        <span wire:loading.remove wire:target="save">{{ __('Save Tenant') }}</span>
                        <span wire:loading wire:target="save">{{ __('Saving...') }}</span>
                    </flux:button>
                </div>
            </form>
        </div>
    </flux:modal>

    <flux:modal wire:model.self="showDeleteModal" class="md:w-lg" :dismissible="false">
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">{{ __('Delete Tenant') }}</flux:heading>
                <flux:text class="mt-2">{{ __('This removes the tenant record and related tenant data through database relationships. Use carefully.') }}</flux:text>
            </div>

            @if ($deletingTenant)
                <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4">
                    <p class="font-medium">{{ $deletingTenant->company_name }}</p>
                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ $deletingTenant->owner_email }}</p>
                </div>
            @endif

            <div class="flex justify-end gap-3">
                <flux:button type="button" variant="ghost" wire:click="$set('showDeleteModal', false)">{{ __('Cancel') }}</flux:button>
                <flux:button type="button" variant="danger" icon="trash" wire:click="delete" wire:loading.attr="disabled" wire:target="delete">
                    <span wire:loading.remove wire:target="delete">{{ __('Delete Tenant') }}</span>
                    <span wire:loading wire:target="delete">{{ __('Deleting...') }}</span>
                </flux:button>
            </div>
        </div>
    </flux:modal>
</div>
