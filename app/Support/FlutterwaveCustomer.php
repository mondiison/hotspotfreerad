<?php

namespace App\Support;

/**
 * The phone and address blocks Flutterwave's v4 orchestration API wants on a
 * customer (2027-01-01). These used to assume Nigeria ("234", "NG", Lagos),
 * which sent a Kenyan or Ghanaian tenant's customer to Flutterwave as a
 * Nigerian. Both now follow the tenant's country.
 */
class FlutterwaveCustomer
{
    /** @return array{country_code: string, number: string} */
    public static function phone(?string $phone, ?string $country): array
    {
        [$countryCode, $number] = PhoneNumbers::parts($phone, $country);

        return ['country_code' => $countryCode, 'number' => $number];
    }

    /**
     * A Nigerian tenant keeps the old Lagos/100001 defaults. Elsewhere a blank
     * city/state falls back to the country's name, and there is no made-up
     * postal code.
     */
    public static function address(?string $country, ?string $city, ?string $state, ?string $line1): array
    {
        $country = Countries::exists($country) ? strtoupper((string) $country) : 'NG';
        $fallback = $country === 'NG' ? 'Lagos' : (Countries::name($country) ?? $country);

        return array_filter([
            'country' => $country,
            'city' => filled($city) ? $city : $fallback,
            'state' => filled($state) ? $state : (filled($city) ? $city : $fallback),
            'postal_code' => $country === 'NG' ? '100001' : null,
            'line1' => (string) $line1,
        ], fn ($value) => $value !== null);
    }
}
