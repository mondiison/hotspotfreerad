@props(['variant' => 'auto'])
{{--
    MMS Radius symbol (2026-12-26). variant: 'auto' (colour on light,
    on-dark in dark mode), 'on-dark' (always on a dark ground) or 'white'
    (on a coloured ground, e.g. the tenant's brand colour).
--}}
@php
    $alt = config('app.name');
@endphp
@if ($variant === 'auto')
    <img src="{{ asset('brand/mms-radius-symbol.svg') }}" alt="{{ $alt }}" {{ $attributes->class('dark:hidden') }}>
    <img src="{{ asset('brand/mms-radius-symbol-on-dark.svg') }}" alt="{{ $alt }}" {{ $attributes->class('hidden dark:block') }}>
@else
    <img src="{{ asset($variant === 'white' ? 'brand/mms-radius-symbol-white.svg' : 'brand/mms-radius-symbol-on-dark.svg') }}" alt="{{ $alt }}" {{ $attributes }}>
@endif
