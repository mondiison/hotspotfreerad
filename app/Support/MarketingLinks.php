<?php

namespace App\Support;

/**
 * Public contact and download links (2026-12-27), shared by the landing
 * page and the site footer every layout uses. All read config/marketing.php.
 */
class MarketingLinks
{
    /** WhatsApp chat link with a ready-made first message; null when no number is set. */
    public static function whatsappUrl(): ?string
    {
        $number = self::whatsappNumber();
        if ($number === '') {
            return null;
        }
        $message = trim((string) config('marketing.whatsapp_message'));

        return 'https://wa.me/'.$number.($message !== '' ? '?text='.rawurlencode($message) : '');
    }

    public static function whatsappNumber(): string
    {
        return (string) preg_replace('/\D/', '', (string) config('marketing.whatsapp_number'));
    }

    /** Email link with a subject and a short template body. */
    public static function mailtoUrl(): string
    {
        $query = http_build_query(array_filter([
            'subject' => config('marketing.email_subject'),
            'body' => config('marketing.email_body'),
        ]), '', '&', PHP_QUERY_RFC3986);

        return 'mailto:'.config('mail.from.address').($query !== '' ? '?'.$query : '');
    }

    /**
     * The app download link. A direct .apk link gets the current app version
     * added (?v=1.1.11), so each release is a new URL and Cloudflare can't
     * keep serving the previous build from its cache (2027-01-02).
     */
    public static function appDownloadUrl(): ?string
    {
        $url = (string) config('marketing.app_download_url');
        if ($url === '') {
            return null;
        }

        $version = self::appVersion();
        $path = (string) parse_url($url, PHP_URL_PATH);
        if ($version === null || ! str_ends_with(strtolower($path), '.apk') || str_contains($url, 'v=')) {
            return $url;
        }

        return $url.(str_contains($url, '?') ? '&' : '?').'v='.rawurlencode($version);
    }

    /** MARKETING_APP_VERSION if set, else the version in mobile/pubspec.yaml (without the build number). */
    public static function appVersion(): ?string
    {
        $configured = trim((string) config('marketing.app_version'));
        if ($configured !== '') {
            return $configured;
        }

        return once(function (): ?string {
            $pubspec = base_path('mobile/pubspec.yaml');
            if (! is_file($pubspec)) {
                return null;
            }

            return preg_match('/^version:\s*([0-9][0-9A-Za-z.\-]*)/m', (string) file_get_contents($pubspec), $match)
                ? $match[1]
                : null;
        });
    }
}
