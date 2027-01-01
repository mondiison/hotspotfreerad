{{-- The "Have a voucher?" accordion item, extracted (2026-12-18, Phase 3)
     so the portal design's voucher_position can place it above or below
     the packages. Included from portal.blade.php with its full scope. --}}
                <flux:accordion.item heading="Have a voucher?" expanded>
                    <div x-data="{ redeeming: false }">
                        <div class="flex flex-col justify-between gap-3 sm:flex-row sm:items-center">
                            <p class="text-sm text-zinc-500">{{ __('Enter your voucher code.') }}</p>
                            <span class="shrink-0 rounded-md bg-zinc-100 px-2 py-1 text-xs font-medium text-zinc-600">{{ __('One-time code') }}</span>
                        </div>

                        <form method="POST" action="{{ route('hotspot.voucher.redeem') }}" class="mt-4 grid gap-2 sm:grid-cols-[1fr_auto]" @submit="redeeming = true">
                            @csrf
                            <input type="hidden" name="mac" value="{{ $macAddress }}">
                            <input type="hidden" name="nasid" value="{{ $router->nas_identifier }}">
                            @if ($loginUrl)
                                <input type="hidden" name="link-login" value="{{ $loginUrl }}">
                            @endif
                            @if ($originalUrl)
                                <input type="hidden" name="link-orig" value="{{ $originalUrl }}">
                            @endif
                            <div>
                                <input name="voucher_code" value="{{ old('voucher_code', preg_replace('/[^A-Za-z0-9-]/', '', (string) request()->query('voucher'))) }}" placeholder="{{ __('Enter voucher code') }}" class="w-full rounded-md border border-zinc-300 px-3 py-2 text-sm font-medium uppercase tracking-wide" required>
                                @error('voucher_code')
                                    <p class="mt-2 text-xs text-red-600">{{ $message }}</p>
                                @enderror
                            </div>
                            <button class="flex items-center justify-center gap-2 rounded-md px-4 py-2 text-sm font-medium text-white disabled:cursor-wait disabled:opacity-75" style="background-color: var(--brand)" :disabled="redeeming || {{ ($previewMode ?? false) ? 'true' : 'false' }}">
                                <span x-show="redeeming" class="h-4 w-4 animate-spin rounded-full border-2 border-white/30 border-t-white"></span>
                                <span x-text="redeeming ? @js(__('Checking...')) : @js(__('Redeem voucher'))">{{ __('Redeem voucher') }}</span>
                            </button>
                        </form>

                        @if ($shop->contactPhone())
                            <div class="mt-3">
                                <p class="text-xs font-medium text-zinc-500">{{ __('Don\'t have a code? Reach us to get one:') }}</p>
                                <div class="mt-2">
                                    <x-hotspot.contact-icons :phone="$shop->contactPhone()" :region="$shop->tenant?->country" />
                                </div>
                            </div>
                        @endif

                        {{--
                            2026-11-09, direct request: a display-only fallback
                            for customers who can't finish online checkout, or
                            prefer to pay by transfer and message in afterward --
                            independent of whichever gateway is actually active,
                            per-shop opt-in (show_bank_transfer_fallback, off by
                            default). No automated payment-to-voucher linking in
                            this first pass: the customer still messages the
                            tenant their reference after transferring, who then
                            issues a voucher by hand from the admin panel.

                            2026-11-10, direct follow-up: collapsed behind the
                            info icon by default (click to reveal, not hover --
                            this is a touch-first mobile page) rather than
                            always shown, plus a copy button on the account
                            number itself so it doesn't need to be retyped by
                            hand into a banking app.
                        --}}
                        @if ($shop->show_bank_transfer_fallback && filled($bankTransferFallback['account_number'] ?? null))
                            <div class="mt-4 rounded-md border border-zinc-200 bg-zinc-50" x-data="{ showBankDetails: false, copied: false }">
                                <button type="button" @click="showBankDetails = ! showBankDetails" class="flex w-full items-center justify-between gap-2 p-3 text-left">
                                    <span class="flex items-center gap-2 text-xs font-medium text-zinc-700">
                                        <flux:icon.information-circle class="size-4 shrink-0 text-zinc-400" />
                                        {{ __('Prefer to pay by transfer?') }}
                                    </span>
                                    <flux:icon.chevron-down class="size-4 shrink-0 text-zinc-400 transition-transform" x-bind:class="showBankDetails ? '-rotate-180' : ''" />
                                </button>

                                <div x-show="showBankDetails" x-collapse x-cloak class="px-3 pb-3">
                                    <dl class="space-y-1 text-xs text-zinc-600">
                                        @if (filled($bankTransferFallback['bank_name'] ?? null))
                                            <div class="flex justify-between gap-3"><dt>{{ __('Bank') }}</dt><dd class="font-medium text-zinc-950">{{ $bankTransferFallback['bank_name'] }}</dd></div>
                                        @endif
                                        @if (filled($bankTransferFallback['account_name'] ?? null))
                                            <div class="flex justify-between gap-3"><dt>{{ __('Account name') }}</dt><dd class="font-medium text-zinc-950">{{ $bankTransferFallback['account_name'] }}</dd></div>
                                        @endif
                                        <div class="flex items-center justify-between gap-3">
                                            <dt>{{ __('Account number') }}</dt>
                                            <dd class="flex items-center gap-2">
                                                <span class="font-mono font-medium text-zinc-950">{{ $bankTransferFallback['account_number'] }}</span>
                                                <button
                                                    type="button"
                                                    class="flex shrink-0 items-center gap-1 rounded-md border border-zinc-300 bg-white px-1.5 py-0.5 text-[11px] font-medium text-zinc-600"
                                                    @click="copied = await window.copyText(@js($bankTransferFallback['account_number'])); setTimeout(() => copied = false, 1800)"
                                                >
                                                    <flux:icon.clipboard x-show="! copied" class="size-3" />
                                                    <span x-show="! copied">{{ __('Copy') }}</span>
                                                    <span x-cloak x-show="copied">{{ __('Copied') }}</span>
                                                </button>
                                            </dd>
                                        </div>
                                    </dl>
                                    <p class="mt-2 text-xs leading-5 text-zinc-500">
                                        {{ filled($bankTransferFallback['instructions'] ?? null) ? $bankTransferFallback['instructions'] : 'Send to this account, then message us your reference'.($shop->contactPhone() ? ' at '.$shop->contactPhone() : '').' for a voucher code.' }}
                                    </p>
                                </div>
                            </div>
                        @endif
                    </div>
                </flux:accordion.item>
