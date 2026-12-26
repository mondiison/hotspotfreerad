<?php

namespace App\Support;

use App\Models\Shop;
use App\Services\MikroTikProvisioningService;

/**
 * Website blocking for a shop's routers (2026-12-26).
 *
 * How it works on the router: everyone on the hotspot already has their
 * DNS answered by the router (the hotspot redirects port 53 to it), so
 * - "Block adult content" / "Block malware & scams" switch the router's
 *   own upstream resolver to Cloudflare's family (1.1.1.3) or security
 *   (1.1.1.2) servers, which refuse to resolve those sites;
 * - categories and the shop's own list become `/ip dns static` entries of
 *   type NXDOMAIN with match-subdomain=yes, so "facebook.com" also blocks
 *   m.facebook.com and every other subdomain;
 * - DNS-over-TLS (port 853) from the hotspot is dropped so a phone can't
 *   quietly use its own resolver to get around this.
 * Because it's the router's DNS, it applies to every network on that router
 * (hotspot, staff, management), which the UI says plainly.
 *
 * Limitation, also stated in the UI: an app with its own built-in
 * DNS-over-HTTPS, or a VPN, can still get through. This is the standard
 * reach of DNS filtering, without intercepting HTTPS traffic.
 */
class ContentFilter
{
    public const COMMENT = 'mms-content-filter';

    public const MAX_DOMAINS = 500;

    /** Cloudflare's filtering resolvers; the default matches the setup script. */
    public const FAMILY_DNS = '1.1.1.3,1.0.0.3';

    public const SECURITY_DNS = '1.1.1.2,1.0.0.2';

    public const DEFAULT_DNS = '1.1.1.1,8.8.8.8';

    /**
     * Ready-made website groups a tenant switches on with one tap.
     *
     * @return array<string, array{label: string, description: string, domains: list<string>}>
     */
    public static function categories(): array
    {
        return [
            'betting' => [
                'label' => 'Betting & gambling',
                'description' => 'Sports betting and casino sites.',
                'domains' => ['bet9ja.com', 'sportybet.com', 'betking.com', 'nairabet.com', '1xbet.com', '1xbet.ng', 'msport.com', 'betway.com', 'betway.com.ng', 'bet365.com', 'merrybet.com', 'bangbet.com', '22bet.com', 'melbet.com', 'paripesa.com', 'betwinner.com', 'supabets.com'],
            ],
            'social' => [
                'label' => 'Social media',
                'description' => 'Facebook, Instagram, TikTok, Snapchat and X.',
                'domains' => ['facebook.com', 'fbcdn.net', 'messenger.com', 'instagram.com', 'cdninstagram.com', 'tiktok.com', 'tiktokcdn.com', 'tiktokv.com', 'byteoversea.com', 'snapchat.com', 'sc-cdn.net', 'x.com', 'twitter.com', 'twimg.com'],
            ],
            'streaming' => [
                'label' => 'Video streaming',
                'description' => 'YouTube, Netflix and similar. Saves a lot of data.',
                'domains' => ['youtube.com', 'youtu.be', 'googlevideo.com', 'ytimg.com', 'netflix.com', 'nflxvideo.net', 'nflximg.net', 'primevideo.com', 'aiv-cdn.net', 'showmax.com', 'twitch.tv', 'ttvnw.net'],
            ],
            'downloads' => [
                'label' => 'Torrents & file sharing',
                'description' => 'Torrent and bulk-download sites.',
                'domains' => ['thepiratebay.org', '1337x.to', 'yts.mx', 'rarbg.to', 'torrentgalaxy.to', 'nyaa.si', 'mega.nz', 'mediafire.com'],
            ],
        ];
    }

    /**
     * @return array{block_adult: bool, block_malware: bool, categories: list<string>, domains: list<string>}
     */
    public static function settingsFor(Shop $shop): array
    {
        $saved = is_array($shop->content_filter) ? $shop->content_filter : [];

        return [
            'block_adult' => (bool) ($saved['block_adult'] ?? false),
            'block_malware' => (bool) ($saved['block_malware'] ?? false),
            'categories' => array_values(array_intersect((array) ($saved['categories'] ?? []), array_keys(self::categories()))),
            'domains' => array_values(array_filter((array) ($saved['domains'] ?? []), 'is_string')),
        ];
    }

    /**
     * What the shop's routers should actually apply. Everything is off when
     * the tenant's plan doesn't include the feature, so a downgrade cleanly
     * unblocks rather than leaving old rules behind.
     *
     * @return array{active: bool, dns_servers: string, domains: list<string>}
     */
    public static function effective(?Shop $shop): array
    {
        $off = ['active' => false, 'dns_servers' => self::DEFAULT_DNS, 'domains' => []];
        if (! $shop || ! $shop->tenant || ! BillingPlanLimits::tenantSupportsFeature($shop->tenant, 'content_filter')) {
            return $off;
        }

        $settings = self::settingsFor($shop);
        $domains = collect($settings['categories'])
            ->flatMap(fn (string $key): array => self::categories()[$key]['domains'])
            ->merge($settings['domains'])
            ->map(fn (string $domain): ?string => self::normalizeDomain($domain))
            ->filter()
            ->reject(fn (string $domain): bool => self::isProtected($domain))
            ->unique()
            ->sort()
            ->values()
            ->take(self::MAX_DOMAINS)
            ->all();

        $dns = match (true) {
            $settings['block_adult'] => self::FAMILY_DNS,
            $settings['block_malware'] => self::SECURITY_DNS,
            default => self::DEFAULT_DNS,
        };

        return [
            'active' => $dns !== self::DEFAULT_DNS || $domains !== [],
            'dns_servers' => $dns,
            'domains' => $domains,
        ];
    }

    /**
     * Turn whatever a tenant typed ("https://www.Example.com/page") into a
     * bare domain ("example.com"), or null when it isn't one.
     */
    public static function normalizeDomain(string $input): ?string
    {
        $value = strtolower(trim($input));
        $value = preg_replace('#^[a-z]+://#', '', $value);
        $value = preg_replace('#[/?\#].*$#', '', (string) $value);
        $value = preg_replace('#:\d+$#', '', (string) $value);
        $value = preg_replace('#^(\*\.|www\.)#', '', (string) $value);
        $value = trim((string) $value, '.');

        if ($value === '' || strlen($value) > 253) {
            return null;
        }

        return preg_match('/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $value) === 1 ? $value : null;
    }

    /**
     * Sites customers need to sign in and pay. Blocking one of these (or a
     * parent domain of one) would lock everyone out of the hotspot.
     */
    public static function isProtected(string $domain): bool
    {
        $hosts = array_filter([
            parse_url(app(MikroTikProvisioningService::class)->portalUrl(), PHP_URL_HOST),
            parse_url((string) config('app.url'), PHP_URL_HOST),
            'wa.me',
            'whatsapp.com',
        ]);

        foreach ($hosts as $host) {
            $host = strtolower((string) $host);
            if ($host === $domain || str_ends_with($host, '.'.$domain)) {
                return true;
            }
        }

        return false;
    }
}
