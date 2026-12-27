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

    public static function appDownloadUrl(): ?string
    {
        return config('marketing.app_download_url') ?: null;
    }
}
