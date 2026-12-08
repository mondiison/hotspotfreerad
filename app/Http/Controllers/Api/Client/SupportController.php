<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * JSON mirror of the web Client\SupportController -- same "contact your
 * provider" framing, not a ticketing system (see that controller's own
 * docblock). The FAQ copy itself is static and lives in the Flutter
 * screen directly (mirroring resources/views/client/support/index.blade.php),
 * so this endpoint only ever needs to return the one thing that's
 * genuinely per-tenant data: contact details.
 */
class SupportController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $tenant = $request->user()->client->tenant;

        return response()->json([
            'tenant_name' => $tenant->company_name,
            'contact_phone' => $tenant->contact_phone,
            'contact_email' => $tenant->contact_email,
        ]);
    }
}
