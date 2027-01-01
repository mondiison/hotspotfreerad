<x-layouts.client title="{{ __('Billing') }}">
    @php
        $subscription = $client->currentBillingSubscription;
        $plan = $subscription?->clientBillingPlan;
        $needsPayment = in_array($subscription?->status, ['trialing', 'past_due'], true)
            || ($subscription?->status === 'active' && $subscription->current_period_ends_at?->isPast());
        $annualSavingsPercent = ($plan && $plan->annual_price && $plan->price > 0)
            ? round((1 - ((float) $plan->annual_price / 12) / (float) $plan->price) * 100)
            : null;
    @endphp

    <div class="rounded-lg border border-zinc-200 bg-white p-5">
        <p class="text-sm text-zinc-500">{{ __('Plan') }}</p>
        <p class="text-lg font-semibold">{{ $plan?->name ?? 'No plan' }}</p>
        <p class="text-sm text-zinc-500">{{ $subscription?->currency }} {{ number_format($subscription?->amount ?? $plan?->price ?? 0, 2) }} / {{ $subscription?->billing_cycle === 'annual' ? 'year' : 'month' }}</p>

        <p class="mt-4 text-sm text-zinc-500">{{ __('Status') }}</p>
        <p class="font-medium">
            {{ str($subscription?->status ?? 'none')->replace('_', ' ')->title() }}
            @if ($subscription?->status === 'trialing' && $subscription->trial_ends_at)
                &middot; {{ __('trial ends :date', ['date' => $subscription->trial_ends_at->displayTz()->format('M j, Y')]) }}
            @elseif ($subscription?->status === 'active' && $subscription->current_period_ends_at)
                &middot; {{ __('renews :date', ['date' => $subscription->current_period_ends_at->displayTz()->format('M j, Y')]) }}
            @endif
        </p>

        @if ($needsPayment)
            <form method="POST" action="{{ route('client.billing.checkout') }}" class="mt-5 space-y-4">
                @csrf
                @if (! $gateway)
                    <p class="text-sm text-amber-600">{{ __('Payments aren\'t configured yet. Contact support.') }}</p>
                @else
                    @if ($plan?->annual_price)
                        <fieldset class="grid grid-cols-2 gap-3">
                            <label class="cursor-pointer rounded-lg border border-zinc-200 p-3 has-[:checked]:border-zinc-900 has-[:checked]:ring-1 has-[:checked]:ring-zinc-900">
                                <input type="radio" name="billing_cycle" value="monthly" checked class="sr-only">
                                <span class="block text-sm font-semibold">{{ __('Monthly') }}</span>
                                <span class="block text-sm text-zinc-500">{{ $plan->currency }} {{ number_format($plan->price, 2) }}{{ __('/mo') }}</span>
                            </label>
                            <label class="cursor-pointer rounded-lg border border-zinc-200 p-3 has-[:checked]:border-zinc-900 has-[:checked]:ring-1 has-[:checked]:ring-zinc-900">
                                <input type="radio" name="billing_cycle" value="annual" class="sr-only">
                                <span class="block text-sm font-semibold">{{ __('Annual') }}</span>
                                <span class="block text-sm text-zinc-500">{{ $plan->currency }} {{ number_format($plan->annual_price, 2) }}{{ __('/yr') }}</span>
                                @if ($annualSavingsPercent > 0)
                                    <span class="mt-1 inline-block rounded-full bg-lime-100 px-2 py-0.5 text-xs font-medium text-lime-800">{{ __('Save :percent%', ['percent' => $annualSavingsPercent]) }}</span>
                                @endif
                            </label>
                        </fieldset>
                    @endif
                    <flux:button type="submit" variant="primary">{{ __('Pay now') }}</flux:button>
                @endif
            </form>
        @endif
    </div>
</x-layouts.client>
