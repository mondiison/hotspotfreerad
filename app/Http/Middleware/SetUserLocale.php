<?php

namespace App\Http\Middleware;

use App\Support\Locales;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * Language for the web admin, Client portal and sign-in pages
 * (international step 5, phase 3).
 *
 * Order: the signed-in user's own setting (profile page), then a `?lang=`
 * choice or the remembered `lang` cookie (the sign-in pages' picker), then
 * the browser's language, then English. Public pages (portal, landing page)
 * run SetPublicLocale afterwards, which decides for themselves.
 */
class SetUserLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        $userLocale = $request->user()?->locale;

        $locale = (Locales::isSupported($userLocale) ? strtolower((string) $userLocale) : null)
            ?? Locales::chosen($request)
            ?? Locales::fromBrowser($request)
            ?? Locales::DEFAULT;

        App::setLocale($locale);

        if (Locales::isSupported($request->query('lang'))) {
            Cookie::queue(Locales::COOKIE, strtolower((string) $request->query('lang')), 60 * 24 * 365);
        }

        return $next($request);
    }
}
