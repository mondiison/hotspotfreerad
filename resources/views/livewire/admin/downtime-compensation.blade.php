<div class="space-y-6">
    <section class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-6 shadow-sm">
        <h2 class="text-base font-semibold">{{ __('Downtime window') }}</h2>
        <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
            {{ __('Enter exactly when the outage started and ended. Every subscription whose own paid window overlapped') }}
            {{ __('this period gets extended by exactly how much of its own time fell inside it -- not a flat amount.') }}
        </p>

        <form wire:submit="runPreview" class="mt-4 grid gap-4 sm:grid-cols-3">
            <flux:field>
                <flux:label>{{ __('Downtime start') }}</flux:label>
                <flux:input type="datetime-local" wire:model="downtimeStart" />
                <flux:error name="downtimeStart" />
            </flux:field>
            <flux:field>
                <flux:label>{{ __('Downtime end') }}</flux:label>
                <flux:input type="datetime-local" wire:model="downtimeEnd" />
                <flux:error name="downtimeEnd" />
            </flux:field>
            <flux:field>
                <flux:label>{{ __('Shop (optional)') }}</flux:label>
                <flux:select wire:model="shopId">
                    <flux:select.option value="">{{ __('All shops') }}</flux:select.option>
                    @foreach ($this->shops() as $shop)
                        <flux:select.option value="{{ $shop->id }}">{{ $shop->name }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:error name="shopId" />
            </flux:field>

            <div class="sm:col-span-3">
                <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="runPreview">
                    <span wire:loading.remove wire:target="runPreview">{{ __('Preview affected subscriptions') }}</span>
                    <span wire:loading wire:target="runPreview">{{ __('Checking...') }}</span>
                </flux:button>
            </div>
        </form>
    </section>

    @if ($result)
        <div class="rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950 dark:text-emerald-200">
            {{ __('Compensated :count subscription(s) across :shops -- a total of :time of lost access restored.', ['count' => $result['count'], 'shops' => implode(', ', $result['shops']) ?: __('no shops'), 'time' => gmdate('H\h i\m', $result['total_seconds'])]) }}
        </div>
    @endif

    @if ($hasPreviewed)
        <section class="overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 shadow-sm">
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-zinc-200 dark:border-zinc-700 px-6 py-4">
                <div>
                    <h2 class="text-base font-semibold">{{ __('Affected subscriptions') }}</h2>
                    <p class="text-sm text-zinc-500 dark:text-zinc-400">
                        {{ $previewRows->count() }} subscription(s) overlap this downtime window --
                        {{ gmdate('H\h i\m', $this->totalLostSeconds()) }} of paid access lost in total.
                    </p>
                </div>

                @if ($previewRows->isNotEmpty())
                    <flux:button variant="primary" wire:click="confirmApply">
                        {{ __('Apply compensation') }}
                    </flux:button>
                @endif
            </div>

            @if ($previewRows->isEmpty())
                <p class="px-6 py-6 text-sm text-zinc-500 dark:text-zinc-400">
                    {{ __('No subscriptions overlap this window -- nothing to compensate.') }}
                </p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="bg-zinc-50 dark:bg-zinc-800 text-left text-xs font-medium uppercase text-zinc-500 dark:text-zinc-400">
                            <tr>
                                <th class="px-6 py-3">{{ __('Device / Shop') }}</th>
                                <th class="px-6 py-3">{{ __('Phone') }}</th>
                                <th class="px-6 py-3">{{ __('Package') }}</th>
                                <th class="px-6 py-3">{{ __('Subscribed at') }}</th>
                                <th class="px-6 py-3">{{ __('Current expiry') }}</th>
                                <th class="px-6 py-3">{{ __('Lost time') }}</th>
                                <th class="px-6 py-3">{{ __('Status') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                            @foreach ($previewRows as $row)
                                <tr>
                                    <td class="px-6 py-3">
                                        <div class="font-medium">{{ $row['subscription']->mac_address }}</div>
                                        <div class="text-xs text-zinc-500 dark:text-zinc-400">{{ $row['subscription']->shop?->name ?? '-' }}</div>
                                    </td>
                                    <td class="px-6 py-3">
                                        @if (filled($row['phone']))
                                            <div class="flex items-center gap-2">
                                                <a href="{{ \App\Support\PhoneNumbers::telHref($row['phone'], auth()->user()?->tenant?->country) ?? 'tel:'.$row['phone'] }}" class="text-xs font-medium text-zinc-600 underline decoration-zinc-300 underline-offset-2 hover:text-zinc-900 dark:text-zinc-300 dark:hover:text-white" title="Call {{ $row['phone'] }}">
                                                    {{ \App\Support\PhoneNumbers::display($row['phone'], auth()->user()?->tenant?->country) }}
                                                </a>
                                                <a href="{{ \App\Support\PhoneNumbers::whatsappUrl($row['phone'], auth()->user()?->tenant?->country) }}" target="_blank" class="rounded-md bg-emerald-600 px-2 py-1 text-xs font-medium text-white hover:bg-emerald-700" title="{{ __('Message on WhatsApp') }}">
                                                    {{ __('WhatsApp') }}
                                                </a>
                                            </div>
                                        @else
                                            <span class="text-xs text-zinc-400 dark:text-zinc-500">{{ __('Not collected') }}</span>
                                        @endif
                                    </td>
                                    <td class="px-6 py-3">{{ $row['subscription']->package?->name ?? '-' }}</td>
                                    <td class="px-6 py-3">{{ $row['subscription']->starts_at->displayTz()->format('Y-m-d H:i') }}</td>
                                    <td class="px-6 py-3">{{ $row['subscription']->expires_at->displayTz()->format('Y-m-d H:i') }}</td>
                                    <td class="px-6 py-3">{{ gmdate('H\h i\m', $row['lost_seconds']) }}</td>
                                    <td class="px-6 py-3">
                                        @if ($row['already_expired'])
                                            <flux:badge color="red" size="sm">{{ __('Expired -- will re-grant access') }}</flux:badge>
                                        @else
                                            <flux:badge color="green" size="sm">{{ __('Still active') }}</flux:badge>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    @endif

    <flux:modal wire:model="showConfirmModal" class="max-w-md">
        <div class="space-y-4">
            <flux:heading size="lg">{{ __('Apply downtime compensation?') }}</flux:heading>
            <flux:text>
                {{ __('This will extend :count subscription(s) by exactly the time each one lost, and re-grant RADIUS access for any that have already expired. This cannot be undone automatically.', ['count' => $previewRows?->count() ?? 0]) }}
            </flux:text>
            <div class="flex justify-end gap-2">
                <flux:button variant="ghost" wire:click="$set('showConfirmModal', false)">{{ __('Cancel') }}</flux:button>
                <flux:button variant="primary" wire:click="apply" wire:loading.attr="disabled" wire:target="apply">
                    <span wire:loading.remove wire:target="apply">{{ __('Yes, apply compensation') }}</span>
                    <span wire:loading wire:target="apply">{{ __('Applying...') }}</span>
                </flux:button>
            </div>
        </div>
    </flux:modal>
</div>
