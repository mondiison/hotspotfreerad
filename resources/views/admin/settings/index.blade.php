<x-layouts.admin
    :title="auth()->user()->new_ui ? 'More' : 'Settings'"
    :heading="auth()->user()->new_ui ? 'More' : 'Settings'"
    :subheading="auth()->user()->new_ui ? null : 'Shops, network, billing, team, and platform tools live here -- day-to-day work stays on the main menu.'"
>
    @if (auth()->user()->new_ui)
        {{-- Web redesign (2026-12-26): the mobile app's More screen. --}}
        <div class="mx-auto max-w-2xl space-y-6">
            @foreach (\App\Support\AppShell::moreGroups(auth()->user()) as $group)
                <section>
                    <h2 class="px-2 text-xs font-semibold uppercase tracking-wide text-zinc-500 dark:text-zinc-400">{{ __($group['label']) }}</h2>
                    <div class="mt-2 divide-y divide-zinc-100 overflow-hidden rounded-2xl bg-white ring-1 ring-zinc-200/70 dark:divide-zinc-800 dark:bg-zinc-900 dark:ring-zinc-800">
                        @foreach ($group['links'] as $link)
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
            @endforeach
        </div>
    @else
        <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
            @foreach (\App\Support\NavGroups::visibleSettingsGroups(auth()->user()) as $group)
                <div class="rounded-lg border border-zinc-200 bg-white p-5 shadow-sm dark:border-zinc-700 dark:bg-zinc-900">
                    <h2 class="text-sm font-semibold tracking-wide text-zinc-500 uppercase dark:text-zinc-400">{{ __($group['label']) }}</h2>

                    <div class="mt-3 space-y-1">
                        @foreach ($group['links'] as $link)
                            <a
                                href="{{ route($link['route']) }}"
                                wire:navigate
                                class="flex items-center gap-3 rounded-md px-2 py-2 text-sm text-zinc-700 hover:bg-zinc-100 dark:text-zinc-300 dark:hover:bg-zinc-800"
                            >
                                <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-md bg-zinc-100 dark:bg-zinc-800">
                                    <x-dynamic-component :component="'flux::icon.'.$link['icon']" class="size-4" />
                                </span>
                                <span class="font-medium">{{ __($link['label']) }}</span>
                                <flux:icon.chevron-right class="ml-auto size-4 shrink-0 text-zinc-300 dark:text-zinc-600" />
                            </a>
                        @endforeach
                    </div>
                </div>
            @endforeach
        </div>
    @endif
</x-layouts.admin>
