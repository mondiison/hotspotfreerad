<?php

namespace App\Http\Middleware;

use App\Models\Router;
use App\Support\Locales;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * Language for public pages: the customer Wi-Fi portal, PPPoE renewal and
 * the landing page (international step 5).
 *
 * Order: the visitor's own choice (?lang=, remembered in a cookie), then
 * the shop's portal language (when the request names a router), then the
 * browser's language, then English.
 */
class SetPublicLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        $locale = Locales::chosen($request)
            ?? $this->shopLocale($request)
            ?? Locales::fromBrowser($request)
            ?? Locales::DEFAULT;

        App::setLocale($locale);

        if (Locales::isSupported($request->query('lang'))) {
            Cookie::queue(Locales::COOKIE, $locale, 60 * 24 * 365);
        }

        return $next($request);
    }

    private function shopLocale(Request $request): ?string
    {
        $nasId = $request->input('nasid');
        $token = $request->routeIs('hotspot.connect') ? $request->route('token') : null;

        if (blank($nasId) && blank($token)) {
            return null;
        }

        $router = Router::query()
            ->with('shop:id,portal_locale')
            ->when(filled($nasId), fn ($query) => $query->where('nas_identifier', $nasId))
            ->when(blank($nasId), fn ($query) => $query->where('public_token', $token))
            ->first(['id', 'shop_id']);

        $locale = $router?->shop?->portal_locale;

        return Locales::isSupported($locale) ? $locale : null;
    }
}
