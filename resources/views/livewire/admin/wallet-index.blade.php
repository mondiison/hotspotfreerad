<div class="space-y-6">
    @if (! $tenant->wallet_enabled)
        <section class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-6 shadow-sm">
            <h2 class="text-base font-semibold">{{ __('Enable the platform wallet') }}</h2>
            <p class="mt-2 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Skip setting up your own payment gateway account. Customer payments route through the MMS Radius platform gateway instead, and your share accumulates here as a wallet balance you can withdraw whenever you like.') }}</p>

            @if ($canEnable)
                <flux:button type="button" wire:click="enableWallet" variant="primary" class="mt-4" wire:loading.attr="disabled" wire:target="enableWallet">
                    <span wire:loading.remove wire:target="enableWallet">{{ __('Enable Wallet') }}</span>
                    <span wire:loading wire:target="enableWallet">{{ __('Enabling...') }}</span>
                </flux:button>
                <flux:error name="wallet" />
            @else
                <div class="mt-4 rounded-md border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                    {{ $canEnableError ?? 'This feature is not available on your current platform plan.' }}
                </div>
                <flux:button href="{{ route('admin.billing.index') }}" wire:navigate variant="outline" class="mt-3">{{ __('View platform plans') }}</flux:button>
            @endif
        </section>
    @else
        <section class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-6 shadow-sm">
            <div class="flex flex-wrap items-end justify-between gap-4">
                <div>
                    <p class="text-sm text-zinc-500 dark:text-zinc-400">{{ __('Wallet balance') }}</p>
                    <p class="mt-1 text-3xl font-semibold">{{ $tenant->wallet?->currency ?? 'NGN' }} {{ number_format($balance, 2) }}</p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <flux:badge color="emerald">{{ __('Wallet active') }}</flux:badge>
                    <flux:modal.trigger name="disable-wallet-confirm">
                        <flux:button type="button" variant="ghost" size="sm">{{ __('Disable wallet mode') }}</flux:button>
                    </flux:modal.trigger>
                </div>
            </div>
        </section>

        <flux:modal name="disable-wallet-confirm" class="md:w-md" :dismissible="true">
            <div class="space-y-5">
                <div>
                    <flux:heading size="lg">{{ __('Disable wallet mode?') }}</flux:heading>
                    <flux:text class="mt-2">{{ __('Customer checkout for every shop you own will immediately switch to that shop\'s own configured gateway instead of the platform account. Your current wallet balance and full transaction history are kept -- you can still request a withdrawal for any balance already accrued.') }}</flux:text>
                </div>
                <div class="flex justify-end gap-3">
                    <flux:modal.close>
                        <flux:button type="button" variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>
                    <flux:button type="button" variant="danger" wire:click="disableWallet" x-on:click="$flux.modal('disable-wallet-confirm').close()">{{ __('Disable wallet mode') }}</flux:button>
                </div>
            </div>
        </flux:modal>

        <section class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-6 shadow-sm">
            <h2 class="text-base font-semibold">{{ __('Who pays the platform commission?') }}</h2>
            <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Choose whether you absorb the platform\'s cut, or the customer pays it on top of the package price.') }}</p>

            <div class="mt-4 flex flex-col gap-2">
                <label class="flex items-start gap-3 text-sm">
                    <input type="radio" wire:model="commissionBearer" value="tenant" class="mt-1">
                    <span>
                        <span class="font-medium">{{ __('I\'ll absorb it') }}</span>
                        <span class="block text-zinc-500 dark:text-zinc-400">{{ __('Customer pays the package price as listed; your wallet nets price minus commission.') }}</span>
                    </span>
                </label>
                <label class="flex items-start gap-3 text-sm">
                    <input type="radio" wire:model="commissionBearer" value="customer" class="mt-1">
                    <span>
                        <span class="font-medium">{{ __('Pass it to the customer') }}</span>
                        <span class="block text-zinc-500 dark:text-zinc-400">{{ __('Customer is charged the package price plus commission; your wallet nets the full package price.') }}</span>
                    </span>
                </label>
            </div>

            <flux:button type="button" wire:click="saveCommissionBearer" variant="outline" size="sm" class="mt-4">{{ __('Save') }}</flux:button>
        </section>

        <section class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-6 shadow-sm">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <h2 class="text-base font-semibold">{{ __('Settlement account') }}</h2>
                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Withdrawals are paid to this account. Verify it once here instead of retyping it every time you request a withdrawal.') }}</p>
                </div>
                @if (! $editingSettlementAccount)
                    <flux:button type="button" wire:click="startEditingSettlementAccount" variant="outline" size="sm">{{ __('Update settlement account') }}</flux:button>
                @endif
            </div>

            @if (! $editingSettlementAccount)
                <div class="mt-4 flex items-center gap-3 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                    <flux:icon name="check-badge" class="size-5 shrink-0" />
                    <div>
                        <p class="font-medium">{{ $tenant->settlement_account_name }}</p>
                        <p>{{ $tenant->settlement_bank_name }} — {{ $tenant->settlement_account_number }}</p>
                        <p class="text-xs text-emerald-700">Verified {{ $tenant->settlement_verified_at->diffForHumans() }}</p>
                    </div>
                </div>
            @else
                @if (! $bankVerificationAvailable)
                    <div class="mt-4 rounded-md border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                        {{ __('Bank account verification isn\'t available yet — ask a super admin to configure a platform payment gateway (Paystack, Monnify, or Flutterwave) under "Default Platform Gateway" on the Billing page first.') }}
                    </div>
                @else
                    <div class="mt-4 grid gap-4 md:grid-cols-2">
                        <flux:field>
                            <flux:label>{{ __('Bank') }}</flux:label>
                            <flux:select wire:model.live="selectedBankCode">
                                <flux:select.option value="">{{ __('Select bank') }}</flux:select.option>
                                @foreach ($banks as $bank)
                                    <flux:select.option value="{{ $bank['code'] }}">{{ $bank['name'] }}</flux:select.option>
                                @endforeach
                            </flux:select>
                            <flux:error name="selectedBankCode" />
                        </flux:field>
                        <flux:field>
                            <flux:label>{{ __('Account number') }}</flux:label>
                            <flux:input wire:model.live.debounce.500ms="settlementAccountNumber" placeholder="0123456789" maxlength="10" />
                            <flux:error name="settlementAccountNumber" />
                        </flux:field>

                        <div class="md:col-span-2">
                            @if ($resolvedAccountName)
                                <div class="flex flex-wrap items-center justify-between gap-3 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                                    <span>{{ __('Verified:') }} <span class="font-semibold">{{ $resolvedAccountName }}</span></span>
                                    <flux:button type="button" wire:click="saveSettlementAccount" variant="primary" size="sm" wire:loading.attr="disabled" wire:target="saveSettlementAccount">{{ __('Save settlement account') }}</flux:button>
                                </div>
                            @else
                                <flux:button type="button" wire:click="verifySettlementAccount" variant="outline" wire:loading.attr="disabled" wire:target="verifySettlementAccount">
                                    <span wire:loading.remove wire:target="verifySettlementAccount">{{ __('Verify account') }}</span>
                                    <span wire:loading wire:target="verifySettlementAccount">{{ __('Verifying...') }}</span>
                                </flux:button>
                                @if ($verifyError)
                                    <p class="mt-2 text-sm text-red-600">{{ $verifyError }}</p>
                                @endif
                            @endif
                        </div>
                    </div>
                @endif
            @endif
        </section>

        <section class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-6 shadow-sm">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <h2 class="text-base font-semibold">{{ __('Request a withdrawal') }}</h2>
                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Requests are reviewed and paid out manually to your saved settlement account above. The amount is set aside from your balance as soon as you submit the request.') }}</p>
                </div>

                @if ($tenant->hasVerifiedSettlementAccount())
                    <flux:button type="button" wire:click="openWithdrawModal" variant="primary" size="sm">{{ __('Request withdrawal') }}</flux:button>
                @endif
            </div>

            @if (! $tenant->hasVerifiedSettlementAccount())
                <p class="mt-4 text-sm text-amber-700">{{ __('Save and verify a settlement account above before requesting a withdrawal.') }}</p>
            @endif
        </section>

        <flux:modal wire:model.self="showWithdrawModal" class="md:w-96">
            <form wire:submit="requestWithdrawal" class="space-y-4">
                <div>
                    <flux:heading size="lg">{{ __('Request a withdrawal') }}</flux:heading>
                    <flux:subheading>{{ __('Paid out manually to :bank — :account.', ['bank' => $tenant->settlement_bank_name, 'account' => $tenant->settlement_account_number]) }}</flux:subheading>
                </div>

                <flux:field>
                    <flux:label>{{ __('Amount you want to receive') }}</flux:label>
                    <flux:input type="number" step="0.01" min="1" wire:model.live.debounce.400ms="withdrawAmount" placeholder="0.00" autofocus />
                    <flux:error name="withdrawAmount" />
                </flux:field>

                @if ($feePreview)
                    <div class="rounded-md border border-zinc-200 bg-zinc-50 px-4 py-3 text-sm dark:border-zinc-700 dark:bg-zinc-800">
                        <div class="flex items-center justify-between">
                            <span class="text-zinc-500 dark:text-zinc-400">{{ __('You receive') }}</span>
                            <span class="font-medium">{{ $tenant->wallet?->currency ?? 'NGN' }} {{ number_format($feePreview['net_amount'], 2) }}</span>
                        </div>
                        <div class="mt-1 flex items-center justify-between">
                            <span class="text-zinc-500 dark:text-zinc-400">{{ __('Withdrawal fee') }}</span>
                            <span class="font-medium">{{ $tenant->wallet?->currency ?? 'NGN' }} {{ number_format($feePreview['fee_amount'], 2) }}</span>
                        </div>
                        <div class="mt-2 flex items-center justify-between border-t border-zinc-200 pt-2 dark:border-zinc-700">
                            <span class="font-medium">{{ __('Total deducted from wallet') }}</span>
                            <span class="font-semibold">{{ $tenant->wallet?->currency ?? 'NGN' }} {{ number_format($feePreview['gross_amount'], 2) }}</span>
                        </div>
                        <div class="mt-2 flex items-center justify-between border-t border-zinc-200 pt-2 dark:border-zinc-700">
                            <span class="text-zinc-500 dark:text-zinc-400">{{ __('Wallet balance now') }}</span>
                            <span class="font-medium">{{ $tenant->wallet?->currency ?? 'NGN' }} {{ number_format($balance, 2) }}</span>
                        </div>
                        <div class="mt-1 flex items-center justify-between">
                            <span class="text-zinc-500 dark:text-zinc-400">{{ __('Wallet balance after') }}</span>
                            <span class="font-semibold {{ $feePreview['gross_amount'] > $balance ? 'text-red-600' : '' }}">{{ $tenant->wallet?->currency ?? 'NGN' }} {{ number_format($balance - $feePreview['gross_amount'], 2) }}</span>
                        </div>
                        @if ($feePreview['gross_amount'] > $balance)
                            <p class="mt-2 text-xs text-red-600">{{ __('This exceeds your :amount balance once the fee is included.', ['amount' => ($tenant->wallet?->currency ?? 'NGN').' '.number_format($balance, 2)]) }}</p>
                        @endif
                    </div>
                @endif

                <div class="flex justify-end gap-3">
                    <flux:button type="button" variant="ghost" wire:click="$set('showWithdrawModal', false)">{{ __('Cancel') }}</flux:button>
                    <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="requestWithdrawal">
                        <span wire:loading.remove wire:target="requestWithdrawal">{{ __('Submit request') }}</span>
                        <span wire:loading wire:target="requestWithdrawal">{{ __('Submitting...') }}</span>
                    </flux:button>
                </div>
            </form>
        </flux:modal>

        <section class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 shadow-sm">
            <div class="border-b border-zinc-200 dark:border-zinc-700 px-6 py-4">
                <h2 class="text-base font-semibold">{{ __('Withdrawal requests') }}</h2>
                <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Every request you\'ve submitted, and its current status.') }}</p>
            </div>

            <div class="px-6 pt-4">
                @php
                    $withdrawalActiveFilters = [];
                    if (filled($withdrawalStatus)) {
                        $withdrawalActiveFilters[] = ['label' => 'Status: '.ucfirst($withdrawalStatus), 'clear' => "\$set('withdrawalStatus', '')"];
                    }
                @endphp
                <x-admin.filter-bar modal-name="filters-wallet-withdrawals" :active="$withdrawalActiveFilters" clear-all="clearWithdrawalFilters">
                    <flux:select wire:model.live="withdrawalStatus">
                        <flux:select.option value="">{{ __('All statuses') }}</flux:select.option>
                        <flux:select.option value="pending">{{ __('Pending') }}</flux:select.option>
                        <flux:select.option value="approved">{{ __('Approved') }}</flux:select.option>
                        <flux:select.option value="paid">{{ __('Paid') }}</flux:select.option>
                        <flux:select.option value="rejected">{{ __('Rejected') }}</flux:select.option>
                    </flux:select>
                </x-admin.filter-bar>
            </div>

            @if ($withdrawals->isNotEmpty())
                <div class="divide-y divide-zinc-200 dark:divide-zinc-700">
                    @foreach ($withdrawals as $withdrawal)
                        <div class="flex items-center justify-between px-6 py-3 text-sm">
                            <div>
                                <p class="font-medium">{{ $tenant->wallet?->currency ?? 'NGN' }} {{ number_format($withdrawal->amount, 2) }}</p>
                                @if ((float) $withdrawal->fee_amount > 0)
                                    <p class="text-xs text-zinc-400 dark:text-zinc-500">+ {{ number_format($withdrawal->fee_amount, 2) }} fee — {{ number_format($withdrawal->grossAmount(), 2) }} deducted</p>
                                @endif
                                <p class="text-zinc-500 dark:text-zinc-400">{{ $withdrawal->bank_name }} — {{ $withdrawal->account_number }} — {{ $withdrawal->created_at->diffForHumans() }}</p>
                            </div>
                            <div class="flex shrink-0 items-center gap-1.5">
                                <flux:badge :color="match($withdrawal->status) { 'paid' => 'emerald', 'approved' => 'blue', 'rejected' => 'red', default => 'amber' }">
                                    {{ ucfirst($withdrawal->status) }}
                                </flux:badge>
                                @if (filled($withdrawal->admin_notes))
                                    <flux:button
                                        type="button"
                                        icon="information-circle"
                                        variant="ghost"
                                        size="xs"
                                        square
                                        tooltip="{{ $withdrawal->admin_notes }}"
                                        aria-label="Why this request was {{ $withdrawal->status }}"
                                    />
                                @endif
                            </div>
                        </div>
                    @endforeach
                </div>
                <div class="px-6 py-4">
                    {{ $withdrawals->links() }}
                </div>
            @else
                <p class="px-6 py-6 text-sm text-zinc-500 dark:text-zinc-400">{{ __('No withdrawal requests match this view.') }}</p>
            @endif
        </section>

        <section class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 shadow-sm">
            <div class="border-b border-zinc-200 dark:border-zinc-700 px-6 py-4">
                <h2 class="text-base font-semibold">{{ __('Transaction history') }}</h2>
            </div>

            <div class="px-6 pt-4">
                @php
                    $txActiveFilters = [];
                    if (filled($txType)) {
                        $txActiveFilters[] = ['label' => 'Type: '.ucfirst($txType), 'clear' => "\$set('txType', '')"];
                    }
                    if (filled($txFrom)) {
                        $txActiveFilters[] = ['label' => 'From: '.$txFrom, 'clear' => "\$set('txFrom', '')"];
                    }
                    if (filled($txTo)) {
                        $txActiveFilters[] = ['label' => 'To: '.$txTo, 'clear' => "\$set('txTo', '')"];
                    }
                @endphp
                <x-admin.filter-bar modal-name="filters-wallet-transactions" :active="$txActiveFilters" clear-all="clearTransactionFilters">
                    <flux:select wire:model.live="txType">
                        <flux:select.option value="">{{ __('All types') }}</flux:select.option>
                        <flux:select.option value="credit">{{ __('Credit') }}</flux:select.option>
                        <flux:select.option value="debit">{{ __('Debit') }}</flux:select.option>
                    </flux:select>
                    <flux:field>
                        <flux:label>{{ __('From') }}</flux:label>
                        <flux:input type="date" wire:model.live="txFrom" />
                    </flux:field>
                    <flux:field>
                        <flux:label>{{ __('To') }}</flux:label>
                        <flux:input type="date" wire:model.live="txTo" />
                    </flux:field>
                </x-admin.filter-bar>
            </div>

            @if ($transactions && $transactions->isNotEmpty())
                <div class="divide-y divide-zinc-200 dark:divide-zinc-700">
                    @foreach ($transactions as $transaction)
                        <div class="flex items-center justify-between px-6 py-3 text-sm">
                            <div>
                                <p class="font-medium">{{ $transaction->description }}</p>
                                <p class="text-zinc-500 dark:text-zinc-400">{{ $transaction->created_at->diffForHumans() }}</p>
                            </div>
                            <p class="font-mono font-medium {{ $transaction->type === 'credit' ? 'text-emerald-600' : 'text-red-600' }}">
                                {{ $transaction->type === 'credit' ? '+' : '-' }}{{ number_format($transaction->amount, 2) }}
                            </p>
                        </div>
                    @endforeach
                </div>
                <div class="px-6 py-4">
                    {{ $transactions->links() }}
                </div>
            @else
                <p class="px-6 py-6 text-sm text-zinc-500 dark:text-zinc-400">{{ __('No transactions match this view.') }}</p>
            @endif
        </section>
    @endif
</div>
