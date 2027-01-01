<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Regional platform pricing (2027-01-01, international step 4).
 *
 * Platform plans (tenants paying MMS Radius) can be priced per currency.
 * A visitor's currency comes from, in order: a `?currency=` choice (kept in
 * a cookie), the cookie, then Cloudflare's CF-IPCountry header (the site is
 * behind Cloudflare, which adds the visitor's country to every request).
 * Countries without their own price list see USD.
 */
class PricingRegions
{
    public const CURRENCIES = ['NGN', 'USD', 'KES', 'GHS', 'ZAR'];

    public const DEFAULT_CURRENCY = 'USD';

    public const COOKIE = 'pricing_currency';

    private const COUNTRY_CURRENCY = [
        'NG' => 'NGN',
        'KE' => 'KES',
        'GH' => 'GHS',
        'ZA' => 'ZAR',
    ];

    private const SYMBOLS = [
        'NGN' => '₦',
        'USD' => '$',
        'KES' => 'KSh ',
        'GHS' => 'GH₵',
        'ZAR' => 'R',
    ];

    private const NAMES = [
        'NGN' => 'Nigerian naira',
        'USD' => 'US dollar',
        'KES' => 'Kenyan shilling',
        'GHS' => 'Ghanaian cedi',
        'ZAR' => 'South African rand',
    ];

    public static function isSupported(?string $currency): bool
    {
        return in_array(strtoupper((string) $currency), self::CURRENCIES, true);
    }

    public static function currencyForCountry(?string $country): string
    {
        return self::COUNTRY_CURRENCY[strtoupper((string) $country)] ?? self::DEFAULT_CURRENCY;
    }

    /** The currency to show this visitor, or null to fall back to USD. */
    public static function fromRequest(Request $request): string
    {
        foreach ([$request->query('currency'), $request->cookie(self::COOKIE)] as $choice) {
            if (self::isSupported($choice)) {
                return strtoupper((string) $choice);
            }
        }

        return self::currencyForCountry($request->header('CF-IPCountry'));
    }

    public static function format(float $amount, string $currency): string
    {
        $currency = strtoupper($currency);
        $symbol = self::SYMBOLS[$currency] ?? $currency.' ';

        return $symbol.number_format($amount, $amount == floor($amount) ? 0 : 2);
    }

    public static function name(string $currency): string
    {
        return self::NAMES[strtoupper($currency)] ?? strtoupper($currency);
    }
}
