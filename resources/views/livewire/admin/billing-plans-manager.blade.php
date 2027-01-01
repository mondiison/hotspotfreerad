<div>
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <div class="space-y-2">
            @if ($savedMessage)
                <div class="rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                    {{ $savedMessage }}
                </div>
            @endif

            @error('billing_plan')
                <div class="rounded-md border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                    {{ $message }}
                </div>
            @enderror
        </div>

        <flux:button type="button" variant="primary" icon="plus" wire:click="create" wire:loading.attr="disabled" wire:target="create,save">
            {{ __('Add Plan') }}
        </flux:button>
    </div>

    <div class="grid gap-4 md:grid-cols-3">
        @foreach ($plans as $plan)
            <section wire:key="billing-plan-{{ $plan->id }}" class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 shadow-sm">
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <h2 class="font-semibold">{{ $plan->name }}</h2>
                        <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ $plan->slug }}</p>
                    </div>
                    <flux:badge :color="$plan->is_active ? 'emerald' : 'zinc'" size="sm">{{ $plan->is_active ? 'Active' : 'Hidden' }}</flux:badge>
                </div>
                <p class="mt-4 text-2xl font-semibold">{{ $plan->currency }} {{ number_format($plan->monthly_price, 2) }}</p>
                @php $comparison = $planComparisons[$plan->id] ?? null; @endphp
                @if ($comparison)
                    <div class="mt-3 rounded-md border border-zinc-200 dark:border-zinc-700 text-xs">
                        <div class="flex items-center justify-between border-b border-zinc-200 dark:border-zinc-700 px-3 py-2 text-zinc-500 dark:text-zinc-400">
                            <span>{{ __('Regional prices vs USD') }}</span>
                            <span>{{ $comparison['usd'] ? ($comparison['has_usd_price'] ? 'USD '.number_format($comparison['usd'], 2) : '≈ USD '.number_format($comparison['usd'], 2).' (converted)') : 'No USD reference' }}</span>
                        </div>
                        @foreach ($comparison['rows'] as $row)
                            <div class="flex items-center justify-between gap-2 px-3 py-1.5">
                                <span class="font-medium">{{ $row['currency'] }}</span>
                                @if ($row['price'] !== null)
                                    <span class="text-right">
                                        {{ number_format($row['price'], 0) }}
                                        @if ($row['usd_value'] !== null)
                                            <span class="text-zinc-500 dark:text-zinc-400">≈ ${{ number_format($row['usd_value'], 2) }}</span>
                                        @endif
                                        @if ($row['difference_percent'] !== null)
                                            <span class="{{ abs($row['difference_percent']) > 25 ? 'text-amber-600 dark:text-amber-400' : 'text-zinc-500 dark:text-zinc-400' }}">{{ $row['difference_percent'] > 0 ? '+' : '' }}{{ $row['difference_percent'] }}%</span>
                                        @endif
                                    </span>
                                @else
                                    <span class="text-zinc-400">Not set{{ $row['suggested'] ? ' · suggested '.number_format($row['suggested'], 0) : '' }}</span>
                                @endif
                            </div>
                        @endforeach
                    </div>
                @endif
                <dl class="mt-4 grid grid-cols-3 gap-2 text-xs text-zinc-500 dark:text-zinc-400">
                    <div>
                        <dt>{{ __('Shops') }}</dt>
                        <dd class="mt-1 font-medium text-zinc-950 dark:text-zinc-100">{{ $plan->shop_limit ?? 'Unlimited' }}</dd>
                    </div>
                    <div>
                        <dt>{{ __('Routers') }}</dt>
                        <dd class="mt-1 font-medium text-zinc-950 dark:text-zinc-100">{{ $plan->router_limit ?? 'Unlimited' }}</dd>
                    </div>
                    <div>
                        <dt>{{ __('Plans') }}</dt>
                        <dd class="mt-1 font-medium text-zinc-950 dark:text-zinc-100">{{ $plan->package_limit ?? 'Unlimited' }}</dd>
                    </div>
                </dl>
                @if ($plan->supports_wallet)
                    <flux:badge color="blue" size="sm" class="mt-3">Wallet{{ $plan->wallet_commission_rate !== null ? ' · '.number_format((float) $plan->wallet_commission_rate, 2).'%' : '' }}</flux:badge>
                @endif
                @if ($plan->supports_client_reselling)
                    <flux:badge color="purple" size="sm" class="mt-3">Client reselling{{ $plan->default_client_commission_rate !== null ? ' · '.number_format((float) $plan->default_client_commission_rate, 2).'%' : '' }}</flux:badge>
                @endif
                @if ($plan->supports_premium_hotspot_templates)
                    <flux:badge color="indigo" size="sm" class="mt-3">{{ __('Premium hotspot templates') }}</flux:badge>
                @endif
                @if ($plan->supports_setup_flyer)
                    <flux:badge color="pink" size="sm" class="mt-3">{{ __('Setup flyer') }}</flux:badge>
                @endif
                @if ($plan->supports_remove_powered_by)
                    <flux:badge color="zinc" size="sm" class="mt-3">{{ __('No footer ad') }}</flux:badge>
                @endif
                @php
                    $restrictedFeatures = collect([
                        'LAN' => $plan->supports_lan,
                        'Staff/Mgmt Wi-Fi' => $plan->supports_staff_wifi,
                        'POS' => $plan->supports_pos,
                        'PPPoE' => $plan->supports_pppoe,
                    ])->filter(fn ($supported) => ! $supported)->keys();
                @endphp
                @if ($restrictedFeatures->isNotEmpty())
                    <flux:badge color="amber" size="sm" class="mt-3">No {{ $restrictedFeatures->implode(', ') }}</flux:badge>
                @endif
                @if ($plan->features)
                    <ul class="mt-4 space-y-1 text-sm text-zinc-600 dark:text-zinc-400">
                        @foreach ($plan->features as $feature)
                            <li>{{ $feature }}</li>
                        @endforeach
                    </ul>
                @endif
                <div class="mt-5 flex gap-2">
                    <flux:button type="button" size="sm" variant="outline" icon="pencil-square" wire:click="edit({{ $plan->id }})" wire:loading.attr="disabled" wire:target="edit({{ $plan->id }})">{{ __('Edit') }}</flux:button>
                    <flux:button type="button" size="sm" variant="danger" icon="trash" wire:click="confirmDelete({{ $plan->id }})" wire:loading.attr="disabled" wire:target="confirmDelete({{ $plan->id }})">{{ __('Delete') }}</flux:button>
                </div>
            </section>
        @endforeach
    </div>

    <flux:modal wire:model.self="showFormModal" class="md:w-3xl" :dismissible="true" variant="flyout">
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">{{ $editingPlanId ? 'Edit Billing Plan' : 'Add Billing Plan' }}</flux:heading>
                <flux:text class="mt-2">{{ __('Plans control platform subscription pricing and tenant usage limits.') }}</flux:text>
            </div>

            <form wire:submit.prevent="save" class="space-y-5">
                <div class="grid gap-5 md:grid-cols-2">
                    <flux:field>
                        <flux:label>{{ __('Plan name') }}</flux:label>
                        <flux:input wire:model.blur="name" icon="tag" placeholder="{{ __('Growth') }}" required />
                        <flux:error name="name" />
                    </flux:field>

                    <flux:field>
                        <flux:label>{{ __('Slug') }}</flux:label>
                        <flux:input wire:model.blur="slug" icon="link" placeholder="{{ __('growth') }}" />
                        <flux:description>{{ __('Leave blank to generate it from the plan name.') }}</flux:description>
                        <flux:error name="slug" />
                    </flux:field>

                    <flux:field>
                        <flux:label>{{ __('Monthly price') }}</flux:label>
                        <flux:input type="number" step="0.01" min="0" wire:model.blur="monthly_price" icon="banknotes" required />
                        <flux:error name="monthly_price" />
                    </flux:field>

                    <flux:field>
                        <flux:label>{{ __('Currency') }}</flux:label>
                        <flux:input maxlength="3" wire:model.blur="currency" class="uppercase" icon="currency-dollar" required />
                        <flux:error name="currency" />
                    </flux:field>

                    <section class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4 md:col-span-2">
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div>
                                <h2 class="text-sm font-semibold text-zinc-950 dark:text-zinc-100">{{ __('Regional prices') }}</h2>
                                <p class="mt-1 text-sm leading-6 text-zinc-600 dark:text-zinc-400">Visitors see the price for their country (Nigeria, Kenya, Ghana, South Africa) and everyone else sees USD. Tenants are charged in their own currency when this plan has a price for it, otherwise in USD, otherwise in {{ strtoupper($currency) }}. Leave a currency empty to not offer it.</p>
                            </div>
                            <p class="text-xs text-zinc-500 dark:text-zinc-400">
                                @if ($rates['fetched_at'])
                                    Rates {{ $rates['stale'] ? 'from' : 'updated' }} {{ $rates['fetched_at']->diffForHumans() }}{{ $rates['stale'] ? ' (could not refresh)' : '' }}
                                @else
                                    {{ __('Exchange rates unavailable right now') }}
                                @endif
                            </p>
                        </div>

                        <p class="mt-3 text-xs text-zinc-500 dark:text-zinc-400">
                            Comparing against {{ $formUsdReference ? (isset($regional_prices['USD']) && filled($regional_prices['USD']) || strtoupper($currency) === 'USD' ? 'your USD price of $'.number_format($formUsdReference, 2) : 'your '.strtoupper($currency).' price, about $'.number_format($formUsdReference, 2)) : 'nothing yet: set a price first' }}. Today's rates are a guide only; nothing is converted automatically.
                        </p>

                        <div class="mt-3 grid gap-3 md:grid-cols-2">
                            @foreach ($regionalCurrencies as $regionCurrency)
                                @php $row = collect($formComparison)->firstWhere('currency', $regionCurrency); @endphp
                                <flux:field wire:key="regional-price-{{ $regionCurrency }}">
                                    <flux:label>{{ $regionCurrency }} · {{ \App\Support\PricingRegions::name($regionCurrency) }}</flux:label>
                                    <div class="flex gap-2">
                                        <flux:input type="number" step="0.01" min="0" wire:model.live.debounce.500ms="regional_prices.{{ $regionCurrency }}" placeholder="{{ __('Not offered') }}" />
                                        @if ($row && $row['suggested'])
                                            <flux:button type="button" size="sm" variant="ghost" wire:click="useSuggested('{{ $regionCurrency }}')">Use {{ number_format($row['suggested'], 0) }}</flux:button>
                                        @endif
                                    </div>
                                    <flux:description>
                                        @if ($row && $row['rate'])
                                            $1 = {{ number_format($row['rate'], $row['rate'] < 10 ? 2 : 0) }} {{ $regionCurrency }}.
                                        @endif
                                        @if ($row && $row['usd_value'] !== null)
                                            This is about ${{ number_format($row['usd_value'], 2) }}{{ $row['difference_percent'] !== null ? ', '.abs($row['difference_percent']).'% '.($row['difference_percent'] >= 0 ? 'above' : 'below').' the USD price' : '' }}.
                                        @endif
                                    </flux:description>
                                    <flux:error name="regional_prices.{{ $regionCurrency }}" />
                                </flux:field>
                            @endforeach
                        </div>
                    </section>

                    <section class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4 md:col-span-2">
                        <h2 class="text-sm font-semibold text-zinc-950 dark:text-zinc-100">{{ __('Usage limits') }}</h2>
                        <p class="mt-1 text-sm leading-6 text-zinc-600 dark:text-zinc-400">{{ __('Leave a limit empty for unlimited. Example: Starter might allow 1 shop and 1 router, while Growth can allow 5 shops and 10 routers.') }}</p>

                        <div class="mt-4 grid gap-5 md:grid-cols-3">
                            <flux:field>
                                <flux:label>{{ __('Shop limit') }}</flux:label>
                                <flux:input type="number" min="1" wire:model.blur="shop_limit" placeholder="{{ __('Unlimited') }}" />
                                <flux:error name="shop_limit" />
                            </flux:field>

                            <flux:field>
                                <flux:label>{{ __('Router limit') }}</flux:label>
                                <flux:input type="number" min="1" wire:model.blur="router_limit" placeholder="{{ __('Unlimited') }}" />
                                <flux:error name="router_limit" />
                            </flux:field>

                            <flux:field>
                                <flux:label>{{ __('Package limit') }}</flux:label>
                                <flux:input type="number" min="1" wire:model.blur="package_limit" placeholder="{{ __('Unlimited') }}" />
                                <flux:error name="package_limit" />
                            </flux:field>
                        </div>
                    </section>

                    <flux:field class="md:col-span-2">
                        <flux:label>{{ __('Features') }}</flux:label>
                        <flux:textarea wire:model.blur="features" rows="6" placeholder="{{ __('One feature per line') }}" />
                        <flux:description>{{ __('These appear on billing screens and can later be reused on tenant checkout.') }}</flux:description>
                        <flux:error name="features" />
                    </flux:field>

                    <section class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4 md:col-span-2">
                        <h2 class="text-sm font-semibold text-zinc-950 dark:text-zinc-100">{{ __('Tenant wallet') }}</h2>
                        <p class="mt-1 text-sm leading-6 text-zinc-600 dark:text-zinc-400">{{ __('Lets a tenant on this plan route customer payments through the platform\'s own gateway instead of setting up their own, with their cut tracked in an in-app wallet.') }}</p>

                        <div class="mt-4 grid gap-5 md:grid-cols-2">
                            <div class="md:col-span-2">
                                <flux:checkbox wire:model.live="supports_wallet" label="{{ __('Include wallet feature on this plan') }}" />
                            </div>

                            <flux:field>
                                <flux:label>{{ __('Wallet commission rate (%)') }}</flux:label>
                                <flux:input type="number" step="0.01" min="0" max="100" wire:model.blur="wallet_commission_rate" placeholder="e.g. 5" :disabled="! $supports_wallet" />
                                <flux:description>{{ __('The platform\'s cut of every wallet-routed payment for tenants on this plan.') }}</flux:description>
                                <flux:error name="wallet_commission_rate" />
                            </flux:field>
                        </div>
                    </section>

                    <section class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4 md:col-span-2">
                        <h2 class="text-sm font-semibold text-zinc-950 dark:text-zinc-100">{{ __('Client reselling') }}</h2>
                        <p class="mt-1 text-sm leading-6 text-zinc-600 dark:text-zinc-400">{{ __('Lets a tenant on this plan onboard their own paying Clients (each owning one or more shops), give each a free trial, and bill them through the tenant\'s own gateway. The platform takes a cut of what each Client pays.') }}</p>

                        <div class="mt-4 grid gap-5 md:grid-cols-2">
                            <div class="md:col-span-2">
                                <flux:checkbox wire:model.live="supports_client_reselling" label="{{ __('Include client reselling feature on this plan') }}" />
                            </div>

                            <flux:field>
                                <flux:label>{{ __('Default commission rate (%)') }}</flux:label>
                                <flux:input type="number" step="0.01" min="0" max="100" wire:model.blur="default_client_commission_rate" placeholder="e.g. 10" :disabled="! $supports_client_reselling" />
                                <flux:description>{{ __('The platform\'s cut of every payment a Client makes to a tenant on this plan. Copied onto the tenant when they enable reselling; a super admin can override it per tenant afterward.') }}</flux:description>
                                <flux:error name="default_client_commission_rate" />
                            </flux:field>

                            <flux:field>
                                <flux:label>{{ __('Default trial length (days)') }}</flux:label>
                                <flux:input type="number" min="0" max="365" wire:model.blur="default_client_trial_days" :disabled="! $supports_client_reselling" />
                                <flux:description>{{ __('How long a new Client\'s free trial lasts before they must pay to keep going.') }}</flux:description>
                                <flux:error name="default_client_trial_days" />
                            </flux:field>
                        </div>
                    </section>

                    <section class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4 md:col-span-2">
                        <h2 class="text-sm font-semibold text-zinc-950 dark:text-zinc-100">{{ __('Router provisioning features') }}</h2>
                        <p class="mt-1 text-sm leading-6 text-zinc-600 dark:text-zinc-400">{{ __('Which router networks a tenant on this plan can turn on in the router wizard. Hotspot is always available -- it has no toggle anywhere in this app, since every tenant\'s routers need it.') }}</p>

                        <div class="mt-4 grid gap-3 md:grid-cols-2">
                            <flux:checkbox wire:model.live="supports_lan" label="{{ __('LAN (pure wired throughput port)') }}" />
                            <flux:checkbox wire:model.live="supports_staff_wifi" label="{{ __('Staff / Management Wi-Fi') }}" />
                            <flux:checkbox wire:model.live="supports_pos" label="{{ __('POS network') }}" />
                            <flux:checkbox wire:model.live="supports_pppoe" label="{{ __('PPPoE') }}" />
                        </div>
                    </section>

                    <section class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4 md:col-span-2">
                        <h2 class="text-sm font-semibold text-zinc-950 dark:text-zinc-100">{{ __('Hotspot login templates') }}</h2>
                        <p class="mt-1 text-sm leading-6 text-zinc-600 dark:text-zinc-400">{{ __('Unlocks every template beyond the free ones. Removing the "Powered by" footer link is a separate switch, off by default.') }}</p>

                        <div class="mt-4">
                            <flux:checkbox wire:model.live="supports_premium_hotspot_templates" label="{{ __('Premium hotspot templates') }}" />
                            <div class="mt-3"><flux:checkbox wire:model.live="supports_remove_powered_by" label="{{ __('Allow removing the “Powered by” footer link') }}" /></div>
                            <div class="mt-3"><flux:checkbox wire:model.live="supports_portal_customization" label="{{ __('Portal design editor (background, colours, layout)') }}" /></div>
                            <div class="mt-3"><flux:checkbox wire:model.live="supports_anti_tethering" label="{{ __('Hotspot sharing prevention (tethering)') }}" /></div>
                            <div class="mt-3"><flux:checkbox wire:model.live="supports_content_filter" label="{{ __('Content filter (block adult sites and chosen websites)') }}" /></div>
                        </div>
                    </section>

                    <section class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4 md:col-span-2">
                        <h2 class="text-sm font-semibold text-zinc-950 dark:text-zinc-100">{{ __('Zero-touch setup flyer') }}</h2>
                        <p class="mt-1 text-sm leading-6 text-zinc-600 dark:text-zinc-400">{{ __('A shareable, branded "setup complete" card (client/shop/router name, enabled features, a link to the platform\'s own marketing site) offered -- always optional, never forced -- right after a mobile zero-touch router setup finishes.') }}</p>

                        <div class="mt-4">
                            <flux:checkbox wire:model.live="supports_setup_flyer" label="{{ __('Zero-touch setup flyer') }}" />
                        </div>
                    </section>

                    <div class="md:col-span-2">
                        <flux:checkbox wire:model.live="is_active" label="{{ __('Active plan') }}" />
                    </div>
                </div>

                <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4">
                    <h2 class="text-sm font-semibold text-zinc-950 dark:text-zinc-100">{{ __('Plan guide') }}</h2>
                    <p class="mt-1 text-sm leading-6 text-zinc-600 dark:text-zinc-400">
                        {{ __('Active plans can be purchased by tenants. Hidden plans remain available for existing subscriptions but are not offered as new choices.') }}
                    </p>
                </div>

                <div class="flex justify-end gap-3">
                    <flux:button type="button" variant="ghost" wire:click="$set('showFormModal', false)">{{ __('Cancel') }}</flux:button>
                    <flux:button type="submit" variant="primary" icon="check" wire:loading.attr="disabled" wire:target="save">
                        <span wire:loading.remove wire:target="save">{{ __('Save Plan') }}</span>
                        <span wire:loading wire:target="save">{{ __('Saving...') }}</span>
                    </flux:button>
                </div>
            </form>
        </div>
    </flux:modal>

    <flux:modal wire:model.self="showDeleteModal" class="md:w-lg" :dismissible="false">
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">{{ __('Delete Billing Plan') }}</flux:heading>
                <flux:text class="mt-2">{{ __('Delete only unused plans. Hide plans that tenants have already subscribed to.') }}</flux:text>
            </div>

            @if ($deletingPlan)
                <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4">
                    <p class="font-medium">{{ $deletingPlan->name }}</p>
                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ $deletingPlan->currency }} {{ number_format($deletingPlan->monthly_price, 2) }} / month</p>
                </div>
            @endif

            <div class="flex justify-end gap-3">
                <flux:button type="button" variant="ghost" wire:click="$set('showDeleteModal', false)">{{ __('Cancel') }}</flux:button>
                <flux:button type="button" variant="danger" icon="trash" wire:click="delete" wire:loading.attr="disabled" wire:target="delete">
                    <span wire:loading.remove wire:target="delete">{{ __('Delete Plan') }}</span>
                    <span wire:loading wire:target="delete">{{ __('Deleting...') }}</span>
                </flux:button>
            </div>
        </div>
    </flux:modal>
</div>
