<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\DashboardAttentionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "the kpi and stats on the mobile app have not change" (2026-12-12) --
 * the Home screen's own window onto the exact same "Needs Your Attention"
 * figures the web admin dashboard already shows, via the shared
 * DashboardAttentionService (see that class's own docblock for why this
 * was extracted rather than guessed at a second time). Universally
 * reachable the same way admin.dashboard itself is -- every authenticated
 * tenant user sees their own tenant's oversight figures regardless of
 * individual staff permissions, matching StaffPermissions' own
 * `true` entry for admin.dashboard.
 */
class DashboardController extends Controller
{
    public function attention(Request $request, DashboardAttentionService $attention): JsonResponse
    {
        return response()->json($attention->summary($request->user()));
    }
}
