{{--
    Call / SMS / WhatsApp icons for a shop's contact number (2026-12-14).
    Renders nothing when $phone is blank. Any country (2027-01-01): $region
    is the tenant's country, used to read a local-format number. The
    WhatsApp icon only shows when the number can be turned into a proper
    international one, so it never produces a broken wa.me link.
--}}
@props(['phone', 'region' => null])

@if ($phone)
    @php
        $tel = \App\Support\PhoneNumbers::telHref($phone, $region) ?? 'tel:'.$phone;
        $sms = 'sms:'.(\App\Support\PhoneNumbers::normalize($phone, $region) ?? $phone);
        $whatsapp = \App\Support\PhoneNumbers::whatsappUrl($phone, $region);
        $shown = \App\Support\PhoneNumbers::display($phone, $region);
    @endphp
    <div class="flex items-center gap-3">
        <a
            href="{{ $tel }}"
            aria-label="Call {{ $shown }}"
            title="Call {{ $shown }}"
            class="flex h-9 w-9 items-center justify-center rounded-full border border-zinc-200 text-zinc-600 transition hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-300 dark:hover:bg-zinc-800"
        >
            <flux:icon.phone variant="solid" class="size-4" />
        </a>
        <a
            href="{{ $sms }}"
            aria-label="Message {{ $shown }}"
            title="Message {{ $shown }}"
            class="flex h-9 w-9 items-center justify-center rounded-full border border-zinc-200 text-zinc-600 transition hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-300 dark:hover:bg-zinc-800"
        >
            <flux:icon.chat-bubble-left-right variant="solid" class="size-4" />
        </a>
        @if ($whatsapp)
            <a
                href="{{ $whatsapp }}"
                target="_blank"
                rel="noopener"
                aria-label="WhatsApp {{ $shown }}"
                title="WhatsApp {{ $shown }}"
                class="flex h-9 w-9 items-center justify-center rounded-full border border-zinc-200 text-[#25D366] transition hover:bg-zinc-50 dark:border-zinc-700 dark:hover:bg-zinc-800"
            >
                <x-icons.whatsapp class="size-4" />
            </a>
        @endif
    </div>
@endif
