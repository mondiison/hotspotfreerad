<?php

namespace App\Support;

/**
 * "custom hotspot login screen, template builder... access to templates
 * should also be plan based, those with basic plan would help us advertise
 * the app at the footer of there hotspot landing page" (2026-12-12).
 *
 * Deliberately a "template gallery + config panel," not a freeform
 * drag-and-drop builder -- every template here is one known-good, fully
 * tested rendering of the exact same `hotspot.portal` view (same routes,
 * same Alpine state, same payment/voucher/trial forms), reskinned purely
 * via a small set of Tailwind class tokens (see portal.blade.php's own
 * $theme block) rather than a second, independently-duplicated page. The
 * captive portal has to keep working correctly with MikroTik's login-form
 * JS and variable substitution no matter what a tenant picks, which a true
 * freeform builder would risk breaking.
 */
class HotspotTemplateCatalog
{
    public const CLASSIC_DARK = 'classic_dark';

    public const BRIGHT_MINIMAL = 'bright_minimal';

    public const DEFAULT_KEY = self::CLASSIC_DARK;

    /**
     * @return array<string, array{label: string, description: string, is_premium: bool}>
     */
    public static function all(): array
    {
        return [
            self::CLASSIC_DARK => [
                'label' => 'Classic Dark',
                'description' => 'The original dark hotspot theme -- free on every plan.',
                'is_premium' => false,
            ],
            self::BRIGHT_MINIMAL => [
                'label' => 'Bright Minimal',
                'description' => 'A clean, light-themed layout for a more modern storefront look.',
                'is_premium' => true,
            ],
        ];
    }

    public static function isValidKey(string $key): bool
    {
        return array_key_exists($key, self::all());
    }

    public static function isPremium(string $key): bool
    {
        return (bool) (self::all()[$key]['is_premium'] ?? false);
    }

    public static function label(string $key): string
    {
        return self::all()[$key]['label'] ?? $key;
    }

    /**
     * Falls back to the free default for a key that's missing or no
     * longer premium-eligible for this tenant -- a real customer's
     * portal page must never fail to render just because a template was
     * removed from the catalog, or a tenant's plan was downgraded after
     * they picked a premium one.
     */
    public static function resolveForTenant(string $key, bool $tenantIsPremium): string
    {
        if (! self::isValidKey($key)) {
            return self::DEFAULT_KEY;
        }

        if (self::isPremium($key) && ! $tenantIsPremium) {
            return self::DEFAULT_KEY;
        }

        return $key;
    }
}
