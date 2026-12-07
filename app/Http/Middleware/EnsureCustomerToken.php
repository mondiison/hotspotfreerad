<?php

namespace App\Http\Middleware;

use App\Models\CustomerAccount;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The operator app's bearer tokens and the customer app's bearer tokens
 * must never be usable against each other's routes -- not by convention,
 * by construction. An operator token is always created with the default
 * `['*']` ability and belongs to a `User`; a customer token is always
 * created with exactly `['customer']` and belongs to a `CustomerAccount`.
 * Checking both (not just the ability string alone) means a route guarded
 * by this middleware rejects outright even in the hypothetical case of an
 * ability-string collision.
 */
class EnsureCustomerToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof CustomerAccount || ! $user->currentAccessToken()?->can('customer')) {
            abort(403);
        }

        return $next($request);
    }
}
