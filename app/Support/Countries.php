<?php

namespace App\Support;

use DateTimeZone;

/**
 * Every country with its main currency (ISO 3166-1 alpha-2 => [name,
 * ISO 4217]), plus a sensible default time zone. Built in rather than read
 * from ext-intl, which isn't installed everywhere this app runs.
 *
 * Time zones come from PHP's own tz database
 * (DateTimeZone::listIdentifiers(PER_COUNTRY)); DEFAULT_TIMEZONES only
 * overrides countries with several zones where the first one listed isn't
 * the one most businesses use.
 */
class Countries
{
    public const DEFAULT_COUNTRY = 'NG';

    private const DEFAULT_TIMEZONES = [
        'AR' => 'America/Argentina/Buenos_Aires', 'AU' => 'Australia/Sydney', 'BR' => 'America/Sao_Paulo',
        'CA' => 'America/Toronto', 'CD' => 'Africa/Kinshasa', 'CL' => 'America/Santiago', 'CN' => 'Asia/Shanghai',
        'EC' => 'America/Guayaquil', 'ES' => 'Europe/Madrid', 'ID' => 'Asia/Jakarta', 'KZ' => 'Asia/Almaty',
        'MX' => 'America/Mexico_City', 'MN' => 'Asia/Ulaanbaatar', 'MY' => 'Asia/Kuala_Lumpur', 'NZ' => 'Pacific/Auckland',
        'PT' => 'Europe/Lisbon', 'RU' => 'Europe/Moscow', 'UA' => 'Europe/Kyiv', 'US' => 'America/New_York',
        'DE' => 'Europe/Berlin', 'GB' => 'Europe/London', 'FR' => 'Europe/Paris', 'IT' => 'Europe/Rome',
        'NL' => 'Europe/Amsterdam', 'PG' => 'Pacific/Port_Moresby', 'KI' => 'Pacific/Tarawa', 'FM' => 'Pacific/Pohnpei',
        'PF' => 'Pacific/Tahiti', 'UZ' => 'Asia/Tashkent', 'CY' => 'Asia/Nicosia', 'GL' => 'America/Nuuk',
        'UM' => 'Pacific/Midway', 'XK' => 'Europe/Belgrade', 'AQ' => 'Antarctica/McMurdo', 'MH' => 'Pacific/Majuro', 'KY' => 'America/Cayman',
    ];

