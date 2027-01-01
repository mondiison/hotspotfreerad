@php
    $tenant = $subscriber->shop->tenant;
    $brandColor = $tenant->brand_color ?: '#0f766e';
    $isExpired = $stage === \App\Mail\PppoeExpiryReminderMail::STAGE_EXPIRED;
@endphp
{{-- Goes to the ISP's own customer, so it carries the tenant's name and colour (2026-12-27 layout). --}}
<x-email.layout :title="$subscriber->shop->name" :accent="$brandColor" :brand-name="$tenant->company_name">
    <h1 style="margin:0; font-size:20px; color:#18181b;">
        @if ($stage === \App\Mail\PppoeExpiryReminderMail::STAGE_THREE_DAY)
            {{ __('Your plan expires in 3 days') }}
        @elseif ($stage === \App\Mail\PppoeExpiryReminderMail::STAGE_ONE_DAY)
            {{ __('Your plan expires tomorrow') }}
        @else
            {{ __('Your plan has expired') }}
        @endif
    </h1>
    <p style="margin:12px 0 0; font-size:14px; line-height:22px; color:#52525b;">
        {{ $subscriber->full_name ? __('Hi :name,', ['name' => $subscriber->full_name]) : __('Hi,') }}
        {{ __('this is a reminder about your internet plan with :shop.', ['shop' => $subscriber->shop->name]) }}
        @if ($isExpired)
            {{ __('Your access has been switched off. Pay below to get back online right away.') }}
        @else
            {{ __('Pay below any time before it expires to keep your access running with no interruption.') }}
        @endif
    </p>

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin-top:20px; background-color:#f4f6f6; border-radius:12px;">
        <tr>
            <td style="padding:14px 16px 6px; font-size:13px; color:#71717a;">{{ __('Account') }}</td>
            <td style="padding:14px 16px 6px; font-size:13px; color:#18181b; text-align:right; font-family: monospace;">{{ $subscriber->username }}</td>
        </tr>
        <tr>
            <td style="padding:6px 16px; font-size:13px; color:#71717a;">{{ __('Plan') }}</td>
            <td style="padding:6px 16px; font-size:13px; color:#18181b; text-align:right;">{{ $subscriber->package->name }}</td>
        </tr>
        <tr>
            <td style="padding:6px 16px; font-size:13px; color:#71717a;">{{ $isExpired ? __('Expired') : __('Expires') }}</td>
            <td style="padding:6px 16px; font-size:13px; color:#18181b; text-align:right;">{{ $subscriber->expires_at?->displayTz(\App\Support\DisplayTime::forTenant($subscriber->shop?->tenant))->format('M j, Y g:i A') }}</td>
        </tr>
        <tr>
            <td style="padding:6px 16px 14px; font-size:13px; color:#71717a;">{{ __('Amount due') }}</td>
            <td style="padding:6px 16px 14px; font-size:16px; font-weight:700; color:#18181b; text-align:right;">{{ $subscriber->package->currency }} {{ number_format($subscriber->package->price, 2) }}</td>
        </tr>
    </table>

    <div style="text-align:center; padding-top:24px;">
        <a href="{{ $renewalUrl }}" style="display:inline-block; background-color:{{ $brandColor }}; color:#ffffff; text-decoration:none; font-size:15px; font-weight:700; padding:13px 30px; border-radius:10px;">
            {{ __('Pay and renew now') }}
        </a>
        <p style="margin:16px 0 0; font-size:12px; color:#a1a1aa; word-break:break-all;">{{ __('Or copy this link:') }}<br>{{ $renewalUrl }}</p>
    </div>

    @if ($subscriber->shop->contactPhone())
        <p style="margin:20px 0 0; font-size:12px; color:#a1a1aa; text-align:center;">
            {{ __('Having trouble? Call :phone.', ['phone' => $subscriber->shop->contactPhone()]) }}
        </p>
    @endif
</x-email.layout>
