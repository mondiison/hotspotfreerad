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
    // A YouTube watch/short link or any direct video URL.
    'video_url' => env('MARKETING_VIDEO_URL'),

    // Where the Android app can be downloaded (APK or Play Store link).
    'app_download_url' => env('MARKETING_APP_DOWNLOAD_URL'),

    // WhatsApp number for the floating chat button, international format
    // without "+" (e.g. 2348012345678).
    'whatsapp_number' => env('MARKETING_WHATSAPP_NUMBER'),
];
