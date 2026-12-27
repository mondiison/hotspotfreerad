@props([
    'name',
    'label',
    'type' => 'text',
    'value' => null,
])
{{-- Sign-in form field (2026-12-27). Passwords get a show/hide button. --}}
@php
    $isPassword = $type === 'password';
    $hasError = $errors->has($name);
@endphp
<div @if ($isPassword) x-data="{ show: false }" @endif>
    <div class="mb-1.5 flex items-center justify-between gap-3">
        <label for="field-{{ $name }}" class="text-sm font-medium">{{ $label }}</label>
        {{ $aside ?? '' }}
    </div>
    <div class="relative">
        <input
            id="field-{{ $name }}"
            name="{{ $name }}"
            @if ($isPassword) x-bind:type="show ? 'text' : 'password'" type="password" @else type="{{ $type }}" @endif
            @if (! $isPassword && $value !== null) value="{{ $value }}" @endif
            @if ($hasError) aria-invalid="true" @endif
            {{ $attributes->class(['auth-input', 'pr-11' => $isPassword, 'has-error' => $hasError]) }}
        >
        @if ($isPassword)
            <button type="button" x-on:click="show = ! show" class="absolute inset-y-0 right-0 grid w-11 place-items-center text-zinc-400 hover:text-zinc-700 dark:hover:text-zinc-200" x-bind:aria-label="show ? 'Hide password' : 'Show password'">
                <flux:icon name="eye" class="size-5" x-show="! show" />
                <flux:icon name="eye-slash" class="size-5" x-show="show" x-cloak />
            </button>
        @endif
    </div>
</div>
