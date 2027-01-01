<x-layouts.admin
    :title="$plan->exists ? 'Edit Billing Plan' : 'Add Billing Plan'"
    :heading="$plan->exists ? 'Edit Billing Plan' : 'Add Billing Plan'"
    subheading="{{ __('Platform plans control how tenants subscribe to the SaaS platform.') }}"
>
    <form method="POST" action="{{ $plan->exists ? route('admin.billing.plans.update', $plan) : route('admin.billing.plans.store') }}" class="max-w-4xl rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-6">
        @csrf
        @if ($plan->exists)
            @method('PUT')
        @endif

        <div class="grid gap-5 md:grid-cols-2">
            <flux:field>
                <flux:label>{{ __('Plan name') }}</flux:label>
                <flux:input name="name" value="{{ old('name', $plan->name) }}" icon="tag" placeholder="{{ __('Growth') }}" required />
                <flux:error name="name" />
            </flux:field>

            <flux:field>
                <flux:label>{{ __('Slug') }}</flux:label>
                <flux:input name="slug" value="{{ old('slug', $plan->slug) }}" icon="link" placeholder="{{ __('growth') }}" />
                <flux:description>{{ __('Leave blank to generate it from the plan name.') }}</flux:description>
                <flux:error name="slug" />
            </flux:field>

            <flux:field>
                <flux:label>{{ __('Monthly price') }}</flux:label>
                <flux:input type="number" step="0.01" min="0" name="monthly_price" value="{{ old('monthly_price', $plan->monthly_price ?? 0) }}" icon="banknotes" required />
                <flux:error name="monthly_price" />
            </flux:field>

            <flux:field>
                <flux:label>{{ __('Currency') }}</flux:label>
                <flux:input name="currency" value="{{ old('currency', $plan->currency ?? 'NGN') }}" maxlength="3" class="uppercase" icon="currency-dollar" required />
                <flux:error name="currency" />
            </flux:field>

            <section class="md:col-span-2 rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4">
                <h2 class="text-sm font-semibold text-zinc-950 dark:text-zinc-100">{{ __('Usage limits') }}</h2>
                <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Leave a limit empty when the plan should be unlimited for that item.') }}</p>

                <div class="mt-4 grid gap-5 md:grid-cols-3">
                    <flux:field>
                        <flux:label>{{ __('Shop limit') }}</flux:label>
                        <flux:input type="number" min="1" name="shop_limit" value="{{ old('shop_limit', $plan->shop_limit) }}" placeholder="{{ __('Unlimited') }}" />
                        <flux:error name="shop_limit" />
                    </flux:field>

                    <flux:field>
                        <flux:label>{{ __('Router limit') }}</flux:label>
                        <flux:input type="number" min="1" name="router_limit" value="{{ old('router_limit', $plan->router_limit) }}" placeholder="{{ __('Unlimited') }}" />
                        <flux:error name="router_limit" />
                    </flux:field>

                    <flux:field>
                        <flux:label>{{ __('Package limit') }}</flux:label>
                        <flux:input type="number" min="1" name="package_limit" value="{{ old('package_limit', $plan->package_limit) }}" placeholder="{{ __('Unlimited') }}" />
                        <flux:error name="package_limit" />
                    </flux:field>
                </div>
            </section>

            <flux:field class="md:col-span-2">
                <flux:label>{{ __('Features') }}</flux:label>
                <flux:textarea name="features" rows="6" placeholder="{{ __('One feature per line') }}">{{ old('features', collect($plan->features ?? [])->implode("\n")) }}</flux:textarea>
                <flux:description>{{ __('These appear on billing screens and later can appear on tenant subscription checkout.') }}</flux:description>
                <flux:error name="features" />
            </flux:field>

            <section class="md:col-span-2 rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4">
                <h2 class="text-sm font-semibold text-zinc-950 dark:text-zinc-100">{{ __('Tenant wallet') }}</h2>
                <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Lets a tenant on this plan route customer payments through the platform\'s own gateway instead of setting up their own, with their cut tracked in an in-app wallet.') }}</p>

                <div class="mt-4 grid gap-5 md:grid-cols-2">
                    <div class="md:col-span-2">
                        <flux:checkbox name="supports_wallet" value="1" :checked="(bool) old('supports_wallet', $plan->supports_wallet ?? false)" label="{{ __('Include wallet feature on this plan') }}" />
                    </div>

                    <flux:field>
                        <flux:label>{{ __('Wallet commission rate (%)') }}</flux:label>
                        <flux:input type="number" step="0.01" min="0" max="100" name="wallet_commission_rate" value="{{ old('wallet_commission_rate', $plan->wallet_commission_rate) }}" placeholder="e.g. 5" />
                        <flux:description>{{ __('The platform\'s cut of every wallet-routed payment for tenants on this plan.') }}</flux:description>
                        <flux:error name="wallet_commission_rate" />
                    </flux:field>
                </div>
            </section>

            <div class="md:col-span-2">
                <flux:checkbox name="is_active" value="1" :checked="(bool) old('is_active', $plan->is_active ?? true)" label="{{ __('Active plan') }}" />
            </div>
        </div>

        <div class="mt-6 flex gap-3">
            <flux:button type="submit" variant="primary" icon="check">{{ __('Save Plan') }}</flux:button>
            <flux:button href="{{ route('admin.billing.index') }}" wire:navigate variant="outline">{{ __('Cancel') }}</flux:button>
        </div>
    </form>
</x-layouts.admin>