    /** @var array<string, array{0: string, 1: string}> */
    private const LIST = [
        'AF' => ['Afghanistan', 'AFN'], 'AX' => ['Åland Islands', 'EUR'], 'AL' => ['Albania', 'ALL'], 'DZ' => ['Algeria', 'DZD'],
        'AS' => ['American Samoa', 'USD'], 'AD' => ['Andorra', 'EUR'], 'AO' => ['Angola', 'AOA'], 'AI' => ['Anguilla', 'XCD'],
        'AQ' => ['Antarctica', 'USD'], 'AG' => ['Antigua and Barbuda', 'XCD'], 'AR' => ['Argentina', 'ARS'], 'AM' => ['Armenia', 'AMD'],
        'AW' => ['Aruba', 'AWG'], 'AU' => ['Australia', 'AUD'], 'AT' => ['Austria', 'EUR'], 'AZ' => ['Azerbaijan', 'AZN'],
        'BS' => ['Bahamas', 'BSD'], 'BH' => ['Bahrain', 'BHD'], 'BD' => ['Bangladesh', 'BDT'], 'BB' => ['Barbados', 'BBD'],
        'BY' => ['Belarus', 'BYN'], 'BE' => ['Belgium', 'EUR'], 'BZ' => ['Belize', 'BZD'], 'BJ' => ['Benin', 'XOF'],
        'BM' => ['Bermuda', 'BMD'], 'BT' => ['Bhutan', 'BTN'], 'BO' => ['Bolivia', 'BOB'], 'BQ' => ['Bonaire, Sint Eustatius and Saba', 'USD'],
        'BA' => ['Bosnia and Herzegovina', 'BAM'], 'BW' => ['Botswana', 'BWP'], 'BV' => ['Bouvet Island', 'NOK'], 'BR' => ['Brazil', 'BRL'],
        'IO' => ['British Indian Ocean Territory', 'USD'], 'BN' => ['Brunei', 'BND'], 'BG' => ['Bulgaria', 'BGN'], 'BF' => ['Burkina Faso', 'XOF'],
        'BI' => ['Burundi', 'BIF'], 'CV' => ['Cabo Verde', 'CVE'], 'KH' => ['Cambodia', 'KHR'], 'CM' => ['Cameroon', 'XAF'],
        'CA' => ['Canada', 'CAD'], 'KY' => ['Cayman Islands', 'KYD'], 'CF' => ['Central African Republic', 'XAF'], 'TD' => ['Chad', 'XAF'],
        'CL' => ['Chile', 'CLP'], 'CN' => ['China', 'CNY'], 'CX' => ['Christmas Island', 'AUD'], 'CC' => ['Cocos (Keeling) Islands', 'AUD'],
        'CO' => ['Colombia', 'COP'], 'KM' => ['Comoros', 'KMF'], 'CG' => ['Congo', 'XAF'], 'CD' => ['Congo (DR)', 'CDF'],
        'CK' => ['Cook Islands', 'NZD'], 'CR' => ['Costa Rica', 'CRC'], 'CI' => ["Côte d'Ivoire", 'XOF'], 'HR' => ['Croatia', 'EUR'],
        'CU' => ['Cuba', 'CUP'], 'CW' => ['Curaçao', 'ANG'], 'CY' => ['Cyprus', 'EUR'], 'CZ' => ['Czechia', 'CZK'],
        'DK' => ['Denmark', 'DKK'], 'DJ' => ['Djibouti', 'DJF'], 'DM' => ['Dominica', 'XCD'], 'DO' => ['Dominican Republic', 'DOP'],
        'EC' => ['Ecuador', 'USD'], 'EG' => ['Egypt', 'EGP'], 'SV' => ['El Salvador', 'USD'], 'GQ' => ['Equatorial Guinea', 'XAF'],
        'ER' => ['Eritrea', 'ERN'], 'EE' => ['Estonia', 'EUR'], 'SZ' => ['Eswatini', 'SZL'], 'ET' => ['Ethiopia', 'ETB'],
        'FK' => ['Falkland Islands', 'FKP'], 'FO' => ['Faroe Islands', 'DKK'], 'FJ' => ['Fiji', 'FJD'], 'FI' => ['Finland', 'EUR'],
        'FR' => ['France', 'EUR'], 'GF' => ['French Guiana', 'EUR'], 'PF' => ['French Polynesia', 'XPF'], 'TF' => ['French Southern Territories', 'EUR'],
        'GA' => ['Gabon', 'XAF'], 'GM' => ['Gambia', 'GMD'], 'GE' => ['Georgia', 'GEL'], 'DE' => ['Germany', 'EUR'],
        'GH' => ['Ghana', 'GHS'], 'GI' => ['Gibraltar', 'GIP'], 'GR' => ['Greece', 'EUR'], 'GL' => ['Greenland', 'DKK'],
        'GD' => ['Grenada', 'XCD'], 'GP' => ['Guadeloupe', 'EUR'], 'GU' => ['Guam', 'USD'], 'GT' => ['Guatemala', 'GTQ'],
        'GG' => ['Guernsey', 'GBP'], 'GN' => ['Guinea', 'GNF'], 'GW' => ['Guinea-Bissau', 'XOF'], 'GY' => ['Guyana', 'GYD'],
        'HT' => ['Haiti', 'HTG'], 'HM' => ['Heard and McDonald Islands', 'AUD'], 'VA' => ['Holy See', 'EUR'], 'HN' => ['Honduras', 'HNL'],
        'HK' => ['Hong Kong', 'HKD'], 'HU' => ['Hungary', 'HUF'], 'IS' => ['Iceland', 'ISK'], 'IN' => ['India', 'INR'],
        'ID' => ['Indonesia', 'IDR'], 'IR' => ['Iran', 'IRR'], 'IQ' => ['Iraq', 'IQD'], 'IE' => ['Ireland', 'EUR'],
        'IM' => ['Isle of Man', 'GBP'], 'IL' => ['Israel', 'ILS'], 'IT' => ['Italy', 'EUR'], 'JM' => ['Jamaica', 'JMD'],
        'JP' => ['Japan', 'JPY'], 'JE' => ['Jersey', 'GBP'], 'JO' => ['Jordan', 'JOD'], 'KZ' => ['Kazakhstan', 'KZT'],
        'KE' => ['Kenya', 'KES'], 'KI' => ['Kiribati', 'AUD'], 'KP' => ['Korea (North)', 'KPW'], 'KR' => ['Korea (South)', 'KRW'],
        'XK' => ['Kosovo', 'EUR'], 'KW' => ['Kuwait', 'KWD'], 'KG' => ['Kyrgyzstan', 'KGS'], 'LA' => ['Laos', 'LAK'],
        'LV' => ['Latvia', 'EUR'], 'LB' => ['Lebanon', 'LBP'], 'LS' => ['Lesotho', 'LSL'], 'LR' => ['Liberia', 'LRD'],
        'LY' => ['Libya', 'LYD'], 'LI' => ['Liechtenstein', 'CHF'], 'LT' => ['Lithuania', 'EUR'], 'LU' => ['Luxembourg', 'EUR'],
        'MO' => ['Macao', 'MOP'], 'MG' => ['Madagascar', 'MGA'], 'MW' => ['Malawi', 'MWK'], 'MY' => ['Malaysia', 'MYR'],
        'MV' => ['Maldives', 'MVR'], 'ML' => ['Mali', 'XOF'], 'MT' => ['Malta', 'EUR'], 'MH' => ['Marshall Islands', 'USD'],
        'MQ' => ['Martinique', 'EUR'], 'MR' => ['Mauritania', 'MRU'], 'MU' => ['Mauritius', 'MUR'], 'YT' => ['Mayotte', 'EUR'],
        'MX' => ['Mexico', 'MXN'], 'FM' => ['Micronesia', 'USD'], 'MD' => ['Moldova', 'MDL'], 'MC' => ['Monaco', 'EUR'],
        'MN' => ['Mongolia', 'MNT'], 'ME' => ['Montenegro', 'EUR'], 'MS' => ['Montserrat', 'XCD'], 'MA' => ['Morocco', 'MAD'],
        'MZ' => ['Mozambique', 'MZN'], 'MM' => ['Myanmar', 'MMK'], 'NA' => ['Namibia', 'NAD'], 'NR' => ['Nauru', 'AUD'],
        'NP' => ['Nepal', 'NPR'], 'NL' => ['Netherlands', 'EUR'], 'NC' => ['New Caledonia', 'XPF'], 'NZ' => ['New Zealand', 'NZD'],
        'NI' => ['Nicaragua', 'NIO'], 'NE' => ['Niger', 'XOF'], 'NG' => ['Nigeria', 'NGN'], 'NU' => ['Niue', 'NZD'],
        'NF' => ['Norfolk Island', 'AUD'], 'MK' => ['North Macedonia', 'MKD'], 'MP' => ['Northern Mariana Islands', 'USD'], 'NO' => ['Norway', 'NOK'],
        'OM' => ['Oman', 'OMR'], 'PK' => ['Pakistan', 'PKR'], 'PW' => ['Palau', 'USD'], 'PS' => ['Palestine', 'ILS'],
        'PA' => ['Panama', 'PAB'], 'PG' => ['Papua New Guinea', 'PGK'], 'PY' => ['Paraguay', 'PYG'], 'PE' => ['Peru', 'PEN'],
        'PH' => ['Philippines', 'PHP'], 'PN' => ['Pitcairn', 'NZD'], 'PL' => ['Poland', 'PLN'], 'PT' => ['Portugal', 'EUR'],
        'PR' => ['Puerto Rico', 'USD'], 'QA' => ['Qatar', 'QAR'], 'RE' => ['Réunion', 'EUR'], 'RO' => ['Romania', 'RON'],
        'RU' => ['Russia', 'RUB'], 'RW' => ['Rwanda', 'RWF'], 'BL' => ['Saint Barthélemy', 'EUR'], 'SH' => ['Saint Helena', 'SHP'],
        'KN' => ['Saint Kitts and Nevis', 'XCD'], 'LC' => ['Saint Lucia', 'XCD'], 'MF' => ['Saint Martin', 'EUR'], 'PM' => ['Saint Pierre and Miquelon', 'EUR'],
        'VC' => ['Saint Vincent and the Grenadines', 'XCD'], 'WS' => ['Samoa', 'WST'], 'SM' => ['San Marino', 'EUR'], 'ST' => ['São Tomé and Príncipe', 'STN'],
        'SA' => ['Saudi Arabia', 'SAR'], 'SN' => ['Senegal', 'XOF'], 'RS' => ['Serbia', 'RSD'], 'SC' => ['Seychelles', 'SCR'],
        'SL' => ['Sierra Leone', 'SLE'], 'SG' => ['Singapore', 'SGD'], 'SX' => ['Sint Maarten', 'ANG'], 'SK' => ['Slovakia', 'EUR'],
        'SI' => ['Slovenia', 'EUR'], 'SB' => ['Solomon Islands', 'SBD'], 'SO' => ['Somalia', 'SOS'], 'ZA' => ['South Africa', 'ZAR'],
        'GS' => ['South Georgia and South Sandwich Islands', 'GBP'], 'SS' => ['South Sudan', 'SSP'], 'ES' => ['Spain', 'EUR'], 'LK' => ['Sri Lanka', 'LKR'],
        'SD' => ['Sudan', 'SDG'], 'SR' => ['Suriname', 'SRD'], 'SJ' => ['Svalbard and Jan Mayen', 'NOK'], 'SE' => ['Sweden', 'SEK'],
        'CH' => ['Switzerland', 'CHF'], 'SY' => ['Syria', 'SYP'], 'TW' => ['Taiwan', 'TWD'], 'TJ' => ['Tajikistan', 'TJS'],
        'TZ' => ['Tanzania', 'TZS'], 'TH' => ['Thailand', 'THB'], 'TL' => ['Timor-Leste', 'USD'], 'TG' => ['Togo', 'XOF'],
        'TK' => ['Tokelau', 'NZD'], 'TO' => ['Tonga', 'TOP'], 'TT' => ['Trinidad and Tobago', 'TTD'], 'TN' => ['Tunisia', 'TND'],
        'TR' => ['Türkiye', 'TRY'], 'TM' => ['Turkmenistan', 'TMT'], 'TC' => ['Turks and Caicos Islands', 'USD'], 'TV' => ['Tuvalu', 'AUD'],
        'UG' => ['Uganda', 'UGX'], 'UA' => ['Ukraine', 'UAH'], 'AE' => ['United Arab Emirates', 'AED'], 'GB' => ['United Kingdom', 'GBP'],
        'US' => ['United States', 'USD'], 'UM' => ['US Minor Outlying Islands', 'USD'], 'UY' => ['Uruguay', 'UYU'], 'UZ' => ['Uzbekistan', 'UZS'],
        'VU' => ['Vanuatu', 'VUV'], 'VE' => ['Venezuela', 'VES'], 'VN' => ['Vietnam', 'VND'], 'VG' => ['Virgin Islands (British)', 'USD'],
        'VI' => ['Virgin Islands (U.S.)', 'USD'], 'WF' => ['Wallis and Futuna', 'XPF'], 'EH' => ['Western Sahara', 'MAD'], 'YE' => ['Yemen', 'YER'],
        'ZM' => ['Zambia', 'ZMW'], 'ZW' => ['Zimbabwe', 'ZWG'],
    ];

