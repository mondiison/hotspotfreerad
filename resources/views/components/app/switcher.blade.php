@props(['items' => []])
{{--
    Web redesign (2026-12-26): the mobile app's segmented control (e.g.
    Vouchers | Plans). Renders only in the new look; each item is
    [label, route, active-pattern] and is hidden if the user can't open it.
--}}
@php
    $user = auth()->user();
    $visible = collect($items)->filter(fn (array $item): bool => $user->isClient() || $user->canAccessRoute($item[1]));
@endphp
@if ($user?->new_ui && $visible->count() > 1)
    <nav class="mb-5 inline-flex rounded-full bg-zinc-200/70 p-1 dark:bg-zinc-800" aria-label="{{ __('Section') }}">
        @foreach ($visible as [$label, $route, $pattern])
            @php
                $active = request()->routeIs($pattern);
            @endphp
            <a href="{{ route($route) }}" wire:navigate
                class="rounded-full px-4 py-1.5 text-sm font-semibold transition {{ $active ? 'bg-white shadow-sm dark:bg-zinc-950' : 'text-zinc-500 hover:text-zinc-900 dark:text-zinc-400 dark:hover:text-zinc-100' }}"
                @if ($active) aria-current="page" style="color: var(--brand-ink)" @endif>
                {{ __($label) }}
            </a>
        @endforeach
    </nav>
@endif
