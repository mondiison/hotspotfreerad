{{--
    2026-12-14, direct request: when a tenant has online payments switched
    off, customers get "call/message/whatsapp icons to request for the
    code" instead of (or alongside) a bare phone-number link. Renders
    nothing at all if $phone is blank, matching this app's own "never show
    a broken/empty affordance" habit elsewhere.

    tel:/sms: links use the raw, as-saved $phone string -- phone dialers
    and SMS apps tolerate almost any format. The WhatsApp link needs the
    full international form without a leading '+'/'0' (the same
    234+10-digits convention CustomerContactDirectoryService's own wa.me
    links already use), so it's only rendered once
    App\Rules\NigerianPhoneNumber::normalize() confirms $phone is a
    genuinely valid 11-digit Nigerian number -- a malformed saved number
    still gets a working call/SMS icon, it just never risks a broken wa.me
    link.
--}}
@props(['phone'])

@php
    $normalized = $phone ? \App\Rules\NigerianPhoneNumber::normalize($phone) : null;
    $isValidNigerianNumber = $normalized && preg_match('/^0\d{10}$/', $normalized);
@endphp

@if ($phone)
    <div class="flex items-center gap-3">
        <a
            href="tel:{{ $phone }}"
            aria-label="Call {{ $phone }}"
            title="Call {{ $phone }}"
            class="flex h-9 w-9 items-center justify-center rounded-full border border-zinc-200 text-zinc-600 transition hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-300 dark:hover:bg-zinc-800"
        >
            <flux:icon.phone variant="solid" class="size-4" />
        </a>
        <a
            href="sms:{{ $phone }}"
            aria-label="Message {{ $phone }}"
            title="Message {{ $phone }}"
            class="flex h-9 w-9 items-center justify-center rounded-full border border-zinc-200 text-zinc-600 transition hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-300 dark:hover:bg-zinc-800"
        >
            <flux:icon.chat-bubble-left-right variant="solid" class="size-4" />
        </a>
        @if ($isValidNigerianNumber)
            <a
                href="https://wa.me/234{{ substr($normalized, 1) }}"
                target="_blank"
                rel="noopener"
                aria-label="WhatsApp {{ $phone }}"
                title="WhatsApp {{ $phone }}"
                class="flex h-9 w-9 items-center justify-center rounded-full border border-zinc-200 text-[#25D366] transition hover:bg-zinc-50 dark:border-zinc-700 dark:hover:bg-zinc-800"
            >
                <svg viewBox="0 0 24 24" fill="currentColor" class="size-4" aria-hidden="true">
                    <path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.149-.15.371-.372.52-.57.149-.198.198-.347.297-.57.099-.198.05-.372-.025-.57-.075-.198-.669-1.611-.916-2.206-.248-.57-.47-.495-.669-.47-.198.024-.397.024-.595.024-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.057 3.148 5.045 4.289 2.988 1.14 2.988.76 3.531.709.543-.05 1.758-.718 2.006-1.414.248-.695.248-1.29.173-1.414-.074-.124-.272-.198-.57-.347z" />
                    <path d="M12.04 2.004c-5.53 0-10.01 4.48-10.01 10.01 0 1.773.465 3.44 1.277 4.887l-1.357 4.945 5.06-1.327a9.96 9.96 0 0 0 5.03 1.355h.004c5.53 0 10.01-4.48 10.01-10.01s-4.484-10.86-10.014-10.86zm-.005 18.165h-.003a8.14 8.14 0 0 1-4.147-1.137l-.297-.177-3.005.788.802-2.93-.194-.303a8.13 8.13 0 0 1-1.247-4.396c0-4.5 3.662-8.162 8.167-8.162 2.18 0 4.23.85 5.77 2.392a8.106 8.106 0 0 1 2.39 5.776c0 4.5-3.665 8.149-8.236 8.149z" />
                </svg>
            </a>
        @endif
    </div>
@endif
