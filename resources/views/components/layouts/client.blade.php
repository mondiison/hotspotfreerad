@props(['title' => 'Client'])
{{-- Web redesign (2026-12-26): same per-user switch as x-layouts.admin. --}}
@if (auth()->user()?->new_ui)
    <x-layouts.app-shell :title="$title" :heading="$title">{{ $slot }}</x-layouts.app-shell>
@else
    <x-layouts.client-classic :title="$title">{{ $slot }}</x-layouts.client-classic>
@endif
