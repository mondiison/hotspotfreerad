@props(['router'])

@php
    $isOnline = (bool) $router->is_online;
    $status = $router->detected_status ?? 'Monitoring unavailable';
    // Three-way, not just online/offline -- "Recently seen"/"Idle" are
    // genuinely different states from a hard "Online"/down read, and this
    // card shouldn't claim a stronger signal than RadiusAccountingStats
    // itself actually gives (see its own detected_status docblock).
    // 2026-12-27: Offline (three missed heartbeats) is red with a flat line;
    // "no data yet" stays grey so it isn't mistaken for a router that's down.
    $tone = match (true) {
        $status === 'Online' => 'online',
        $status === 'Offline' => 'offline',
        in_array($status, ['Recently seen', 'Idle / no recent sessions'], true) => 'idle',
        default => 'unknown',
    };
    $toneClasses = [
        'online' => ['text' => __('text-emerald-500 dark:text-emerald-400'), 'dot' => 'bg-emerald-500', 'badge' => __('bg-emerald-50 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-400')],
        'idle' => ['text' => __('text-amber-500 dark:text-amber-400'), 'dot' => 'bg-amber-500', 'badge' => __('bg-amber-50 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400')],
        'offline' => ['text' => __('text-red-500 dark:text-red-400'), 'dot' => 'bg-red-500', 'badge' => __('bg-red-50 text-red-700 dark:bg-red-900/30 dark:text-red-400')],
        'unknown' => ['text' => __('text-zinc-400 dark:text-zinc-500'), 'dot' => 'bg-zinc-400', 'badge' => __('bg-zinc-100 text-zinc-600 dark:bg-zinc-800 dark:text-zinc-400')],
    ][$tone];
@endphp

<section class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 shadow-sm">
    <div class="flex items-center justify-between gap-3">
        <h2 class="text-base font-semibold">{{ __('Router Health') }}</h2>
        <span class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-medium {{ $toneClasses['badge'] }}">
            <span class="relative flex size-2">
                <span @class(["absolute inline-flex h-full w-full rounded-full {$toneClasses['dot']}", 'animate-ping' => $tone === 'online'])></span>
                <span class="relative inline-flex size-2 rounded-full {{ $toneClasses['dot'] }}"></span>
            </span>
            {{ $status }}
        </span>
    </div>

    {{--
        2026-12-11, direct request: "a graphic look alike of router based on
        the model, showing heart beat of the router." Deliberately a
        generic, stylized device silhouette (rounded body + port notches),
        never a specific per-model photo -- this app has an established
        habit of avoiding a hardcoded router-model catalog (see
        StandaloneHotspotScriptGenerator's own capability-toggle reasoning
        elsewhere in this codebase), and the detected board name below the
        icon is what actually ties it to "this model" without needing one.
    --}}
    <div class="mt-4 flex items-center gap-4">
        <svg viewBox="0 0 64 40" class="h-12 w-20 shrink-0 {{ $toneClasses['text'] }}" fill="none" xmlns="http://www.w3.org/2000/svg">
            <rect x="2" y="8" width="60" height="24" rx="4" stroke="currentColor" stroke-width="2" />
            @foreach ([10, 18, 26, 34, 42, 50] as $x)
                <rect x="{{ $x }}" y="28" width="4" height="4" fill="currentColor" />
            @endforeach
            <circle cx="56" cy="14" r="2.5" fill="currentColor" />
        </svg>

        <div class="min-w-0">
            <p class="truncate font-medium">{{ $router->name }}</p>
            <p class="mt-0.5 text-sm text-zinc-500 dark:text-zinc-400">
                {{ $router->detected_board_name ?: 'Model not detected yet' }}
            </p>
        </div>
    </div>

    <div class="mt-4 overflow-hidden rounded-md bg-zinc-50 dark:bg-zinc-800/60">
        <svg viewBox="0 0 400 40" preserveAspectRatio="none" class="h-10 w-full {{ $toneClasses['text'] }}">
            <g class="{{ $tone === 'online' ? 'router-heartbeat-scroll' : '' }}">
                @for ($copy = 0; $copy < 3; $copy++)
                    <path
                        transform="translate({{ $copy * 200 }}, 0)"
                        d="{{ $tone === 'offline' ? 'M0,20 L200,20' : 'M0,20 L20,20 L25,10 L30,30 L35,20 L100,20 L120,20 L125,10 L130,30 L135,20 L200,20' }}"
                        stroke="currentColor"
                        stroke-width="2"
                        fill="none"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                        opacity="{{ in_array($tone, ['online', 'offline'], true) ? 1 : 0.4 }}"
                    />
                @endfor
            </g>
        </svg>
    </div>

    <dl class="mt-3 grid grid-cols-2 gap-3 text-xs text-zinc-500 dark:text-zinc-400">
        <div>
            <dt>{{ __('Last seen') }}</dt>
            <dd class="mt-0.5 font-medium text-zinc-900 dark:text-zinc-100">{{ $router->last_seen_at?->diffForHumans() ?? 'Never' }}</dd>
        </div>
        <div>
            <dt>{{ __('Heartbeat latency') }}</dt>
            <dd class="mt-0.5 font-medium text-zinc-900 dark:text-zinc-100">
                {{ $router->heartbeat_latency_ms !== null ? $router->heartbeat_latency_ms.' ms' : 'N/A' }}
            </dd>
        </div>
    </dl>
</section>

<style>
    /* Scrolls the 3-copy, 200-wide-unit path two units to the left on an
       infinite loop -- a seamless-looking continuous ECG trace using a
       plain CSS transform, not a JS animation library. Paused (not just
       hidden) for "idle"/"offline" above via the tone check that only
       ever adds this class when tone === 'online'. */
    @keyframes router-heartbeat-scroll {
        from { transform: translateX(0); }
        to { transform: translateX(-200px); }
    }
    .router-heartbeat-scroll {
        animation: router-heartbeat-scroll 2.4s linear infinite;
    }
</style>
