<div class="mx-auto max-w-4xl space-y-6">
    @php
        $selectedCategories = array_flip($categories);
        $categoryIcons = ['betting' => 'trophy', 'social' => 'chat-bubble-left-right', 'streaming' => 'play-circle', 'downloads' => 'arrow-down-tray'];
    @endphp

    @if ($shops->count() > 1)
        <flux:select wire:model.live="shopId" label="{{ __('Shop') }}" class="max-w-sm">
            @foreach ($shops as $shopOption)
                <flux:select.option value="{{ $shopOption->id }}">{{ $shopOption->name }}</flux:select.option>
            @endforeach
        </flux:select>
    @endif

    @if ($shops->isEmpty())
        <flux:callout icon="information-circle">{{ __('Add a shop first, then come back to choose what to block.') }}</flux:callout>
    @else
        @unless ($allowed)
            <flux:callout variant="warning" icon="exclamation-triangle">
                {{ __('Your plan doesn\'t include the content filter. You can still turn everything off, but upgrade to block websites.') }}
            </flux:callout>
        @endunless

        {{-- 1. Protection --}}
        <section class="rounded-2xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
            <h2 class="text-base font-semibold">{{ __('Protection') }}</h2>
            <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('One switch each. Thousands of sites are kept up to date for you.') }}</p>

            <div class="mt-4 space-y-3">
                <label class="flex cursor-pointer items-start gap-4 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700 {{ $blockAdult ? 'bg-zinc-50 dark:bg-zinc-800' : '' }}">
                    <span class="flex size-10 shrink-0 items-center justify-center rounded-full bg-rose-50 text-rose-600 dark:bg-rose-950 dark:text-rose-300">
                        <flux:icon icon="no-symbol" variant="mini" />
                    </span>
                    <span class="min-w-0 flex-1">
                        <span class="block font-medium">{{ __('Block adult content') }}</span>
                        <span class="block text-sm text-zinc-500 dark:text-zinc-400">{{ __('Pornography and other adult sites. Also blocks malware and scams.') }}</span>
                    </span>
                    <flux:switch wire:model.live="blockAdult" />
                </label>

                {{-- 2026-12-27: the adult filter always blocks malware too, so
                     instead of a locked switch, say so plainly. --}}
                @if ($blockAdult)
                    <div class="flex items-start gap-4 rounded-xl border border-emerald-200 bg-emerald-50 p-4 dark:border-emerald-900 dark:bg-emerald-950/40">
                        <span class="flex size-10 shrink-0 items-center justify-center rounded-full bg-emerald-100 text-emerald-700 dark:bg-emerald-900 dark:text-emerald-300">
                            <flux:icon icon="check-circle" variant="mini" />
                        </span>
                        <span class="min-w-0 flex-1">
                            <span class="block font-medium">{{ __('Malware & scam sites are blocked too') }}</span>
                            <span class="block text-sm text-zinc-600 dark:text-zinc-400">{{ __('Included with adult blocking. Turn adult blocking off to choose this separately.') }}</span>
                        </span>
                    </div>
                @else
                    <label class="flex cursor-pointer items-start gap-4 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700 {{ $blockMalware ? 'bg-zinc-50 dark:bg-zinc-800' : '' }}">
                        <span class="flex size-10 shrink-0 items-center justify-center rounded-full bg-amber-50 text-amber-600 dark:bg-amber-950 dark:text-amber-300">
                            <flux:icon icon="bug-ant" variant="mini" />
                        </span>
                        <span class="min-w-0 flex-1">
                            <span class="block font-medium">{{ __('Block malware & scam sites') }}</span>
                            <span class="block text-sm text-zinc-500 dark:text-zinc-400">{{ __('Phishing, fake login pages and sites that spread viruses.') }}</span>
                        </span>
                        <flux:switch wire:model.live="blockMalware" />
                    </label>
                @endif
            </div>
        </section>

        {{-- 2. Categories --}}
        <section class="rounded-2xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
            <h2 class="text-base font-semibold">{{ __('Block a category') }}</h2>
            <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Tap to turn a whole group of sites on or off.') }}</p>

            <div class="mt-4 grid gap-3 sm:grid-cols-2">
                @foreach ($catalog as $key => $category)
                    <button type="button" wire:click="toggleCategory('{{ $key }}')" aria-pressed="{{ isset($selectedCategories[$key]) ? 'true' : 'false' }}"
                        class="flex items-start gap-3 rounded-xl border p-4 text-left transition {{ isset($selectedCategories[$key]) ? 'border-zinc-900 bg-zinc-900 text-white dark:border-zinc-100 dark:bg-zinc-100 dark:text-zinc-900' : 'border-zinc-200 hover:border-zinc-400 dark:border-zinc-700' }}">
                        <flux:icon :icon="$categoryIcons[$key] ?? 'globe-alt'" variant="mini" class="mt-0.5 shrink-0" />
                        <span class="min-w-0 flex-1">
                            <span class="block font-medium">{{ $category['label'] }}</span>
                            <span class="block text-sm opacity-75">{{ $category['description'] }}</span>
                            <span class="mt-1 block text-xs opacity-60">{{ count($category['domains']) }} sites</span>
                        </span>
                        <span class="text-xs font-semibold">{{ isset($selectedCategories[$key]) ? 'Blocked' : 'Off' }}</span>
                    </button>
                @endforeach
            </div>
        </section>

        {{-- 3. Own list --}}
        <section class="rounded-2xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
            <div class="flex items-baseline justify-between gap-3">
                <h2 class="text-base font-semibold">{{ __('Your blocked websites') }}</h2>
                <span class="text-xs text-zinc-500">{{ count($domains) }} / {{ $maxDomains }}</span>
            </div>
            <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Type an address like') }} <span class="font-mono">{{ __('example.com') }}</span>{{ __('. Its pages and subdomains are blocked too. You can paste several at once.') }}</p>

            <form wire:submit="addDomains" class="mt-4 flex gap-2">
                <div class="min-w-0 flex-1">
                    <flux:input wire:model="newDomain" placeholder="{{ __('example.com') }}" autocomplete="off" />
                </div>
                <flux:button type="submit" icon="plus">{{ __('Add') }}</flux:button>
            </form>
            <flux:error name="newDomain" />
            <flux:error name="domains" />

            @if ($domains === [])
                <p class="mt-4 rounded-xl border border-dashed border-zinc-300 p-4 text-center text-sm text-zinc-500 dark:border-zinc-700">{{ __('No websites added yet.') }}</p>
            @else
                <div class="mt-4 flex flex-wrap gap-2">
                    @foreach ($domains as $domain)
                        <span wire:key="domain-{{ $domain }}" class="inline-flex items-center gap-1 rounded-full bg-zinc-100 py-1 pl-3 pr-1 text-sm dark:bg-zinc-800">
                            <span class="font-mono">{{ $domain }}</span>
                            <button type="button" wire:click="removeDomain('{{ $domain }}')" class="rounded-full p-1 hover:bg-zinc-200 dark:hover:bg-zinc-700" aria-label="Unblock {{ $domain }}">
                                <flux:icon icon="x-mark" variant="micro" />
                            </button>
                        </span>
                    @endforeach
                </div>
            @endif
        </section>

        {{-- Routers --}}
        <section class="rounded-2xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
            <h2 class="text-base font-semibold">{{ __('Routers') }}</h2>
            @if ($routers === [])
                <p class="mt-2 text-sm text-zinc-500">{{ __('This shop has no routers yet. Settings apply as soon as one is added.') }}</p>
            @else
                <ul class="mt-3 divide-y divide-zinc-100 dark:divide-zinc-800">
                    @foreach ($routers as $router)
                        <li class="flex items-center justify-between gap-3 py-2 text-sm">
                            <span class="flex items-center gap-2"><flux:icon icon="signal" variant="mini" class="text-zinc-400" /> {{ $router['name'] }}</span>
                            @if ($router['status'] === 'applied')
                                <flux:badge color="green" icon="check-circle" size="sm">{{ __('Up to date') }}</flux:badge>
                            @elseif ($router['status'] === 'failed')
                                <flux:badge color="amber" icon="exclamation-triangle" size="sm" :title="$router['error']">{{ __('Will retry: router not reachable') }}</flux:badge>
                            @else
                                <flux:badge color="zinc" icon="clock" size="sm">{{ __('Updating…') }}</flux:badge>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        <flux:callout icon="information-circle">
            {{ __('Blocking applies to everyone using this shop\'s routers (hotspot, staff and management Wi-Fi). Someone using a VPN can still get around it.') }}
        </flux:callout>

        <div class="sticky bottom-4 flex items-center justify-end gap-3 rounded-2xl border border-zinc-200 bg-white/90 p-3 backdrop-blur dark:border-zinc-700 dark:bg-zinc-900/90">
            @if ($savedMessage)
                <span class="text-sm text-green-700 dark:text-green-400">{{ $savedMessage }}</span>
            @endif
            <flux:button wire:click="save" variant="primary">{{ __('Save changes') }}</flux:button>
        </div>
    @endif
</div>
