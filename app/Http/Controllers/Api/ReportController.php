<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\SalesReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "i have not seen report module in the mobile app" (2026-12-11) -- the
 * operator app's own window onto the exact same figures admin/reports/sales
 * already shows, reusing SalesReportService::build() directly (it's a
 * plain User-plus-array method, already proven Livewire-free, no
 * duplicated filtering logic needed here the same way ExpenseController/
 * PaymentController already reuse their own web-side report services).
 * This is intentionally the only method on this controller -- shop_id
 * filtering, the shop picker, and every stat the figure needs already
 * comes back inside build()'s own response via TenantAccess::scopeShops(),
 * which already narrows to one shop for a shop-restricted tenant_staff
 * member (see the 2026-12-06 TenantAccess entry) with zero extra code here.
 */
class ReportController extends Controller
{
    public function sales(Request $request, SalesReportService $reports): JsonResponse
    {
        return response()->json($reports->build($request->user(), $request->all()));
    }
}
