@props([
    'title' => config('app.name'),
    'accent' => '#0f766e',
    'brandName' => null,
])
{{--
    Shared layout for the app's own emails (2026-12-27), matching the
    branded system-email theme. With no brandName it shows the MMS Radius
    logo; a tenant email passes its own company name and brand colour.
    Inline styles only, since many email apps strip <style> blocks.
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }}</title>
</head>
<body style="margin:0; padding:0; background-color:#f4f6f6; font-family: -apple-system, 'Segoe UI', Roboto, Arial, Helvetica, sans-serif;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#f4f6f6; padding:28px 12px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:520px;">
                    <tr>
                        <td align="center" style="padding:0 0 18px;">
                            @if ($brandName)
                                <span style="font-size:18px; font-weight:700; color:#18181b;">{{ $brandName }}</span>
                            @else
                                <a href="{{ config('app.url') }}" style="display:inline-block;">
                                    <img src="{{ asset('brand/mms-radius-horizontal-email-600.png') }}" width="220" alt="{{ config('app.name') }}" style="width:220px; max-width:100%; height:auto; border:0;">
                                </a>
                            @endif
                        </td>
                    </tr>
                    <tr>
                        <td style="background-color:#ffffff; border:1px solid #e4e4e7; border-top:4px solid {{ $accent }}; border-radius:14px; padding:28px 26px;">
                            {{ $slot }}
                        </td>
                    </tr>
                    <tr>
                        <td align="center" style="padding:18px 8px 0; font-size:12px; line-height:18px; color:#a1a1aa;">
                            @if ($brandName)
                                {{ __('Sent by :brand', ['brand' => $brandName]) }} &middot; {{ __('powered by') }} <a href="{{ config('app.url') }}" style="color:#a1a1aa;">{{ config('app.name') }}</a>
                            @else
                                &copy; {{ date('Y') }} {{ config('app.name') }}. {{ __('All rights reserved.') }}<br>
                                {{ __('Wi-Fi billing for MikroTik, run from your phone') }} &middot; <a href="{{ config('app.url') }}" style="color:#a1a1aa;">{{ parse_url(config('app.url'), PHP_URL_HOST) ?: config('app.url') }}</a>
                            @endif
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
