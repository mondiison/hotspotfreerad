@props(['title' => null, 'heading' => null, 'subheading' => null])
{{--
    Web redesign (2026-12-26): picks the frame per user. "Try the new look"
    on (users.new_ui) renders the mobile-style app shell; off renders the
    classic frame. Pages never need to know which one they're in.
--}}
@if (auth()->user()?->new_ui)
    <x-layouts.app-shell :title="$title" :heading="$heading" :subheading="$subheading">
        @isset($action)
            <x-slot:action>{{ $action }}</x-slot:action>
        @endisset
        {{ $slot }}
    </x-layouts.app-shell>
@else
    <x-layouts.admin-classic :title="$title" :heading="$heading" :subheading="$subheading">
        @isset($action)
            <x-slot:action>{{ $action }}</x-slot:action>
        @endisset
        {{ $slot }}
    </x-layouts.admin-classic>
@endif
