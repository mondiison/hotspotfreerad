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
 */
class AuthorizeClientApi
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        abort_if($user && ! $user instanceof User, 403);

        abort_unless($user && $user->isClient() && $user->client?->hasUsableBillingAccess(), 403);

        return $next($request);
    }
}
