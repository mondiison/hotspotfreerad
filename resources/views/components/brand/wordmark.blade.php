@props([])
{{--
    MMS Radius wordmark (2026-12-27): first part bold, the rest regular, like
    the logo lockup. Works whether APP_NAME is "MMS Radius" or "MMSRadius".
--}}
@php
    $name = trim((string) config('app.name', 'MMS Radius'));
    if (str_contains($name, ' ')) {
        [$first, $rest] = [\Illuminate\Support\Str::before($name, ' '), \Illuminate\Support\Str::after($name, ' ')];
    } elseif (preg_match('/^([A-Z]{2,})([A-Z][a-z].*)$/', $name, $m)) {
        [$first, $rest] = [$m[1], $m[2]];
    } else {
        [$first, $rest] = [$name, ''];
    }
@endphp
<span {{ $attributes }}><span class="font-bold">{{ $first }}</span>@if ($rest !== '') <span class="font-normal">{{ $rest }}</span>@endif</span>
