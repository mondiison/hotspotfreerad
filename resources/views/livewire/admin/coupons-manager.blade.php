<div>
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <div class="space-y-2">
            @if ($savedMessage)
                <div class="rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                    {{ $savedMessage }}
                </div>
            @endif

            @error('coupon')
                <div class="rounded-md border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                    {{ $message }}
                </div>
            @enderror
        </div>

        <flux:button type="button" variant="primary" icon="plus" wire:click="create" wire:loading.attr="disabled" wire:target="create,save">
            {{ __('Add Coupon') }}
        </flux:button>
    </div>

    {{-- Renewal coupon for every tenant (2026-12-28). A tenant's own coupon, set on the Tenants page, wins over this. --}}
    <div class="mb-4 rounded-lg border border-teal-200 bg-teal-50 p-4 dark:border-teal-900 dark:bg-teal-950/30">
        <p class="text-sm font-semibold text-zinc-950 dark:text-zinc-100">{{ __('Renewal coupon for all tenants') }}</p>
        <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-400">{{ __('Put in every tenant\'s renewal reminders (in-app, push and email), pre-filled on their Billing page, and shown with the bank transfer details. A coupon set for one tenant on the Tenants page replaces this for them. It is only offered while the tenant can still use it.') }}</p>
        <div class="mt-3 flex flex-wrap items-end gap-3">
            <flux:field class="w-72">
                <flux:label>{{ __('Coupon') }}</flux:label>
                <flux:select wire:model="renewal_coupon_id">
                    <flux:select.option value="">{{ __('None') }}</flux:select.option>
                    @foreach ($coupons->where('is_active', true) as $renewalOption)
                        <flux:select.option value="{{ $renewalOption->id }}">{{ $renewalOption->code }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:error name="renewal_coupon_id" />
            </flux:field>
            <flux:button type="button" variant="outline" wire:click="saveRenewalCoupon">{{ __('Save') }}</flux:button>
        </div>
    </div>

    @if ($coupons->isEmpty())
        <p class="text-sm text-zinc-500 dark:text-zinc-400">{{ __('No coupons yet -- create one to let a tenant apply a discount at platform billing checkout.') }}</p>
    @endif

    <div class="grid gap-4 md:grid-cols-3">
        @foreach ($coupons as $coupon)
            <section wire:key="coupon-{{ $coupon->id }}" class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 shadow-sm">
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <h2 class="font-mono font-semibold tracking-wide">{{ $coupon->code }}</h2>
                        <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                            @if ($coupon->discount_type === 'percentage')
                                {{ __(':value% off', ['value' => rtrim(rtrim(number_format((float) $coupon->discount_value, 2), '0'), '.')]) }}
                            @elseif ($coupon->discount_type === 'fixed')
                                {{ __(':amount off', ['amount' => $coupon->currency.' '.number_format((float) $coupon->discount_value, 2)]) }}
                            @else
                                {{ trans_choice(':count free month|:count free months', (int) $coupon->discount_value) }}
                            @endif
                        </p>
                    </div>
                    <flux:badge :color="$coupon->is_active ? 'emerald' : 'zinc'" size="sm">{{ $coupon->is_active ? 'Active' : 'Disabled' }}</flux:badge>
                </div>

                <dl class="mt-4 grid grid-cols-2 gap-2 text-xs text-zinc-500 dark:text-zinc-400">
                    <div>
                        <dt>{{ __('Redeemed') }}</dt>
                        <dd class="mt-1 font-medium text-zinc-950 dark:text-zinc-100">{{ $coupon->redemptions_count }} / {{ $coupon->max_uses ?? 'Unlimited' }}</dd>
                    </div>
                    <div>
                        <dt>{{ __('Expires') }}</dt>
                        <dd class="mt-1 font-medium text-zinc-950 dark:text-zinc-100">{{ $coupon->expires_at?->displayTz()->format('M j, Y') ?? 'Never' }}</dd>
                    </div>
                </dl>

                <p class="mt-3 text-xs text-zinc-500 dark:text-zinc-400">
                    @if ($coupon->billingPlans->isEmpty())
                        {{ __('Valid for all plans') }}
                    @else
                        {{ __('Valid for') }}: {{ $coupon->billingPlans->pluck('name')->implode(', ') }}
                    @endif
                </p>

                @if ($coupon->notes)
                    <p class="mt-3 text-sm text-zinc-600 dark:text-zinc-400">{{ $coupon->notes }}</p>
                @endif

                <div class="mt-5 flex gap-2">
                    <flux:button type="button" size="sm" variant="outline" icon="pencil-square" wire:click="edit({{ $coupon->id }})" wire:loading.attr="disabled" wire:target="edit({{ $coupon->id }})">{{ __('Edit') }}</flux:button>
                    <flux:button type="button" size="sm" variant="danger" icon="trash" wire:click="confirmDelete({{ $coupon->id }})" wire:loading.attr="disabled" wire:target="confirmDelete({{ $coupon->id }})">{{ __('Delete') }}</flux:button>
                </div>
            </section>
        @endforeach
    </div>

    <flux:modal wire:model.self="showFormModal" class="md:w-2xl" :dismissible="true" variant="flyout">
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">{{ $editingCouponId ? 'Edit Coupon' : 'Add Coupon' }}</flux:heading>
                <flux:text class="mt-2">{{ __('A tenant enters this code when paying for a platform plan on their own Billing page.') }}</flux:text>
            </div>

            <form wire:submit.prevent="save" class="space-y-5">
                <div class="grid gap-5 md:grid-cols-2">
                    <flux:field>
                        <flux:label>{{ __('Code') }}</flux:label>
                        <flux:input wire:model.blur="code" class="uppercase" icon="ticket" placeholder="{{ __('WELCOME20') }}" required />
                        <flux:description>{{ __('Not case-sensitive -- always stored and matched in upper case.') }}</flux:description>
                        <flux:error name="code" />
                    </flux:field>

                    <flux:field>
                        <flux:label>{{ __('Discount type') }}</flux:label>
                        <flux:select wire:model.live="discount_type">
                            <flux:select.option value="percentage">{{ __('Percentage off') }}</flux:select.option>
                            <flux:select.option value="fixed">{{ __('Fixed amount off') }}</flux:select.option>
                            <flux:select.option value="free_period">{{ __('Free period (extra months)') }}</flux:select.option>
                        </flux:select>
                        <flux:error name="discount_type" />
                    </flux:field>

                    <flux:field>
                        <flux:label>
                            @if ($discount_type === 'percentage')
                                {{ __('Percentage (%)') }}
                            @elseif ($discount_type === 'fixed')
                                {{ __('Amount off') }}
                            @else
                                {{ __('Free months') }}
                            @endif
                        </flux:label>
                        <flux:input type="number" step="{{ $discount_type === 'free_period' ? '1' : '0.01' }}" min="0" wire:model.blur="discount_value" required />
                        <flux:error name="discount_value" />
                    </flux:field>

                    @if ($discount_type === 'fixed')
                        <flux:field>
                            <flux:label>{{ __('Currency') }}</flux:label>
                            <flux:input maxlength="3" wire:model.blur="currency" class="uppercase" icon="currency-dollar" required />
                            <flux:error name="currency" />
                        </flux:field>
                    @endif

                    <flux:field>
                        <flux:label>{{ __('Max redemptions') }}</flux:label>
                        <flux:input type="number" min="1" wire:model.blur="max_uses" placeholder="{{ __('Unlimited') }}" />
                        <flux:description>{{ __('Leave blank for unlimited. A tenant can only ever redeem a given coupon once, regardless of this limit.') }}</flux:description>
                        <flux:error name="max_uses" />
                    </flux:field>

                    <flux:field>
                        <flux:label>{{ __('Expires at') }}</flux:label>
                        <flux:input type="datetime-local" wire:model.blur="expires_at" />
                        <flux:error name="expires_at" />
                    </flux:field>

                    <flux:field class="md:col-span-2">
                        <flux:label>{{ __('Restrict to specific plans') }}</flux:label>
                        <flux:checkbox.group wire:model="billing_plan_ids">
                            @foreach ($billingPlans as $plan)
                                <flux:checkbox value="{{ $plan->id }}" label="{{ $plan->name }} ({{ $plan->currency }} {{ number_format($plan->monthly_price, 2) }})" />
                            @endforeach
                        </flux:checkbox.group>
                        <flux:description>{{ __('Leave every box unchecked to allow this coupon on any plan.') }}</flux:description>
                        <flux:error name="billing_plan_ids" />
                    </flux:field>

                    <flux:field class="md:col-span-2">
                        <flux:label>{{ __('Notes (internal only)') }}</flux:label>
                        <flux:textarea wire:model.blur="notes" rows="2" placeholder="{{ __('e.g. Black Friday 2026 promo') }}" />
                        <flux:error name="notes" />
                    </flux:field>

                    <div class="md:col-span-2">
                        <flux:checkbox wire:model.live="is_active" label="{{ __('Active (redeemable right now)') }}" />
                    </div>
                </div>

                <div class="flex justify-end gap-3">
                    <flux:button type="button" variant="ghost" wire:click="$set('showFormModal', false)">{{ __('Cancel') }}</flux:button>
                    <flux:button type="submit" variant="primary" icon="check" wire:loading.attr="disabled" wire:target="save">
                        <span wire:loading.remove wire:target="save">{{ __('Save Coupon') }}</span>
                        <span wire:loading wire:target="save">{{ __('Saving...') }}</span>
                    </flux:button>
                </div>
            </form>
        </div>
    </flux:modal>

    <flux:modal wire:model.self="showDeleteModal" class="md:w-lg" :dismissible="false">
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">{{ __('Delete Coupon') }}</flux:heading>
                <flux:text class="mt-2">{{ __('Delete only a coupon that\'s never been redeemed. Disable an already-redeemed coupon instead, to keep its redemption history intact.') }}</flux:text>
            </div>

            @if ($deletingCoupon)
                <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4">
                    <p class="font-mono font-medium">{{ $deletingCoupon->code }}</p>
                </div>
            @endif

            <div class="flex justify-end gap-3">
                <flux:button type="button" variant="ghost" wire:click="$set('showDeleteModal', false)">{{ __('Cancel') }}</flux:button>
                <flux:button type="button" variant="danger" icon="trash" wire:click="delete" wire:loading.attr="disabled" wire:target="delete">
                    <span wire:loading.remove wire:target="delete">{{ __('Delete Coupon') }}</span>
                    <span wire:loading wire:target="delete">{{ __('Deleting...') }}</span>
                </flux:button>
            </div>
        </div>
    </flux:modal>
</div>
