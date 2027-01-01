<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Languages (2027-01-01, international step 5).
 *
 * English text is the translation key (Laravel JSON translations in
 * lang/{code}.json), so English needs no file and any string missing from a
 * language simply shows in English.
 */
class Locales
{
    public const DEFAULT = 'en';

    public const COOKIE = 'lang';

    /** code => name in that language */
    public const SUPPORTED = [
        'en' => 'English',
        'fr' => 'Français',
        'pt' => 'Português',
        'sw' => 'Kiswahili',
        'ha' => 'Hausa',
        'yo' => 'Yorùbá',
        'ig' => 'Igbo',
    ];

    public static function isSupported(?string $code): bool
    {
        return array_key_exists(strtolower((string) $code), self::SUPPORTED);
    }

    public static function name(?string $code): string
    {
        return self::SUPPORTED[strtolower((string) $code)] ?? self::SUPPORTED[self::DEFAULT];
    }

    /** The visitor's explicit choice: ?lang= first, then the remembered cookie. */
    public static function chosen(Request $request): ?string
    {
        foreach ([$request->query('lang'), $request->cookie(self::COOKIE)] as $choice) {
            if (self::isSupported($choice)) {
                return strtolower((string) $choice);
            }
        }

        return null;
    }

    /** Best supported match from the browser's Accept-Language header. */
    public static function fromBrowser(Request $request): ?string
    {
        foreach ($request->getLanguages() as $language) {
            $code = strtolower(substr((string) $language, 0, 2));
            if (self::isSupported($code)) {
                return $code;
            }
        }

        return null;
    }
}
