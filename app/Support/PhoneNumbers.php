<?php

namespace App\Support;

use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumber;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberType;
use libphonenumber\PhoneNumberUtil;

/**
 * Phone numbers for any country (2027-01-01, international step 2b),
 * using Google's libphonenumber.
 *
 * Numbers are stored in E.164 ("+2348012345678") so the same person is one
 * number everywhere (dedup, WhatsApp, search). People can still type the
 * local way ("0801 234 5678"): the tenant's country is used as the default
 * region, and a number starting with "+" works from any country.
 *
 * Numbers saved before this change were Nigerian local numbers
 * ("08012345678"); every helper here still understands them, because the
 * region falls back to Nigeria when none is given.
 */
class PhoneNumbers
{
    public const FALLBACK_REGION = 'NG';

    /** E.164 ("+2348012345678"), or null when it isn't a possible number. */
    public static function normalize(?string $input, ?string $region = null): ?string
    {
        $number = self::parse($input, $region);

        return $number ? PhoneNumberUtil::getInstance()->format($number, PhoneNumberFormat::E164) : null;
    }

    public static function isValid(?string $input, ?string $region = null): bool
    {
        return self::parse($input, $region) !== null;
    }

    /**
     * For showing: national format for a number from the tenant's own
     * country ("0801 234 5678"), international otherwise. Unparseable
     * values are shown as stored.
     */
    public static function display(?string $stored, ?string $region = null): string
    {
        if (blank($stored)) {
            return '';
        }

        $number = self::parse($stored, $region);
        if (! $number) {
            return (string) $stored;
        }

        $util = PhoneNumberUtil::getInstance();
        $sameCountry = $util->getRegionCodeForNumber($number) === self::region($region);

        return $util->format($number, $sameCountry ? PhoneNumberFormat::NATIONAL : PhoneNumberFormat::INTERNATIONAL);
    }

    /** Digits for wa.me links ("2348012345678"), or null. */
    public static function whatsappDigits(?string $stored, ?string $region = null): ?string
    {
        $e164 = self::normalize($stored, $region);

        return $e164 ? ltrim($e164, '+') : null;
    }

    public static function whatsappUrl(?string $stored, ?string $region = null, ?string $message = null): ?string
    {
        $digits = self::whatsappDigits($stored, $region);
        if (! $digits) {
            return null;
        }

        return 'https://wa.me/'.$digits.(filled($message) ? '?text='.rawurlencode($message) : '');
    }

    /** "tel:" link target in international form. */
    public static function telHref(?string $stored, ?string $region = null): ?string
    {
        $e164 = self::normalize($stored, $region);

        return $e164 ? 'tel:'.$e164 : null;
    }

    /**
     * [country calling code, national number] for gateways that want them
     * separately (Flutterwave: "234", "8012345678"). A blank or unparseable
     * number falls back to the region's own code plus its example mobile
     * number, since some checkouts refuse a missing phone.
     *
     * @return array{0: string, 1: string}
     */
    public static function parts(?string $input, ?string $region = null): array
    {
        $util = PhoneNumberUtil::getInstance();
        $number = self::parse($input, $region);

        if ($number) {
            return [(string) $number->getCountryCode(), $util->getNationalSignificantNumber($number)];
        }

        $region = self::region($region);
        $example = $util->getExampleNumberForType($region, PhoneNumberType::MOBILE);

        return [
            (string) $util->getCountryCodeForRegion($region),
            $example ? $util->getNationalSignificantNumber($example) : '8000000000',
        ];
    }

    /** A local-looking example for placeholders ("0802 123 4567" for NG). */
    public static function example(?string $region = null): string
    {
        $util = PhoneNumberUtil::getInstance();
        $example = $util->getExampleNumberForType(self::region($region), PhoneNumberType::MOBILE);

        return $example ? $util->format($example, PhoneNumberFormat::NATIONAL) : '+1 555 123 4567';
    }

    private static function parse(?string $input, ?string $region): ?PhoneNumber
    {
        $input = trim((string) $input);
        if ($input === '') {
            return null;
        }

        // "00" international prefix and bare country-code digits ("2348...")
        // are common ways to type an international number.
        if (str_starts_with($input, '00')) {
            $input = '+'.substr($input, 2);
        }

        $util = PhoneNumberUtil::getInstance();

        try {
            $number = $util->parse($input, self::region($region));
        } catch (NumberParseException) {
            return null;
        }

        if ($util->isPossibleNumber($number)) {
            return $number;
        }

        // "2348012345678" typed without the "+": try it as international.
        if (! str_starts_with($input, '+') && ctype_digit(preg_replace('/\D+/', '', $input))) {
            try {
                $international = $util->parse('+'.preg_replace('/\D+/', '', $input), null);

                return $util->isPossibleNumber($international) ? $international : null;
            } catch (NumberParseException) {
                return null;
            }
        }

        return null;
    }

    private static function region(?string $region): string
    {
        $region = strtoupper((string) $region);

        return Countries::exists($region) ? $region : self::FALLBACK_REGION;
    }
}
