<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The mobile API's sibling of AuthorizeClient (which wraps the web client.*
 * group) -- same gate, reused as-is: only a 'client'-role user with usable
 * billing access may reach any api.client.* route. Wraps a genuinely
 * separate route file/prefix (routes/api_client.php, /api/client/*) rather
 * than retrofitting routes/api.php's AuthorizeTenantStaff group, since
 * User::canAccessRoute() blanket-denies isClient() by design before even
 * checking the route name -- a Client's token simply can't be used there.
 *
 * The explicit `User` instance check mirrors AuthorizeTenantStaff's own --
 * a CustomerAccount token (the separate customer app) used against this
 * group should 403 cleanly, not crash on a method that model doesn't have.
 *
 * Mirrors AuthorizeClient's own 2026-12-15 fix for the identical catch-22:
 * a lapsed Client's mobile app could reach NOTHING at all once locked out,
 * including /me, /logout, and the billing endpoints needed to show why and
 * let them pay. These seven routes stay reachable for any authenticated
 * Client regardless of billing state; every other api.client.* route keeps
 * the full lapse check unchanged.
 */
class AuthorizeClientApi
{
    private const ALWAYS_REACHABLE_ROUTES = [
        'api.client.me',
        'api.client.profile.update',
        'api.client.logout',
        'api.client.devices.index',
        'api.client.devices.destroy',
        'api.client.billing.plans',
        'api.client.billing.status',
        'api.client.billing.checkout',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        abort_if($user && ! $user instanceof User, 403);

        abort_unless($user && $user->isClient(), 403);

        if (in_array($request->route()?->getName(), self::ALWAYS_REACHABLE_ROUTES, true)) {
            return $next($request);
        }

        abort_unless($user->client?->hasUsableBillingAccess(), 403);

        return $next($request);
    }
}
