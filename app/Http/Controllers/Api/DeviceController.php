<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\SecurityActivityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Security audit (2026-12-12): Sanctum tokens never expired by default
 * (fixed in config/sanctum.php -- see that file's own docblock) and there
 * was no "active devices, revoke this one" screen anywhere, mobile or
 * web -- a stolen/lost phone kept full API access until someone
 * manually deleted its row in the database. This gives an authenticated
 * user (operator or, via the identical shape, a future customer-app
 * sibling) the same thing the web admin's own "Active Sessions"
 * (SessionSecurityService) already gives for browser sessions, just for
 * mobile bearer tokens instead.
 *
 * Deliberately returns/acts on `$request->user()->tokens()` only -- a
 * user can only ever see or revoke their OWN devices, never another
 * account's, so this needs no TenantAccess/ClientAccess scoping at all
 * (the same "shared account route, unconditionally allowed" reasoning
 * api.me/api.logout already get in StaffPermissions).
 *
 * `currentAccessToken()` returns a real `PersonalAccessToken` only when
 * the request was actually authenticated via a bearer token (the only
 * way this app's own mobile clients ever reach this endpoint) -- but
 * `config/sanctum.php`'s `'guard' => ['web']` also makes a first-party
 * cookie/session login a valid way to authenticate as a Sanctum user,
 * and Sanctum represents THAT case with a `TransientToken` stand-in that
 * has no `id` property at all. Every `currentAccessToken()` call here is
 * guarded with `instanceof PersonalAccessToken` so a stateful-session
 * caller gets "no current device" rather than a crash.
 */
class DeviceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $currentToken = $request->user()->currentAccessToken();
        $currentTokenId = $currentToken instanceof PersonalAccessToken ? $currentToken->id : null;

        $devices = $request->user()->tokens()
            ->orderByDesc('last_used_at')
            ->get()
            ->map(fn ($token): array => [
                'id' => $token->id,
                'name' => $token->name,
                'created_at' => $token->created_at?->toIso8601String(),
                'last_used_at' => $token->last_used_at?->toIso8601String(),
                'is_current' => $currentTokenId !== null && $token->id === $currentTokenId,
            ]);

        return response()->json(['data' => $devices]);
    }

    public function destroy(Request $request, int $tokenId, SecurityActivityService $activity): JsonResponse
    {
        $token = $request->user()->tokens()->whereKey($tokenId)->first();

        if (! $token) {
            return response()->json(['message' => 'Device not found.'], 404);
        }

        $currentToken = $request->user()->currentAccessToken();
        if ($currentToken instanceof PersonalAccessToken && $currentToken->id === $token->id) {
            return response()->json(['message' => 'Use the normal sign-out action to end your own current session.'], 422);
        }

        $deviceName = $token->name;
        $token->delete();

        $activity->log($request->user(), 'api_device_revoked', "Revoked mobile app access for device \"{$deviceName}\".", ['device_name' => $deviceName], $request);

        return response()->json(['message' => 'Device access revoked.']);
    }
}
