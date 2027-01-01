<div>
    <div class="mb-4 flex flex-wrap justify-end gap-2">
        @if ($noReferenceCount > 0)
            <flux:button
                type="button"
                variant="outline"
                icon="trash"
                tooltip="{{ __('Mark every pending checkout with no provider reference (older than 10 minutes) as abandoned') }}"
                wire:click="cleanAllAbandonedPayments"
                wire:confirm="Mark {{ $noReferenceCount }} checkout(s) with no reference as abandoned? Flutterwave card payments are checked first and granted if they were actually paid."
                wire:loading.attr="disabled"
                wire:target="cleanAllAbandonedPayments"
            >
                <span wire:loading.remove wire:target="cleanAllAbandonedPayments">Clean {{ $noReferenceCount }} no-reference</span>
                <span wire:loading wire:target="cleanAllAbandonedPayments">{{ __('Cleaning...') }}</span>
            </flux:button>
        @endif
        <flux:button href="{{ route('admin.payments.export', $exportQuery) }}" variant="outline" icon="arrow-down-tray">{{ __('Export CSV') }}</flux:button>
    </div>

    {{--
        2026-12-14, direct request ("adjust the attached page and card/text
        to be responsive and consistent across all pages"): a live
        screenshot of this exact page showed its 7 stat cards cramped/
        cut off at a common laptop width -- the old md:grid-cols-3
        xl:grid-cols-7 jumped straight from 3 columns to 7 with nothing in
        between, so at any width just past the xl breakpoint every card
        got squeezed into far too little space. grid-cols-[repeat(auto-fit,
        minmax(...))] replaces every per-page, hand-tuned breakpoint set
        across this codebase's stat-card grids with one shared, genuinely
        responsive rule: each card gets at least its minmax floor, however
        many columns actually fit at the current width, with no breakpoint
        math to keep in sync between pages ever again.
    --}}
    <section class="grid gap-4 grid-cols-[repeat(auto-fit,minmax(170px,1fr))]">
        @foreach ([
            ['label' => __('Transactions'), 'value' => number_format($summary['count']), 'hint' => __('Matching current filters'), 'status' => ''],
            ['label' => __('Successful'), 'value' => number_format($summary['successful_count']), 'hint' => __('Confirmed customer payments'), 'status' => 'successful'],
            ['label' => __('Pending'), 'value' => number_format($summary['pending_count']), 'hint' => 'NGN '.number_format($summary['pending_value'], 2).' awaiting confirmation', 'status' => 'pending'],
            ['label' => __('Failed'), 'value' => number_format($summary['failed_count']), 'hint' => 'NGN '.number_format($summary['failed_value'], 2).' not confirmed', 'status' => 'failed'],
            ['label' => __('Gross Sales'), 'value' => 'NGN '.number_format($summary['successful_revenue'], 2), 'hint' => __('Successful customer payments'), 'status' => 'successful'],
            ['label' => __('Platform Commission'), 'value' => 'NGN '.number_format($summary['platform_fee'], 2), 'hint' => __('Commission from successful sales'), 'status' => 'successful'],
            ['label' => __('Tenant Net'), 'value' => 'NGN '.number_format($summary['tenant_net'], 2), 'hint' => __('Gross sales after commission'), 'status' => 'successful'],
        ] as $stat)
            <button
                type="button"
                wire:click="$set('status', '{{ $stat['status'] }}')"
                wire:loading.attr="disabled"
                class="rounded-lg border p-5 text-left shadow-sm transition hover:border-zinc-400 dark:hover:border-zinc-500 {{ $status === $stat['status'] ? 'border-zinc-950 bg-zinc-950 text-white dark:border-zinc-700 dark:bg-zinc-800' : 'border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 text-zinc-950 dark:text-zinc-100' }}"
            >
                <p class="text-sm font-medium {{ $status === $stat['status'] ? 'text-zinc-300 dark:text-zinc-600' : 'text-zinc-500 dark:text-zinc-400' }}">{{ $stat['label'] }}</p>
                <p class="mt-3 text-2xl font-semibold">{{ $stat['value'] }}</p>
                <p class="mt-2 text-xs leading-5 {{ $status === $stat['status'] ? 'text-zinc-300 dark:text-zinc-600' : 'text-zinc-500 dark:text-zinc-400' }}">{{ $stat['hint'] }}</p>
            </button>
        @endforeach
    </section>

    <section class="mt-6 flex flex-wrap gap-2">
        @foreach ($presets as $key => $label)
            <flux:button
                type="button"
                wire:click="setPreset('{{ $key }}')"
                wire:loading.attr="disabled"
                wire:target="setPreset('{{ $key }}')"
                variant="{{ $filters['preset'] === $key ? 'primary' : 'outline' }}"
                size="sm"
            >
                {{ $label }}
            </flux:button>
        @endforeach

        <flux:button
            type="button"
            wire:click="useCustomRange"
            variant="{{ $filters['preset'] ? 'outline' : 'primary' }}"
            size="sm"
        >
            {{ __('Custom') }}
        </flux:button>
    </section>

    @php
        $paymentsActiveFilters = [];
        if (filled($search)) {
            $paymentsActiveFilters[] = ['label' => 'Search: "'.$search.'"', 'clear' => "\$set('search', '')"];
        }
        if (filled($status)) {
            $paymentsActiveFilters[] = ['label' => 'Status: '.($status === 'attention' ? 'Needs attention' : str_replace('_', ' ', ucfirst($status))), 'clear' => "\$set('status', '')"];
        }
        if (filled($provider)) {
            $paymentsActiveFilters[] = ['label' => 'Method: '.($paymentMethods[$provider] ?? $provider), 'clear' => "\$set('provider', '')"];
        }
        if (filled($channel)) {
            $paymentsActiveFilters[] = ['label' => 'Channel: '.ucfirst($channel), 'clear' => "\$set('channel', '')"];
        }
        if (filled($shop_id)) {
            $paymentsActiveFilters[] = ['label' => 'Shop: '.($shops->firstWhere('id', (int) $shop_id)->name ?? $shop_id), 'clear' => "\$set('shop_id', '')"];
        }
    @endphp

    <x-admin.filter-bar modal-name="filters-payments" :active="$paymentsActiveFilters" class="mt-4">
        <flux:field>
            <flux:label>{{ __('From') }}</flux:label>
            <flux:input type="date" wire:model.live="from" />
        </flux:field>
        <flux:field>
            <flux:label>{{ __('To') }}</flux:label>
            <flux:input type="date" wire:model.live="to" />
        </flux:field>
        <div class="sm:col-span-2">
            <flux:input wire:model.live.debounce.350ms="search" icon="magnifying-glass" placeholder="{{ __('Search ref, customer, shop, package') }}" />
        </div>
        <flux:select wire:model.live="status">
            <flux:select.option value="">{{ __('All statuses') }}</flux:select.option>
            <flux:select.option value="attention">{{ __('Needs attention') }}</flux:select.option>
            @foreach (['pending', 'successful', 'failed', 'verification_failed', 'abandoned'] as $statusOption)
                <flux:select.option value="{{ $statusOption }}">{{ str_replace('_', ' ', ucfirst($statusOption)) }}</flux:select.option>
            @endforeach
        </flux:select>
        <flux:select wire:model.live="provider">
            <flux:select.option value="">{{ __('All collection methods') }}</flux:select.option>
            @foreach ($paymentMethods as $methodKey => $methodLabel)
                <flux:select.option value="{{ $methodKey }}">{{ $methodLabel }}</flux:select.option>
            @endforeach
        </flux:select>
        <flux:select wire:model.live="channel">
            <flux:select.option value="">{{ __('Online + offline') }}</flux:select.option>
            <flux:select.option value="online">{{ __('Online only (gateway checkout)') }}</flux:select.option>
            <flux:select.option value="offline">{{ __('Offline only (voucher, POS, bank transfer)') }}</flux:select.option>
        </flux:select>
        @if ($shops->count() > 1)
            <flux:select wire:model.live="shop_id">
                <flux:select.option value="">{{ __('All shops') }}</flux:select.option>
                @foreach ($shops as $shopOption)
                    <flux:select.option value="{{ $shopOption->id }}">{{ $shopOption->name }}</flux:select.option>
                @endforeach
            </flux:select>
        @endif
        <flux:button type="button" variant="outline" icon="x-mark" class="w-full sm:col-span-2" wire:click="clearFilters" x-on:click="$flux.modal('filters-payments').close()" wire:loading.attr="disabled" wire:target="clearFilters,from,to,search,status,provider,channel,shop_id">
            {{ __('Reset') }}
        </flux:button>
    </x-admin.filter-bar>

    <div wire:loading.flex wire:target="from,to,search,status,provider,shop_id,setPreset,useCustomRange,clearFilters" class="mt-4 hidden rounded-md border border-sky-200 bg-sky-50 px-4 py-3 text-sm text-sky-800">
        {{ __('Updating report...') }}
    </div>

    <div class="mt-6 overflow-x-auto overflow-y-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900">
        <table class="min-w-[1100px] w-full text-left text-sm">
            <thead class="border-b border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 text-zinc-500 dark:text-zinc-400">
                <tr>
                    <x-admin.sortable-th column="created_at" :sort-by="$sortBy" :sort-direction="$sortDirection">{{ __('Transaction') }}</x-admin.sortable-th>
                    <th class="px-4 py-3 font-medium">{{ __('Customer') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('Plan') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('Shop') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('Method') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('Status') }}</th>
                    <x-admin.sortable-th column="gross_amount" :sort-by="$sortBy" :sort-direction="$sortDirection" align="right">{{ __('Gross') }}</x-admin.sortable-th>
                    <x-admin.sortable-th column="platform_fee_amount" :sort-by="$sortBy" :sort-direction="$sortDirection" align="right">{{ __('Commission') }}</x-admin.sortable-th>
                    <x-admin.sortable-th column="tenant_net_amount" :sort-by="$sortBy" :sort-direction="$sortDirection" align="right">{{ __('Tenant Net') }}</x-admin.sortable-th>
                    <th class="px-4 py-3 text-right font-medium">{{ __('Action') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                @forelse ($payments as $payment)
                    <tr wire:key="payment-{{ $payment->id }}">
                        <td class="px-4 py-3">
                            <p class="font-mono text-xs font-medium">{{ $payment->tx_ref }}</p>
                            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $payment->provider_reference ?: 'No provider ref' }}</p>
                            @if (! $payment->provider_reference && data_get($payment->payload, 'checkout_failure.message'))
                                <p class="mt-1 max-w-xs text-xs text-red-600 dark:text-red-400">{{ __('Checkout failed: :reason', ['reason' => data_get($payment->payload, 'checkout_failure.message')]) }}</p>
                            @endif
                            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $payment->created_at->diffForHumans() }} ({{ $payment->created_at->displayTz()->format('M j, Y g:i A') }})</p>
                        </td>
                        <td class="px-4 py-3">
                            <p class="font-mono text-xs">{{ $payment->customer?->mac_address ?? data_get($payment->payload, 'mac', 'No MAC') }}</p>
                            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $payment->customer?->email ?: 'No email' }}</p>
                            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $payment->customer?->phone ?: 'No phone' }}</p>
                        </td>
                        <td class="px-4 py-3">
                            <p class="font-medium">{{ $payment->package?->name ?? 'Deleted package' }}</p>
                            {{--
                                2026-11-21: was a bare $payment->subscription check --
                                mislabeled a payment linked to a voucher (buy-as-voucher
                                checkout, or a MAC-recovery voucher) or a PPPoE renewal as
                                "Not provisioned" even though it was, just via a different
                                mechanism than a Subscription row.
                            --}}
                            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ ($payment->subscription || $payment->voucher || $payment->pppoeSubscriber) ? 'Provisioned' : 'Not provisioned' }}</p>
                        </td>
                        <td class="px-4 py-3">
                            <p>{{ $payment->shop?->name ?? 'Deleted shop' }}</p>
                            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $payment->shop?->tenant?->company_name }}</p>
                        </td>
                        <td class="px-4 py-3">
                            <p class="font-medium">{{ $paymentMethods[$payment->provider] ?? str($payment->provider)->replace('_', ' ')->headline() }}</p>
                            {{--
                                2026-10-16, direct report ("used voucher are not marked
                                as sells transaction... system [should] show offline and
                                online payment"): this used to read
                                $payment->provider === 'flutterwave' ? 'Online checkout'
                                : 'Offline sale' -- mislabeling every other genuinely
                                online gateway (Paystack/Monnify/Squad/Stripe) as
                                offline. PaymentGatewayCatalog::isOnlineProvider() is the
                                single source of truth for this now, also driving the
                                Channel filter above.
                            --}}
                            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ \App\Support\PaymentGatewayCatalog::isOnlineProvider($payment->provider) ? 'Online checkout' : 'Offline sale' }}</p>
                        </td>
                        <td class="px-4 py-3">
                            <flux:badge :color="match ($payment->status) { 'successful' => 'green', 'pending' => 'amber', 'abandoned' => 'zinc', default => 'red' }">
                                {{ str_replace('_', ' ', $payment->status) }}
                            </flux:badge>
                            @if ($payment->paid_at)
                                <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">Paid {{ $payment->paid_at->diffForHumans() }} ({{ $payment->paid_at->displayTz()->format('M j, Y g:i A') }})</p>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-right font-medium">{{ $payment->currency }} {{ number_format($payment->gross_amount ?: $payment->amount, 2) }}</td>
                        <td class="px-4 py-3 text-right">
                            <p>{{ $payment->currency }} {{ number_format($payment->platform_fee_amount, 2) }}</p>
                            @if (($payment->billing_model ?? 'subscription') === 'commission')
                                <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ number_format((float) $payment->commission_rate, 2) }}%</p>
                            @else
                                <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ __('Subscription') }}</p>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-right font-medium">{{ $payment->currency }} {{ number_format($payment->tenant_net_amount ?: ($payment->gross_amount ?: $payment->amount), 2) }}</td>
                        <td class="px-4 py-3 text-right">
                            @if ($payment->provider === \App\Support\PaymentGatewayCatalog::MANUAL_BANK && $payment->status === 'pending')
                                <flux:button
                                    type="button"
                                    size="xs"
                                    variant="primary"
                                    icon="check"
                                    wire:click="confirmManualTransfer({{ $payment->id }})"
                                    wire:confirm="Confirm this bank transfer and provision hotspot access?"
                                    wire:loading.attr="disabled"
                                    wire:target="confirmManualTransfer({{ $payment->id }})"
                                >
                                    <span wire:loading.remove wire:target="confirmManualTransfer({{ $payment->id }})">{{ __('Confirm') }}</span>
                                    <span wire:loading wire:target="confirmManualTransfer({{ $payment->id }})">{{ __('Confirming...') }}</span>
                                </flux:button>
                            @elseif ($payment->provider !== \App\Support\PaymentGatewayCatalog::MANUAL_BANK && $payment->status !== 'successful')
                                @if ($payment->provider_reference)
                                    <flux:button
                                        type="button"
                                        size="xs"
                                        variant="outline"
                                        icon="arrow-path"
                                        wire:click="verifyPayment({{ $payment->id }})"
                                        wire:confirm="Re-check this payment with the gateway now?"
                                        wire:loading.attr="disabled"
                                        wire:target="verifyPayment({{ $payment->id }})"
                                    >
                                        <span wire:loading.remove wire:target="verifyPayment({{ $payment->id }})">{{ __('Verify') }}</span>
                                        <span wire:loading wire:target="verifyPayment({{ $payment->id }})">{{ __('Verifying...') }}</span>
                                    </flux:button>
                                @else
                                    @if ($payment->status === 'pending')
                                        <flux:button
                                            type="button"
                                            size="xs"
                                            variant="outline"
                                            icon="trash"
                                            tooltip="{{ __('No provider reference: the checkout never reached the gateway') }}"
                                            wire:click="cleanAbandonedPayment({{ $payment->id }})"
                                            wire:confirm="Mark this checkout as abandoned? It never reached the payment gateway. (A Flutterwave card payment is checked first and granted if it was actually paid.)"
                                            wire:loading.attr="disabled"
                                            wire:target="cleanAbandonedPayment({{ $payment->id }})"
                                        >
                                            <span wire:loading.remove wire:target="cleanAbandonedPayment({{ $payment->id }})">{{ __('Clean') }}</span>
                                            <span wire:loading wire:target="cleanAbandonedPayment({{ $payment->id }})">{{ __('Cleaning...') }}</span>
                                        </flux:button>
                                    @else
                                        <span class="text-xs text-zinc-400 dark:text-zinc-500" title="{{ __('No provider reference yet') }}">{{ __('No reference') }}</span>
                                    @endif
                                @endif
                            @elseif ($payment->status === 'successful' && $payment->subscription && $payment->subscription->expires_at->isFuture() && blank($payment->voucher_id))
                                <flux:button
                                    type="button"
                                    size="xs"
                                    variant="outline"
                                    icon="lifebuoy"
                                    wire:click="generateRecoveryVoucher({{ $payment->id }})"
                                    wire:confirm="Generate a one-time voucher linked to this payment, and end access for the current MAC ({{ $payment->subscription->mac_address }})? Give the resulting code to the customer to redeem on the portal's voucher box."
                                    wire:loading.attr="disabled"
                                    wire:target="generateRecoveryVoucher({{ $payment->id }})"
                                >
                                    <span wire:loading.remove wire:target="generateRecoveryVoucher({{ $payment->id }})">{{ __('Recover access') }}</span>
                                    <span wire:loading wire:target="generateRecoveryVoucher({{ $payment->id }})">{{ __('Generating...') }}</span>
                                </flux:button>
                            @elseif ($payment->status === 'successful' && ! $payment->subscription && ! $payment->voucher && ! $payment->pppoeSubscriber)
                                <flux:button
                                    type="button"
                                    size="xs"
                                    variant="primary"
                                    icon="bolt"
                                    wire:click="reprovisionPayment({{ $payment->id }})"
                                    wire:confirm="This successful payment was never provisioned -- grant hotspot access now for MAC {{ data_get($payment->payload, 'mac', 'unknown') }}?"
                                    wire:loading.attr="disabled"
                                    wire:target="reprovisionPayment({{ $payment->id }})"
                                >
                                    <span wire:loading.remove wire:target="reprovisionPayment({{ $payment->id }})">{{ __('Reprovision') }}</span>
                                    <span wire:loading wire:target="reprovisionPayment({{ $payment->id }})">{{ __('Provisioning...') }}</span>
                                </flux:button>
                            @else
                                <span class="text-xs text-zinc-400 dark:text-zinc-500">-</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="10" class="px-4 py-8 text-center text-zinc-500 dark:text-zinc-400">{{ __('No payments found.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-4">{{ $payments->links() }}</div>

    <flux:modal wire:model.self="showRecoveryVoucherModal" class="max-w-md" :dismissible="true">
        <div class="space-y-4" x-data="{ copied: false }">
            <div>
                <flux:heading size="lg">{{ $voucherModalMode === 'purchase' ? 'Voucher code generated' : 'Recovery voucher generated' }}</flux:heading>
                <flux:subheading>
                    @if ($voucherModalMode === 'purchase')
                        {{ __('For payment :ref. Give this code to the customer -- they (or whoever they\'re buying it for) can redeem it anytime from the portal\'s "Have a voucher?" box, on any device.', ['ref' => $recoveryVoucherTxRef]) }}
                    @else
                        {{ __('For payment :ref. Read this code out to the customer -- they enter it in the "Have a voucher?" box on the hotspot portal to get access under their current device, with nothing charged again.', ['ref' => $recoveryVoucherTxRef]) }}
                    @endif
                </flux:subheading>
            </div>

            <div class="flex items-center justify-between gap-3 rounded-md border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 px-4 py-3">
                <span class="font-mono text-lg font-semibold tracking-wide">{{ $recoveryVoucherCode }}</span>
                <flux:button
                    type="button"
                    variant="outline"
                    size="sm"
                    icon="clipboard"
                    @click="copied = await window.copyText(@js($recoveryVoucherCode)); setTimeout(() => copied = false, 1800)"
                >
                    <span x-show="! copied">{{ __('Copy') }}</span>
                    <span x-cloak x-show="copied">{{ __('Copied') }}</span>
                </flux:button>
            </div>

            <div class="flex justify-end">
                <flux:button type="button" variant="ghost" wire:click="closeRecoveryVoucherModal">{{ __('Close') }}</flux:button>
            </div>
        </div>
    </flux:modal>
</div>
