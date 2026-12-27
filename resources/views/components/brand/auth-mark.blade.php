{{-- Logo + name for sign-in pages; links back to the home page (2026-12-27). --}}
<a href="{{ route('home') }}" {{ $attributes->class('mb-6 flex w-fit items-center gap-2.5') }}>
    <x-brand.symbol class="h-9 w-9 shrink-0" />
    <x-brand.wordmark class="text-lg tracking-[0.08em]" />
</a>
