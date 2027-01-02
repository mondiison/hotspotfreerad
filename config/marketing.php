<?php

/*
 * Public landing page settings (2026-12-18, Phase 2). Every item is
 * optional -- its section or button simply doesn't render when unset.
 *
 * App screenshots are read from public/images/showcase/*.{png,jpg,jpeg,webp}
 * (sorted by file name; the name, minus a leading "01-" style number, is
 * used as the caption), so they can be swapped without a code change.
 */
return [
    // Currency symbol for the made-up sample amounts in the landing page's
    // phone mock-ups (2027-01-01: the page is country-neutral, so "$" by
    // default; set e.g. "₦" or "KSh " for a local campaign).
    'sample_currency' => env('MARKETING_SAMPLE_CURRENCY', '$'),

    // A YouTube watch/short link or any direct video URL.
    'video_url' => env('MARKETING_VIDEO_URL'),

    // Where the Android app can be downloaded (APK or Play Store link).
    'app_download_url' => env('MARKETING_APP_DOWNLOAD_URL'),

    // Added to a direct .apk download link as ?v=... so each release gets a
    // fresh URL past Cloudflare's cache. Blank = read mobile/pubspec.yaml.
    'app_version' => env('MARKETING_APP_VERSION'),

    // WhatsApp number for the floating chat button, international format
    // without "+" (e.g. 2348012345678).
    'whatsapp_number' => env('MARKETING_WHATSAPP_NUMBER'),

    // Ready-made text when someone taps WhatsApp or email on the landing
    // page (2026-12-27). They can edit it before sending.
    'whatsapp_message' => env('MARKETING_WHATSAPP_MESSAGE', "Hi, I found MMS Radius and I'd like to know more about setting up Wi-Fi billing for my business."),
    'email_subject' => env('MARKETING_EMAIL_SUBJECT', 'Getting started with MMS Radius'),
    'email_body' => env('MARKETING_EMAIL_BODY', "Hi,

I'd like to know more about MMS Radius for my Wi-Fi business.

Business name:
Location:
Number of routers/sites:
Phone number:

Thanks."),
];
