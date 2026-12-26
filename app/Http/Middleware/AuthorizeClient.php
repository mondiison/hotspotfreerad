<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Wraps the client.* route group (sibling of AuthorizeTenantStaff, which
 * wraps admin.*) -- only a 'client'-role user may reach any client.* route
 * at all, and the single lapse-enforcement checkpoint lives here: once
 * hotspot:enforce-client-billing has flipped a Client's subscription past
 * active/trialing, this denies every client.* route outright rather than
 * each route having to remember to check it individually. A Client's real
 * hotspot/PPPoE/POS customers have no dependency on this at all -- nothing
 * here ever touches RADIUS/Subscription.
 *
 * Direct live report, 2026-12-15, while investigating "there should be a
 * billing section that will block app usage": the original blanket deny
 * covered the billing routes too, a genuine catch-22 -- a lapsed Client
 * couldn't even SEE why they were locked out or pay to fix it, since
 * client.billing.index/checkout/callback were denied by the exact same
 * check that was denying them for being lapsed in the first place. These
 * four routes are now reachable by any authenticated Client regardless of
 * billing state; every other client.* route keeps the full lapse check
 * unchanged.
 */
class AuthorizeClient
{
    private const ALWAYS_REACHABLE_ROUTES = [
        'client.dashboard',
        'client.billing.index',
        'client.billing.checkout',
        'client.billing.callback',
        // The new look's More menu: just links, so a lapsed Client can still reach Billing from it.
        'client.more',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        abort_unless($user && $user->isClient(), 403);

        if (in_array($request->route()?->getName(), self::ALWAYS_REACHABLE_ROUTES, true)) {
            return $next($request);
        }

        abort_unless($user->client?->hasUsableBillingAccess(), 403);

        return $next($request);
    }
}
