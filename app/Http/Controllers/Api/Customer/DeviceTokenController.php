<?php

namespace App\Http\Controllers\Api\Customer;

use App\Http\Controllers\Controller;
use App\Models\FcmToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `token` alone identifies the device-install globally (FCM's own
 * guarantee), so `updateOrCreate` keyed on it transfers an already-known
 * token to whichever account is currently logged in on that device --
 * correct for a shared/reused phone that later logs into a different
 * account, and makes re-registering on every app launch an idempotent
 * no-op rather than something that needs its own "already registered"
 * check.
 */
class DeviceTokenController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:255'],
            'device_name' => ['nullable', 'string', 'max:255'],
        ]);

        FcmToken::updateOrCreate(
            ['token' => $data['token']],
            ['customer_account_id' => $request->user()->id, 'device_name' => $data['device_name'] ?? null]
        );

        return response()->json(['message' => 'Device registered.']);
    }

    public function destroy(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string']]);

        $request->user()->fcmTokens()->where('token', $data['token'])->delete();

        return response()->json(['message' => 'Device removed.']);
    }
}
