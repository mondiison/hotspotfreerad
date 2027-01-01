<div class="space-y-6">
    @if ($statusMessage)
        <div class="rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
            {{ $statusMessage }}
        </div>
    @endif

    @if ($errorMessage)
        <div class="rounded-md border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
            {{ $errorMessage }}
        </div>
    @endif

    <section class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-6 shadow-sm">
        <h2 class="text-base font-semibold">{{ __('Withdrawal fee') }}</h2>
        <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Charged on every tenant withdrawal, on top of the amount they request — the tenant sees this fee before submitting.') }}</p>

        <form wire:submit="saveFeeSettings" class="mt-4 flex flex-wrap items-end gap-3">
            <flux:field>
                <flux:label>{{ __('Type') }}</flux:label>
                <flux:select wire:model="feeType" class="w-40">
                    <flux:select.option value="fixed">{{ __('Fixed amount') }}</flux:select.option>
                    <flux:select.option value="percentage">{{ __('Percentage') }}</flux:select.option>
                </flux:select>
            </flux:field>
            <flux:field>
                <flux:label>{{ $feeType === 'percentage' ? 'Rate (%)' : 'Amount' }}</flux:label>
                <flux:input type="number" step="0.01" min="0" wire:model="feeValue" class="w-32" />
                <flux:error name="feeValue" />
            </flux:field>
            <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="saveFeeSettings">
                <span wire:loading.remove wire:target="saveFeeSettings">{{ __('Save') }}</span>
                <span wire:loading wire:target="saveFeeSettings">{{ __('Saving...') }}</span>
            </flux:button>
        </form>
    </section>

    <div class="flex items-center gap-2">
        @foreach (['pending' => 'Pending', 'approved' => 'Approved', 'paid' => 'Paid', 'rejected' => 'Rejected', 'all' => 'All'] as $value => $label)
            <button
                type="button"
                wire:click="$set('statusFilter', '{{ $value }}')"
                class="rounded-md px-3 py-1.5 text-xs font-medium {{ $statusFilter === $value ? 'bg-zinc-950 text-white dark:bg-zinc-100 dark:text-zinc-900' : 'border border-zinc-200 text-zinc-600 hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-300 dark:hover:bg-zinc-800' }}"
            >
                {{ $label }}
            </button>
        @endforeach
    </div>

    <section class="overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 shadow-sm">
        @if ($withdrawals->isEmpty())
            <p class="px-6 py-6 text-sm text-zinc-500 dark:text-zinc-400">{{ __('No withdrawal requests here.') }}</p>
        @else
            <div class="divide-y divide-zinc-200 dark:divide-zinc-700">
                @foreach ($withdrawals as $withdrawal)
                    <div class="px-6 py-4">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div>
                                <p class="font-medium">{{ $withdrawal->tenant->company_name }} — {{ $withdrawal->wallet?->currency ?? 'NGN' }} {{ number_format($withdrawal->amount, 2) }}</p>
                                @if ((float) $withdrawal->fee_amount > 0)
                                    <p class="text-xs text-zinc-400 dark:text-zinc-500">+ {{ number_format($withdrawal->fee_amount, 2) }} fee — {{ number_format($withdrawal->grossAmount(), 2) }} debited from wallet</p>
                                @endif
                                <p class="text-sm text-zinc-500 dark:text-zinc-400">{{ $withdrawal->bank_name }} — {{ $withdrawal->account_number }} — {{ $withdrawal->account_name }}</p>
                                <p class="mt-1 text-xs text-zinc-400 dark:text-zinc-500">{{ __('Requested by :name :time', ['name' => $withdrawal->requestedBy?->name, 'time' => $withdrawal->created_at->diffForHumans()]) }}</p>
                                @if ($withdrawal->processedBy)
                                    <p class="text-xs text-zinc-400 dark:text-zinc-500">{{ __('Last updated by :name :time', ['name' => $withdrawal->processedBy->name, 'time' => $withdrawal->processed_at?->diffForHumans()]) }}</p>
                                @endif
                                @if ($withdrawal->admin_notes)
                                    <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ __('Note') }}: {{ $withdrawal->admin_notes }}</p>
                                @endif
                            </div>
                            <flux:badge :color="match($withdrawal->status) { 'paid' => 'emerald', 'approved' => 'blue', 'rejected' => 'red', default => 'amber' }">
                                {{ ucfirst($withdrawal->status) }}
                            </flux:badge>
                        </div>

                        @if (in_array($withdrawal->status, ['pending', 'approved'], true))
                            <div class="mt-3">
                                @if ($notesForId === $withdrawal->id)
                                    <div class="flex flex-wrap items-center gap-2">
                                        <flux:input wire:model="notes" placeholder="{{ __('Optional note') }}" size="sm" class="max-w-xs" />
                                        @if ($withdrawal->status === 'pending')
                                            <flux:button type="button" wire:click="approve({{ $withdrawal->id }})" variant="outline" size="sm">{{ __('Approve') }}</flux:button>
                                            <flux:button type="button" wire:click="reject({{ $withdrawal->id }})" variant="danger" size="sm">{{ __('Reject') }}</flux:button>
                                        @endif
                                        <flux:button type="button" wire:click="markPaid({{ $withdrawal->id }})" variant="primary" size="sm">{{ __('Mark paid') }}</flux:button>
                                        <flux:button type="button" wire:click="$set('notesForId', null)" variant="ghost" size="sm">{{ __('Cancel') }}</flux:button>
                                    </div>
                                @else
                                    <flux:button type="button" wire:click="startNotes({{ $withdrawal->id }})" variant="outline" size="sm">{{ __('Review') }}</flux:button>
                                @endif
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>
            <div class="px-6 py-4">
                {{ $withdrawals->links() }}
            </div>
        @endif
    </section>
</div>
