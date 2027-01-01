{{-- Pay the platform by bank transfer (2026-12-28). Expects $offlinePayment from OfflineBillingPaymentService::detailsFor(). --}}
@if (! empty($offlinePayment))
    <section class="rounded-2xl border border-zinc-200 bg-white p-4 dark:border-zinc-800 dark:bg-zinc-900" x-data="{ copied: false }">
        <div class="flex items-start gap-3">
            <flux:icon name="building-library" class="mt-0.5 size-5 shrink-0 text-zinc-500" />
            <div class="min-w-0 flex-1">
                <p class="text-sm font-semibold">{{ __('Pay by bank transfer') }}</p>
                <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-400">{{ __('Transfer to the account below, then send us proof of payment. We\'ll renew your subscription once it\'s confirmed.') }}</p>
                <dl class="mt-3 grid gap-2 text-sm sm:grid-cols-3">
                    <div><dt class="text-xs text-zinc-500">{{ __('Bank') }}</dt><dd class="font-medium">{{ $offlinePayment['bank_name'] }}</dd></div>
                    <div>
                        <dt class="text-xs text-zinc-500">{{ __('Account number') }}</dt>
                        <dd class="flex items-center gap-2 font-mono font-medium">
                            {{ $offlinePayment['account_number'] }}
                            <button type="button" class="text-xs font-sans text-teal-700 underline dark:text-teal-400" x-on:click="window.copyText(@js($offlinePayment['account_number'])); copied = true; setTimeout(() => copied = false, 1500)" x-text="copied ? @js(__('Copied')) : @js(__('Copy'))">{{ __('Copy') }}</button>
                        </dd>
                    </div>
                    <div><dt class="text-xs text-zinc-500">{{ __('Account name') }}</dt><dd class="font-medium">{{ $offlinePayment['account_name'] }}</dd></div>
                </dl>
                @if (! empty($offlinePayment['coupon']))
                    <p class="mt-2 text-sm text-teal-800 dark:text-teal-300">{{ __('Your renewal offer:') }} <strong class="font-mono">{{ $offlinePayment['coupon']['code'] }}</strong> ({{ $offlinePayment['coupon']['summary'] }}). {{ __('Mention it when you send proof and we\'ll apply it.') }}</p>
                @endif
                @if (! empty($offlinePayment['note']))
                    <p class="mt-2 text-sm text-zinc-600 dark:text-zinc-400">{{ $offlinePayment['note'] }}</p>
                @endif
                @if (! empty($offlinePayment['whatsapp_url']))
                    <div class="mt-3">
                        <flux:button size="sm" variant="primary" icon="chat-bubble-left-right" href="{{ $offlinePayment['whatsapp_url'] }}" target="_blank" rel="noopener">{{ __('Send proof on WhatsApp') }}</flux:button>
                    </div>
                @endif
            </div>
        </div>
    </section>
@endif
