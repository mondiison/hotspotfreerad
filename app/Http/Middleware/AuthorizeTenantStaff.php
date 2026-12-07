<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Applied to the admin.* route group only. Super admins and tenant admins
 * are unaffected; a tenant_staff user is blocked (403) from any admin route
 * not explicitly allowed for their permissions in StaffPermissions.
 *
 * The explicit `User` instance check (rather than assuming `$user` always
 * is one) matters now that a second, unrelated Sanctum-tokenable principal
 * exists (CustomerAccount, the customer mobile app) -- without it, a
 * customer token used against an operator route would crash on a call to
 * a method that model doesn't have, instead of a clean 403.
 */
class AuthorizeTenantStaff
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        abort_if($user && ! $user instanceof User, 403);

        if ($user && ! $user->canAccessRoute($request->route()?->getName())) {
            abort(403);
        }

        return $next($request);
    }
}