    /** @return array<string, string> ISO2 => name, sorted by name */
    public static function options(): array
    {
        $options = array_map(fn (array $row): string => $row[0], self::LIST);
        asort($options, SORT_NATURAL | SORT_FLAG_CASE);

        return $options;
    }

    public static function exists(?string $code): bool
    {
        return $code !== null && isset(self::LIST[strtoupper($code)]);
    }

    public static function name(?string $code): ?string
    {
        return self::LIST[strtoupper((string) $code)][0] ?? null;
    }

    public static function currency(?string $code): string
    {
        return self::LIST[strtoupper((string) $code)][1] ?? 'USD';
    }

    /**
     * Every currency used by some country, as code => "CODE (Country, ...)".
     *
     * @return array<string, string>
     */
    public static function currencyOptions(): array
    {
        $byCurrency = [];

        foreach (self::options() as $code => $name) {
            $byCurrency[self::LIST[$code][1]][] = $name;
        }

        ksort($byCurrency);

        return array_map(function (array $names): string {
            $shown = array_slice($names, 0, 2);

            return implode(', ', $shown).(count($names) > 2 ? ' and others' : '');
        }, $byCurrency);
    }

    public static function currencyExists(?string $currency): bool
    {
        return $currency !== null && array_key_exists(strtoupper($currency), self::currencyOptions());
    }

    /** @return list<string> */
    public static function timezones(?string $code): array
    {
        $zones = filled($code) ? DateTimeZone::listIdentifiers(DateTimeZone::PER_COUNTRY, strtoupper($code)) : [];

        return $zones !== [] ? $zones : DateTimeZone::listIdentifiers();
    }

    public static function defaultTimezone(?string $code): string
    {
        $code = strtoupper((string) $code);
        $zones = self::timezones($code);
        $preferred = self::DEFAULT_TIMEZONES[$code] ?? null;

        if ($preferred !== null && in_array($preferred, $zones, true)) {
            return $preferred;
        }

        return filled($code) && $zones !== [] && $zones !== DateTimeZone::listIdentifiers() ? $zones[0] : 'UTC';
    }

    public static function timezoneExists(?string $timezone): bool
    {
        return $timezone !== null && in_array($timezone, DateTimeZone::listIdentifiers(), true);
    }
}
