<x-layouts.client title="{{ __('More') }}">
    @php
        // Web redesign (2026-12-26): the Client's More tab.
        $links = [
            ['label' => __('Reports'), 'route' => 'client.reports.index', 'icon' => 'chart-bar'],
            ['label' => __('Branding'), 'route' => 'client.branding.index', 'icon' => 'paint-brush'],
            ['label' => __('Billing'), 'route' => 'client.billing.index', 'icon' => 'credit-card'],
            ['label' => __('Support'), 'route' => 'client.support.index', 'icon' => 'lifebuoy'],
        ];
    @endphp
    <div class="mx-auto max-w-2xl space-y-6">
        <section>
            <h2 class="px-2 text-xs font-semibold uppercase tracking-wide text-zinc-500">{{ auth()->user()->client?->name }}</h2>
            <div class="mt-2 divide-y divide-zinc-100 overflow-hidden rounded-2xl bg-white ring-1 ring-zinc-200/70 dark:divide-zinc-800 dark:bg-zinc-900 dark:ring-zinc-800">
                @foreach ($links as $link)
                    <a href="{{ route($link['route']) }}" wire:navigate class="flex items-center gap-3 px-4 py-3 hover:bg-zinc-50 dark:hover:bg-zinc-800/60">
                        <span class="grid size-9 shrink-0 place-items-center rounded-full" style="background: color-mix(in oklab, var(--brand) 12%, transparent); color: var(--brand-ink);">
                            <x-dynamic-component :component="'flux::icon.'.$link['icon']" variant="mini" />
                        </span>
                        <span class="flex-1 font-medium">{{ __($link['label']) }}</span>
                        <flux:icon.chevron-right variant="mini" class="text-zinc-400" />
                    </a>
                @endforeach
            </div>
        </section>
    </div>
</x-layouts.client>
